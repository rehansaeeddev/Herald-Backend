<?php

namespace App\Http\Controllers\Herald;

use App\Console\Commands\CheckAiModel;
use App\Enums\TemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityEventResource;
use App\Models\Automation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\Ai\ChatClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Dashboard & activity feed data (item 35) — read-only.
 *
 * Endpoints backing the embedded app's home screen, each a separate call so the
 * page renders progressively (tiles + header land first; the health card fills in):
 *   - GET /dashboard/metrics — shop-scoped, date-ranged headline numbers,
 *     computed with grouped SQL aggregates (never by counting rows in PHP).
 *   - GET /dashboard/overview — greeting (in the shop's timezone), connection
 *     state for the banner/checklist, and this week's top automations.
 *   - GET /dashboard/health — five status rows, all from local DB state. There is
 *     deliberately NO external Shopify/Meta call here: declarative webhooks can't
 *     be queried, and a synchronous call would turn their outage into our blank
 *     page. Each row reads a stored signal instead.
 *   - GET /activity — the append-only activity log, cursor-paginated and
 *     filterable by category. Ids only: no names, phones or emails.
 */
class DashboardController extends Controller
{
    /** The category set the activity log is written with across the app. */
    private const CATEGORIES = ['send', 'reply', 'template', 'webhook', 'system'];

    /** Default lookback when the caller passes no `from`. */
    private const DEFAULT_RANGE_DAYS = 30;

    /**
     * GET /api/herald/dashboard/metrics?from=YYYY-MM-DD&to=YYYY-MM-DD
     *
     * Every number below is a single grouped/aggregate query, shop-scoped and
     * filtered to the resolved [from, to] window on the timestamp that marks
     * when each thing actually happened.
     */
    public function metrics(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $range = $this->resolveRange($request);
        if ($range instanceof JsonResponse) {
            return $range; // 422 {code,message,field}
        }
        [$from, $to] = $range;

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'conversations' => $this->conversationMetrics($shop, $from, $to),
            'contacts' => $this->contactMetrics($shop, $from, $to),
            'carts' => $this->cartMetrics($shop, $from, $to),
            'cod_orders' => $this->codMetrics($shop, $from, $to),
            'messages' => $this->messageMetrics($shop, $from, $to),
        ]);
    }

    /**
     * GET /api/herald/activity?cursor=...&category=...&per_page=...
     *
     * Cursor pagination over the append-only log (newest first). Optional
     * `category` filter, validated against the categories the app actually
     * writes. The Resource exposes ids only.
     */
    public function activity(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $category = $request->query('category');
        if ($category !== null && ! in_array($category, self::CATEGORIES, true)) {
            return $this->fieldError('invalid_category', 'category');
        }

        // Optional contact filter so a conversation can later link into "what
        // happened to this customer" — contact_id is stored in the event `meta`.
        // No UI uses this yet; it keeps the capability open for the Inbox.
        $contactId = $request->query('contact_id');

        $perPage = (int) $request->integer('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        $events = $shop->activityEvents()
            ->when($category !== null, fn ($query) => $query->where('category', $category))
            ->when(is_numeric($contactId), fn ($query) => $query->where('meta->contact_id', (int) $contactId))
            // created_at + id keeps the cursor deterministic (rows are never updated).
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        return ActivityEventResource::collection($events)->response();
    }

    /**
     * GET /api/herald/dashboard/overview
     *
     * The home screen's header + banner + checklist + top automations. The greeting
     * is computed in the SHOP's timezone, never the server's host clock, so a
     * Karachi merchant reads "afternoon" whatever timezone the app runs in.
     */
    public function overview(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $hour = Carbon::now($shop->timezone ?: 'UTC')->hour;
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

        $connection = $shop->whatsappConnection;

        return response()->json([
            'greeting' => $greeting,
            // Matches the original: the shop name is the domain without the suffix.
            'shop_name' => Str::of($shop->domain)->before('.myshopify.com')->value(),
            'shop_domain' => $shop->domain,
            'connection' => [
                'state' => $this->connectionState($connection),
                'phone' => $connection?->phone_number,
            ],
            'automations' => [
                'active' => $shop->automations()->where('status', 'active')->count(),
                'top' => $this->topAutomations($shop),
            ],
        ]);
    }

    /**
     * GET /api/herald/dashboard/health
     *
     * Five status rows, in render order. Every value comes from stored DB state —
     * see the class docblock for why there is no live Shopify/Meta call here.
     */
    public function health(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $rows = [
            $this->metaRow($shop),
            $this->webhooksRow($shop),
            $this->sendQueueRow($shop),
            $this->templateDraftsRow($shop),
            $this->accessTokenRow($shop),
        ];

        // Only when the AI assistant is switched on for this deployment.
        if ($aiRow = $this->aiModelRow()) {
            $rows[] = $aiRow;
        }

        return response()->json(['rows' => $rows]);
    }

    /**
     * AI assistant — reads the cached result of the model catalogue check
     * (ai:check-model), never a live call. Absent when AI isn't configured.
     *
     * @return array<string, string>|null
     */
    private function aiModelRow(): ?array
    {
        if (! app(ChatClient::class)->configured()) {
            return null;
        }

        $health = Cache::get(CheckAiModel::CACHE_KEY);

        if (! is_array($health)) {
            return $this->row('ai_model', 'AI assistant', 'Checking…', 'neutral');
        }

        $suffix = isset($health['checked_at'])
            ? ' · checked '.Carbon::parse($health['checked_at'])->diffForHumans(['short' => true])
            : '';

        return ($health['ok'] ?? false)
            ? $this->row('ai_model', 'AI assistant', 'Ready'.$suffix, 'success')
            : $this->row('ai_model', 'AI assistant', __('errors.ai_model_unavailable'), 'critical');
    }

    // ---- metric builders ---------------------------------------------------

    /** Conversations opened in range, with how many are still unread. */
    private function conversationMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        // Aliased away from `unread` so Eloquent's boolean cast can't fold the sum.
        $row = $shop->conversations()
            ->whereBetween('created_at', [$from, $to])
            ->toBase()
            ->selectRaw('count(*) as total, coalesce(sum(unread), 0) as unread_count')
            ->first();

        return [
            'total' => (int) $row->total,
            'unread' => (int) $row->unread_count,
            // Current open conversations (all-time, NOT range-filtered) — this backs
            // the "Open conversations · in the inbox" tile, which is a live count.
            'open' => (int) $shop->conversations()->where('status', 'open')->count(),
        ];
    }

    /** Contacts created in range, grouped by consent tri-state. */
    private function contactMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        $counts = $shop->contacts()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('consent_status, count(*) as aggregate')
            ->groupBy('consent_status')
            ->pluck('aggregate', 'consent_status');

        return [
            'subscribed' => (int) ($counts['subscribed'] ?? 0),
            'unsubscribed' => (int) ($counts['unsubscribed'] ?? 0),
            'none' => (int) ($counts['none'] ?? 0),
        ];
    }

    /**
     * Recovered carts + recovery revenue: checkouts that flipped to
     * status=recovered with recovered_at in range. Revenue is the sum of the
     * recovered checkout totals (minor units), matching the Node definition.
     */
    private function cartMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        $row = $shop->checkouts()
            ->where('status', 'recovered')
            ->whereBetween('recovered_at', [$from, $to])
            ->toBase()
            ->selectRaw('count(*) as recovered, coalesce(sum(total_cents), 0) as revenue_cents')
            ->first();

        return [
            'recovered' => (int) $row->recovered,
            'recovered_revenue_cents' => (int) $row->revenue_cents,
        ];
    }

    /** COD orders processed in range, grouped by their confirmation status. */
    private function codMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        $counts = $shop->orders()
            ->where('is_cod', true)
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw('cod_status, count(*) as aggregate')
            ->groupBy('cod_status')
            ->pluck('aggregate', 'cod_status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'confirmed' => (int) ($counts['confirmed'] ?? 0),
            'declined' => (int) ($counts['declined'] ?? 0),
        ];
    }

    /** Outbound messages created in range grouped by status, plus inbound total. */
    private function messageMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        $counts = $shop->messages()
            ->where('direction', 'outbound')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        // Inbound count backs the dashboard's Reply rate tile (inbound vs sent).
        $inbound = $shop->messages()
            ->where('direction', 'inbound')
            ->whereBetween('created_at', [$from, $to])
            ->count();

        return [
            'sent' => (int) ($counts['sent'] ?? 0),
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'read' => (int) ($counts['read'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'inbound' => $inbound,
        ];
    }

    // ---- overview builders -------------------------------------------------

    /** connected | disconnected | none — the 3 states the home banner renders. */
    private function connectionState(?WhatsappConnection $connection): string
    {
        if ($connection === null) {
            return 'none';
        }

        if ($connection->status === 'connected') {
            return 'connected';
        }

        // A number was provisioned once, so this is a lost connection, not a
        // never-connected shop. phone_number_id is set only after a real connect.
        return $connection->phone_number_id !== null ? 'disconnected' : 'none';
    }

    /**
     * Top automations by sends THIS WEEK — genuinely the last 7 days, unlike the
     * original which ordered by all-time sends_count under a "this week" label.
     * Grouped over scheduled_sends (status=sent), names resolved in one follow-up.
     *
     * @return list<array{id: string, name: string, sends: int}>
     */
    private function topAutomations(Shop $shop): array
    {
        $rows = $shop->scheduledSends()
            ->where('status', 'sent')
            ->whereNotNull('automation_id')
            ->where('run_at', '>=', now()->subDays(7))
            ->selectRaw('automation_id, count(*) as sends')
            ->groupBy('automation_id')
            ->orderByDesc('sends')
            ->limit(5)
            ->get();

        $names = Automation::query()
            ->whereIn('id', $rows->pluck('automation_id'))
            ->pluck('name', 'id');

        return $rows->map(fn ($row): array => [
            'id' => (string) $row->automation_id,
            'name' => $names[$row->automation_id] ?? 'Automation',
            'sends' => (int) $row->sends,
        ])->all();
    }

    // ---- health rows -------------------------------------------------------

    /** Meta Cloud API — reads the stored result of the daily token health check. */
    private function metaRow(Shop $shop): array
    {
        $connection = $shop->whatsappConnection;
        $checked = $connection?->last_health_checked_at;
        $suffix = $checked !== null ? ' · checked '.$checked->diffForHumans(['short' => true]) : '';

        [$value, $tone] = match ($connection?->status) {
            'connected' => ['Live'.$suffix, 'success'],
            'reauth_required' => ['Reconnect needed', 'critical'],
            default => ['Not connected', 'attention'],
        };

        return $this->row('meta_cloud_api', 'Meta Cloud API', $value, $tone);
    }

    /**
     * Shopify webhooks — delivery + verification, never a registration query
     * (declarative webhooks aren't queryable). Critical ONLY when junk is being
     * rejected AND nothing valid has verified since it began: a wrong app secret
     * has no valid deliveries at all, while a live shop keeps receiving, so
     * targeted spam stays noise (we keep the count, raise nothing).
     */
    private function webhooksRow(Shop $shop): array
    {
        $firstRejection = $shop->webhookRejections()
            ->where('created_at', '>=', now()->subDay())
            ->min('created_at');

        $lastReceived = $shop->last_webhook_received_at;

        if ($firstRejection !== null) {
            $firstRejection = Carbon::parse($firstRejection);
            if ($lastReceived === null || $lastReceived->lt($firstRejection)) {
                return $this->row('shopify_webhooks', 'Shopify webhooks', 'Events rejected — reconnect the app', 'critical');
            }
        }

        if ($lastReceived === null) {
            return $this->row('shopify_webhooks', 'Shopify webhooks', 'No events yet', 'neutral');
        }

        // A quiet store isn't a broken one, so stale delivery is neutral, not an alarm.
        $tone = $lastReceived->gt(now()->subDay()) ? 'success' : 'neutral';

        return $this->row('shopify_webhooks', 'Shopify webhooks', 'Last event '.$lastReceived->diffForHumans(['short' => true]), $tone);
    }

    /**
     * Send queue — value is the due backlog, but the TONE comes from the age of the
     * oldest due row, not the count. A 5,000-contact campaign shows a big number and
     * is perfectly healthy; a worker that died shows rows due 40 minutes ago. Age is
     * the number that means "the worker is stuck".
     */
    private function sendQueueRow(Shop $shop): array
    {
        $due = $shop->scheduledSends()
            ->where('status', 'pending')
            ->where('run_at', '<=', now());

        $count = (clone $due)->count();

        if ($count === 0) {
            return $this->row('send_queue', 'Send queue', 'Clear', 'success');
        }

        $oldest = Carbon::parse((clone $due)->min('run_at'));
        $ageMinutes = abs($oldest->diffInMinutes(now()));
        $tone = $ageMinutes > 30 ? 'critical' : ($ageMinutes > 15 ? 'attention' : 'success');

        return $this->row('send_queue', 'Send queue', $count.' due', $tone);
    }

    /** Template drafts — a nudge, not a fault, so >0 is attention at most. */
    private function templateDraftsRow(Shop $shop): array
    {
        $count = $shop->templates()->where('status', TemplateStatus::Draft->value)->count();

        if ($count === 0) {
            return $this->row('template_drafts', 'Template drafts', 'None', 'success');
        }

        $label = $count.' '.($count === 1 ? 'draft' : 'drafts');

        return $this->row('template_drafts', 'Template drafts', $label, 'attention');
    }

    /** Access token — tone by proximity to expiry; the daily job renews it early. */
    private function accessTokenRow(Shop $shop): array
    {
        $expires = $shop->whatsappConnection?->token_expires_at;

        if ($expires === null) {
            return $this->row('access_token', 'Access token', '—', 'neutral');
        }

        if ($expires->isPast()) {
            return $this->row('access_token', 'Access token', 'Expired', 'critical');
        }

        if ($expires->lt(now()->addDays(7))) {
            return $this->row('access_token', 'Access token', 'Expires soon', 'attention');
        }

        return $this->row('access_token', 'Access token', 'renews '.$expires->format('M j'), 'success');
    }

    /**
     * @return array{key: string, label: string, value: string, tone: string}
     */
    private function row(string $key, string $label, string $value, string $tone): array
    {
        return compact('key', 'label', 'value', 'tone');
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * Resolve the [from, to] window from the request, or return a 422.
     *
     * Both params are optional YYYY-MM-DD dates. Defaults to the last 30 days.
     * `from` is taken at start-of-day, `to` at end-of-day (inclusive window).
     *
     * @return array{0: Carbon, 1: Carbon}|JsonResponse
     */
    private function resolveRange(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->only('from', 'to'), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            $field = array_key_first($validator->errors()->messages());

            return $this->fieldError('invalid_date', $field);
        }

        $toInput = $request->query('to');
        $fromInput = $request->query('from');

        $to = $toInput ? Carbon::parse($toInput)->endOfDay() : Carbon::now()->endOfDay();
        $from = $fromInput
            ? Carbon::parse($fromInput)->startOfDay()
            : (clone $to)->subDays(self::DEFAULT_RANGE_DAYS)->startOfDay();

        if ($from->greaterThan($to)) {
            return $this->fieldError('invalid_range', 'to');
        }

        return [$from, $to];
    }

    private function fieldError(string $code, string $field): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}"), 'field' => $field], 422);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
