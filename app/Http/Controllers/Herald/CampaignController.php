<?php

namespace App\Http\Controllers\Herald;

use App\Enums\TemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CampaignResource;
use App\Jobs\EnqueueCampaignSends;
use App\Models\Campaign;
use App\Models\Shop;
use App\Services\Commerce\CampaignStats;
use App\Services\Commerce\SegmentMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Campaigns (item 33) — one-off WhatsApp broadcasts to a segment (or, with no
 * segment, all subscribed contacts). This is the authoring + dispatch side:
 * sending a campaign only ENQUEUES one scheduled_sends row per recipient (in a
 * queued job so a big segment doesn't block the request); the SendQueue worker
 * (item 34) does the actual sending. Scheduling is the same enqueue with a later
 * run_at, and cancelling flips the still-pending rows to cancelled.
 *
 * Counters (sent/delivered/replied) are computed from the messages those sends
 * produced, never from stored columns — see CampaignStats.
 */
class CampaignController extends Controller
{
    /** Default template language when the request doesn't pin one. */
    private const DEFAULT_LANGUAGE = 'en_US';

    public function __construct(private readonly CampaignStats $stats) {}

    /** GET /api/herald/campaigns — list with computed counters. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $shop = $this->shop($request);

        $campaigns = $shop->campaigns()
            ->with('segment')
            ->orderByDesc('updated_at')
            ->get()
            ->each(fn (Campaign $campaign) => $this->withComputed($shop, $campaign));

        return CampaignResource::collection($campaigns);
    }

    /** POST /api/herald/campaigns — create a draft. */
    public function store(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'segment_id' => ['nullable', 'integer', Rule::exists('segments', 'id')->where('shop_id', $shop->id)],
            'template_name' => ['nullable', 'string', 'max:512'],
            // Language is chosen for real at send time; there's no column for it.
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        $campaign = $shop->campaigns()->create([
            'name' => $data['name'],
            'status' => 'draft',
            'segment_id' => $data['segment_id'] ?? null,
            'template_name' => $data['template_name'] ?? null,
        ]);

        return response()->json(new CampaignResource($this->withComputed($shop, $campaign)), 201);
    }

    /** GET /api/herald/campaigns/{campaign} — one campaign with computed counters. */
    public function show(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        return response()->json(new CampaignResource($this->withComputed($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/send — enqueue the broadcast now. */
    public function send(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        if (! $this->templateApproved($shop, $templateName, $language)) {
            return $this->error('template_not_approved', "The template \"{$templateName}\" isn't approved yet, so this campaign can't be sent.", 422);
        }

        $model->update([
            'template_name' => $templateName,
            'status' => 'sending',
            'sent_at' => now(),
        ]);

        EnqueueCampaignSends::dispatch($model, now(), $language);

        return response()->json(new CampaignResource($this->withComputed($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/schedule — enqueue for a future run_at. */
    public function schedule(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        $data = $request->validate([
            'scheduled_at' => ['required', 'date', 'after:now'],
            'template_name' => ['nullable', 'string', 'max:512'],
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        if (! $this->templateApproved($shop, $templateName, $language)) {
            return $this->error('template_not_approved', "The template \"{$templateName}\" isn't approved yet, so this campaign can't be scheduled.", 422);
        }

        $runAt = Carbon::parse($data['scheduled_at']);

        $model->update([
            'template_name' => $templateName,
            'status' => 'scheduled',
            'scheduled_at' => $runAt,
        ]);

        // Rows are written now with run_at = scheduled_at; the worker holds them
        // until then, and cancel can still flip them while they're pending.
        EnqueueCampaignSends::dispatch($model, $runAt, $language);

        return response()->json(new CampaignResource($this->withComputed($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/cancel — stop a still-pending broadcast. */
    public function cancel(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        $shop->scheduledSends()
            ->where('campaign_id', $model->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled']);

        $model->update(['status' => 'cancelled']);

        return response()->json(new CampaignResource($this->withComputed($shop, $model)));
    }

    /** DELETE /api/herald/campaigns/{campaign} — delete a draft. */
    public function destroy(Request $request, string $campaign): Response|JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        if ($model->status !== 'draft') {
            return $this->error('not_a_draft', 'Only draft campaigns can be deleted — cancel it first.', 422);
        }

        $model->delete();

        return response()->noContent();
    }

    /**
     * The template name + language a send/schedule will use: the request pins them
     * when given, otherwise fall back to the campaign's template and the default
     * language. (There's no language column, so it only ever rides the request.)
     *
     * @return array{0: string, 1: string}
     */
    private function resolveTemplate(Request $request, Campaign $campaign): array
    {
        $name = (string) ($request->input('template_name') ?? $campaign->template_name ?? '');
        $language = (string) ($request->input('language') ?? self::DEFAULT_LANGUAGE);

        return [$name, $language];
    }

    /** Whether name+language is an approved template for this shop. */
    private function templateApproved(Shop $shop, string $name, string $language): bool
    {
        if ($name === '') {
            return false;
        }

        return $shop->templates()
            ->where('name', $name)
            ->where('language', $language)
            ->where('status', TemplateStatus::Approved)
            ->exists();
    }

    /** Stamp live counters + recipient count onto a campaign for the resource. */
    private function withComputed(Shop $shop, Campaign $campaign): Campaign
    {
        $campaign->loadMissing('segment');

        $stats = $this->stats->for($campaign);
        $campaign->setAttribute('sent_count', $stats['sent']);
        $campaign->setAttribute('delivered_count', $stats['delivered']);
        $campaign->setAttribute('replied_count', $stats['replied']);
        $campaign->setAttribute('recipient_count', app(SegmentMembers::class)->query($shop, $campaign->segment)->count());

        return $campaign;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
