<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analytics (item 52) — a daily time series of activity Herald already stores,
 * bucketed by the shop's timezone. Every figure is a grouped SQL aggregate, never
 * counted in PHP; PHP only zero-fills the day list. See docs/designs/analytics.md.
 */
class AnalyticsController extends Controller
{
    private const RANGES = [7, 30, 90];

    /** GET /api/herald/analytics?range=7|30|90 */
    public function index(Request $request): JsonResponse
    {
        $shop = $this->shop($request);

        $range = (int) $request->integer('range', 30);
        if (! in_array($range, self::RANGES, true)) {
            return response()->json(['code' => 'invalid_range_days', 'message' => __('errors.invalid_range_days'), 'field' => 'range'], 422);
        }

        $tz = $shop->timezone ?: 'UTC';
        $firstDay = now()->timezone($tz)->startOfDay()->subDays($range - 1);
        // Lower bound in UTC (Carbon resolves the shop-tz start-of-day correctly,
        // DST included); the per-row day label uses the current offset (see design).
        $startUtc = $firstDay->copy()->utc();
        $offsetSeconds = (int) round($firstDay->utcOffset() * 60);

        $messages = $this->messageSeries($shop, $startUtc, $offsetSeconds);
        $recovered = $this->recoveredSeries($shop, $startUtc, $offsetSeconds);

        $totals = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'inbound' => 0, 'carts_recovered' => 0];
        $series = [];
        for ($i = 0; $i < $range; $i++) {
            $date = $firstDay->copy()->addDays($i)->toDateString();
            $m = $messages->get($date);
            $point = [
                'date' => $date,
                'sent' => (int) ($m->sent ?? 0),
                'delivered' => (int) ($m->delivered ?? 0),
                'read' => (int) ($m->read_count ?? 0),
                'inbound' => (int) ($m->inbound ?? 0),
                'carts_recovered' => (int) ($recovered[$date] ?? 0),
            ];
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $point[$key];
            }
            $series[] = $point;
        }

        return response()->json([
            'range_days' => $range,
            'timezone' => $tz,
            // A brand-new shop gets an honest empty state, not a wall of zeros.
            'has_data' => ($totals['sent'] + $totals['inbound'] + $totals['carts_recovered']) > 0,
            'totals' => $totals,
            'series' => $series,
        ]);
    }

    /** Outbound funnel + inbound per local day, keyed by "YYYY-MM-DD". */
    private function messageSeries(Shop $shop, Carbon $startUtc, int $offsetSeconds): Collection
    {
        $day = $this->localDate('created_at', $offsetSeconds);

        return $shop->messages()
            ->where('created_at', '>=', $startUtc)
            ->toBase()
            ->selectRaw(
                "{$day} as day,"
                ." sum(case when direction = 'outbound' and status in ('sent', 'delivered', 'read') then 1 else 0 end) as sent,"
                ." sum(case when direction = 'outbound' and status in ('delivered', 'read') then 1 else 0 end) as delivered,"
                ." sum(case when direction = 'outbound' and status = 'read' then 1 else 0 end) as read_count,"
                ." sum(case when direction = 'inbound' then 1 else 0 end) as inbound"
            )
            ->groupBy('day')
            ->get()
            ->keyBy('day');
    }

    /** Recovered carts per local day (by recovered_at), keyed by "YYYY-MM-DD". */
    private function recoveredSeries(Shop $shop, Carbon $startUtc, int $offsetSeconds): array
    {
        $day = $this->localDate('recovered_at', $offsetSeconds);

        return $shop->checkouts()
            ->where('status', 'recovered')
            ->where('recovered_at', '>=', $startUtc)
            ->toBase()
            ->selectRaw("{$day} as day, count(*) as c")
            ->groupBy('day')
            ->get()
            ->mapWithKeys(fn ($row): array => [$row->day => (int) $row->c])
            ->all();
    }

    /**
     * A SQL expression giving the shop-local date of a UTC timestamp column, by
     * shifting the current UTC offset. Driver-aware; $offsetSeconds is an int we
     * compute, so it's safe to inline.
     */
    private function localDate(string $column, int $offsetSeconds): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "DATE({$column} + INTERVAL {$offsetSeconds} SECOND)",
            'pgsql' => "to_char(({$column} + ({$offsetSeconds} || ' seconds')::interval), 'YYYY-MM-DD')",
            default => "date({$column}, '".($offsetSeconds >= 0 ? '+' : '').$offsetSeconds." seconds')",
        };
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
