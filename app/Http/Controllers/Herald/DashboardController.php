<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityEventResource;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Dashboard & activity feed data (item 35) — read-only.
 *
 * Two endpoints back the embedded app's home screen:
 *   - GET /dashboard/metrics — shop-scoped, date-ranged headline numbers,
 *     computed with grouped SQL aggregates (never by counting rows in PHP).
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
            return $this->fieldError('invalid_category', 'Unknown activity category.', 'category');
        }

        $perPage = (int) $request->integer('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        $events = $shop->activityEvents()
            ->when($category !== null, fn ($query) => $query->where('category', $category))
            // created_at + id keeps the cursor deterministic (rows are never updated).
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        return ActivityEventResource::collection($events)->response();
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

    /** Outbound messages created in range, grouped by delivery status. */
    private function messageMetrics(Shop $shop, Carbon $from, Carbon $to): array
    {
        $counts = $shop->messages()
            ->where('direction', 'outbound')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'sent' => (int) ($counts['sent'] ?? 0),
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'read' => (int) ($counts['read'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
        ];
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

            return $this->fieldError('invalid_date', 'Dates must be formatted as YYYY-MM-DD.', $field);
        }

        $toInput = $request->query('to');
        $fromInput = $request->query('from');

        $to = $toInput ? Carbon::parse($toInput)->endOfDay() : Carbon::now()->endOfDay();
        $from = $fromInput
            ? Carbon::parse($fromInput)->startOfDay()
            : (clone $to)->subDays(self::DEFAULT_RANGE_DAYS)->startOfDay();

        if ($from->greaterThan($to)) {
            return $this->fieldError('invalid_range', '"from" must be on or before "to".', 'to');
        }

        return [$from, $to];
    }

    private function fieldError(string $code, string $message, string $field): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'field' => $field], 422);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
