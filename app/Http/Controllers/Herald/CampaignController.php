<?php

namespace App\Http\Controllers\Herald;

use App\Enums\TemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CampaignResource;
use App\Jobs\EnqueueCampaignSends;
use App\Models\Campaign;
use App\Models\Shop;
use App\Services\Commerce\CampaignStats;
use App\Services\Commerce\CampaignVariables;
use App\Services\Commerce\SegmentMembers;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    public function __construct(
        private readonly CampaignStats $stats,
        private readonly CampaignVariables $variables,
    ) {}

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

    /**
     * GET /api/herald/campaigns/metrics — the KPI band. Only real numbers: how
     * many campaign messages went out in the last 30 days and what share of the
     * delivered ones were read. (Revenue is intentionally absent — nothing
     * attributes an order to a campaign yet; see TASKS.md.)
     */
    public function metrics(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $row = DB::table('scheduled_sends as ss')
            ->join('messages as m', 'm.id', '=', 'ss.message_id')
            ->where('ss.shop_id', $shop->id)
            ->where('ss.kind', 'campaign_send')
            ->where('m.created_at', '>=', now()->subDays(30))
            ->selectRaw(
                "SUM(CASE WHEN m.status IN ('sent', 'delivered', 'read') THEN 1 ELSE 0 END) as sent,"
                ."SUM(CASE WHEN m.status IN ('delivered', 'read') THEN 1 ELSE 0 END) as delivered,"
                ."SUM(CASE WHEN m.status = 'read' THEN 1 ELSE 0 END) as read"
            )
            ->first();

        $sent = (int) ($row->sent ?? 0);
        $delivered = (int) ($row->delivered ?? 0);
        $read = (int) ($row->read ?? 0);

        return response()->json([
            'messages_sent' => $sent,
            'read_rate' => $delivered > 0 ? (int) round($read / $delivered * 100) : 0,
            'range_days' => 30,
        ]);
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
            return $this->error('campaign_not_draft', 422);
        }

        $request->validate([
            'template_name' => ['nullable', 'string', 'max:512'],
            'language' => ['nullable', 'string', 'max:10'],
            'template_variables' => ['nullable', 'array'],
            'fallback' => ['nullable', 'string', 'max:'.CampaignVariables::MAX_FIXED_LENGTH],
        ]);

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        [$mapping, $fallback] = $this->resolveVariables($request, $model);
        if (($blocked = $this->assertSendable($shop, $templateName, $language, $mapping, $fallback)) !== null) {
            return $blocked;
        }

        $wasScheduled = $model->status === 'scheduled';

        $model->update([
            'template_name' => $templateName,
            'template_language' => $language,
            'template_variables' => $mapping !== [] ? $mapping : null,
            'variable_fallback' => $fallback,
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
            return $this->error('campaign_not_draft', 422);
        }

        $data = $request->validate([
            'scheduled_at' => ['required', 'date', 'after:now'],
            'template_name' => ['nullable', 'string', 'max:512'],
            'language' => ['nullable', 'string', 'max:10'],
            'template_variables' => ['nullable', 'array'],
            'fallback' => ['nullable', 'string', 'max:'.CampaignVariables::MAX_FIXED_LENGTH],
        ]);

        [$templateName, $language] = $this->resolveTemplate($request, $model);
        [$mapping, $fallback] = $this->resolveVariables($request, $model);
        if (($blocked = $this->assertSendable($shop, $templateName, $language, $mapping, $fallback)) !== null) {
            return $blocked;
        }

        $runAt = Carbon::parse($data['scheduled_at']);
        $wasScheduled = $model->status === 'scheduled';

        $model->update([
            'template_name' => $templateName,
            'template_language' => $language,
            'template_variables' => $mapping !== [] ? $mapping : null,
            'variable_fallback' => $fallback,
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
            return $this->error('campaign_not_deletable', 422);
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
     * The variable mapping + fallback a send/schedule will use: the request gives
     * them, otherwise fall back to whatever the campaign already stored. The
     * fallback is trimmed to null when blank (the resolver then defaults it).
     *
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function resolveVariables(Request $request, Campaign $campaign): array
    {
        $mapping = (array) ($request->input('template_variables') ?? $campaign->template_variables ?? []);

        $fallback = $request->has('fallback')
            ? trim((string) $request->input('fallback'))
            : (string) ($campaign->variable_fallback ?? '');

        return [$mapping, $fallback === '' ? null : $fallback];
    }

    /**
     * Gate a send/schedule. The template must be approved; media/dynamic headers
     * and button params still can't be filled (that's the header-authoring item);
     * every body variable must be mapped; and no fixed value (or the fallback) may
     * break WhatsApp's parameter rules. Returns an error to short-circuit on, or
     * null when the campaign is good to send.
     *
     * @param  array<string, mixed>  $mapping
     */
    private function assertSendable(Shop $shop, string $name, string $language, array $mapping, ?string $fallback): ?JsonResponse
    {
        $template = $name === ''
            ? null
            : $shop->templates()->where('name', $name)->where('language', $language)->first();

        if ($template === null || $template->status !== TemplateStatus::Approved) {
            return $this->error('template_not_approved', 422, ['template' => $name]);
        }

        $spec = $template->send_spec;

        // Media headers / dynamic header text / button params can't be filled by a
        // campaign yet — that's the header-authoring roadmap item, not this one.
        if ($this->hasUnfillableParams($spec)) {
            return $this->error('template_needs_variables', 422, ['template' => $name]);
        }

        // Every body variable needs a rule before we can fan this out.
        $unmapped = $this->variables->unmappedVars($spec['body_vars'] ?? [], $mapping);
        if ($unmapped !== []) {
            return $this->error('campaign_variables_unmapped', 422, ['vars' => implode(', ', $unmapped)]);
        }

        // A bad fixed value (or fallback) is identical for everyone → it would fail
        // the whole campaign at Meta. Reject it here, naming what to remove.
        if (($bad = $this->firstFixedValueError($mapping, $fallback)) !== null) {
            return $this->error('campaign_fixed_value_invalid', 422, $bad);
        }

        return null;
    }

    /**
     * True when the template has a param a campaign can't fill: a media header, a
     * {{variable}} in the header text, or a button that needs a parameter.
     *
     * @param  array<string, mixed>  $spec
     */
    private function hasUnfillableParams(array $spec): bool
    {
        if (in_array($spec['header_format'] ?? 'NONE', ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            return true;
        }

        if (! empty($spec['header_has_var'])) {
            return true;
        }

        foreach ($spec['buttons'] ?? [] as $button) {
            if (! empty($button['needs_param'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first fixed value (or the fallback) that breaks WhatsApp's parameter
     * rules, as {variable, problems} for the error message, or null when clean.
     *
     * @param  array<string, mixed>  $mapping
     * @return array{variable: string, problems: string}|null
     */
    private function firstFixedValueError(array $mapping, ?string $fallback): ?array
    {
        foreach ($mapping as $var => $entry) {
            if (is_array($entry) && ($entry['source'] ?? null) === 'fixed') {
                $problems = $this->variables->fixedValueProblems((string) ($entry['value'] ?? ''));
                if ($problems !== []) {
                    return ['variable' => (string) $var, 'problems' => implode(', ', $problems)];
                }
            }
        }

        if ($fallback !== null && $fallback !== '') {
            $problems = $this->variables->fixedValueProblems($fallback);
            if ($problems !== []) {
                return ['variable' => 'fallback', 'problems' => implode(', ', $problems)];
            }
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

    private function error(string $code, int $status = 422, array $replace = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}", $replace)], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
