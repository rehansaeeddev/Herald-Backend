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
use App\Services\WhatsApp\TemplateComponents;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
    /** Template language when neither the request nor the campaign pins one. */
    private const DEFAULT_LANGUAGE = 'en_US';

    public function __construct(private readonly CampaignStats $stats) {}

    /** GET /api/herald/campaigns — the list (no per-row stats; see show). */
    public function index(Request $request): AnonymousResourceCollection
    {
        $shop = $this->shop($request);

        // Deliberately light: no live segment count or stats per row (each is a
        // couple of aggregate queries). Counters are computed on show() only.
        $campaigns = $shop->campaigns()
            ->with('segment')
            ->orderByDesc('updated_at')
            ->get();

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
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        $campaign = $shop->campaigns()->create([
            'name' => $data['name'],
            'status' => 'draft',
            'segment_id' => $data['segment_id'] ?? null,
            'template_name' => $data['template_name'] ?? null,
            'template_language' => $data['language'] ?? null,
        ]);

        return response()->json(new CampaignResource($this->withStats($shop, $campaign)), 201);
    }

    /** GET /api/herald/campaigns/{campaign} — one campaign with computed counters. */
    public function show(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        return response()->json(new CampaignResource($this->withStats($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/send — send now. */
    public function send(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        if (! in_array($model->status, ['draft', 'scheduled'], true)) {
            return $this->error('campaign_not_draft', 'This campaign can no longer be sent.', 422);
        }

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        if (($blocked = $this->assertSendable($shop, $templateName, $language, 'sent')) !== null) {
            return $blocked;
        }

        $wasScheduled = $model->status === 'scheduled';

        $model->update([
            'template_name' => $templateName,
            'template_language' => $language,
            'status' => 'sending',
            'sent_at' => now(),
        ]);

        if ($wasScheduled) {
            // Rows already exist — bring them forward to now (don't re-enqueue).
            $this->pendingRows($shop, $model)->update([
                'run_at' => now(),
                'expires_at' => now()->addHours((int) config('whatsapp.send_ttl_hours', 24)),
            ]);
        } else {
            EnqueueCampaignSends::dispatch($model, now(), $language);
        }

        return response()->json(new CampaignResource($this->withStats($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/schedule — send at a future time. */
    public function schedule(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        if (! in_array($model->status, ['draft', 'scheduled'], true)) {
            return $this->error('campaign_not_draft', 'This campaign can no longer be scheduled.', 422);
        }

        $data = $request->validate([
            'scheduled_at' => ['required', 'date', 'after:now'],
            'template_name' => ['nullable', 'string', 'max:512'],
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        if (($blocked = $this->assertSendable($shop, $templateName, $language, 'scheduled')) !== null) {
            return $blocked;
        }

        $runAt = Carbon::parse($data['scheduled_at']);
        $wasScheduled = $model->status === 'scheduled';

        $model->update([
            'template_name' => $templateName,
            'template_language' => $language,
            'status' => 'scheduled',
            'scheduled_at' => $runAt,
        ]);

        if ($wasScheduled) {
            // Reschedule: move the existing pending rows. Don't re-enqueue — the
            // dedupe_key would skip them and they'd keep the old time.
            $this->pendingRows($shop, $model)->update([
                'run_at' => $runAt,
                'expires_at' => $runAt->copy()->addHours((int) config('whatsapp.send_ttl_hours', 24)),
            ]);
        } else {
            EnqueueCampaignSends::dispatch($model, $runAt, $language);
        }

        return response()->json(new CampaignResource($this->withStats($shop, $model)));
    }

    /** POST /api/herald/campaigns/{campaign}/cancel — stop a still-pending broadcast. */
    public function cancel(Request $request, string $campaign): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        $this->pendingRows($shop, $model)->update(['status' => 'cancelled', 'last_error' => 'campaign_cancelled']);

        $model->update(['status' => 'cancelled']);

        return response()->json(new CampaignResource($this->withStats($shop, $model)));
    }

    /** DELETE /api/herald/campaigns/{campaign} — delete a draft or cancelled campaign. */
    public function destroy(Request $request, string $campaign): Response|JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->campaigns()->findOrFail($campaign);

        if (! in_array($model->status, ['draft', 'cancelled'], true)) {
            return $this->error('campaign_not_deletable', 'Only draft or cancelled campaigns can be deleted — cancel it first.', 422);
        }

        $model->delete();

        return response()->noContent();
    }

    /**
     * The template name + language a send/schedule will use: the request pins them
     * when given, otherwise fall back to the campaign's stored template + language,
     * then the default language.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveTemplate(Request $request, Campaign $campaign): array
    {
        $name = (string) ($request->input('template_name') ?? $campaign->template_name ?? '');
        $language = (string) ($request->input('language') ?? $campaign->template_language ?? self::DEFAULT_LANGUAGE);

        return [$name, $language];
    }

    /**
     * Gate a send/schedule: the template must be approved AND fillable with no
     * per-recipient params (we can't map campaign variables yet). Returns an error
     * response to short-circuit on, or null when the template is good to send.
     */
    private function assertSendable(Shop $shop, string $name, string $language, string $verb): ?JsonResponse
    {
        $template = $name === ''
            ? null
            : $shop->templates()->where('name', $name)->where('language', $language)->first();

        if ($template === null || $template->status !== TemplateStatus::Approved) {
            return $this->error('template_not_approved', "The template \"{$name}\" isn't approved yet, so this campaign can't be {$verb}.", 422);
        }

        // Every recipient would send with no params — a template that needs a
        // {{variable}} or a media header would fail at Meta for all of them.
        if (! TemplateComponents::paramsComplete($template->send_spec, [])) {
            return $this->error('template_needs_variables', "The template \"{$name}\" needs variables or media a campaign can't fill yet — pick one with no placeholders.", 422);
        }

        return null;
    }

    /** A campaign's still-pending sends. */
    private function pendingRows(Shop $shop, Campaign $campaign): HasMany
    {
        return $shop->scheduledSends()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'pending');
    }

    /** Stamp live counters + recipient count onto a campaign for the resource. */
    private function withStats(Shop $shop, Campaign $campaign): Campaign
    {
        $campaign->loadMissing('segment');

        $stats = $this->stats->for($campaign);
        $campaign->setAttribute('sent_count', $stats['sent']);
        $campaign->setAttribute('delivered_count', $stats['delivered']);
        $campaign->setAttribute('replied_count', $stats['replied']);

        // A draft projects its live segment; once enqueued, the audience is the
        // rows it actually created (a cheap count, stable if the segment changes).
        $recipientCount = $campaign->status === 'draft'
            ? app(SegmentMembers::class)->query($shop, $campaign->segment)->count()
            : $shop->scheduledSends()->where('campaign_id', $campaign->id)->count();

        $campaign->setAttribute('recipient_count', $recipientCount);
        $campaign->setAttribute('stats_computed', true);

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
