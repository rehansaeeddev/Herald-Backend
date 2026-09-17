<?php

namespace App\Services\Contacts;

use App\Models\Shop;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read + bulk-consent operations for the Contacts page (item 23a). CSV import
 * (item 23b) lives in ContactImporter. Every query is scoped to the shop and the
 * heavy lifting (filter/sort/stats) is done in SQL, not in memory.
 */
class ContactDirectory
{
    /** Whitelisted sort keys → column. Anything else falls back to the default. */
    public const SORTS = [
        'last_message_at' => 'last_message_at',
        'total_spend_cents' => 'total_spend_cents',
        'orders_count' => 'orders_count',
        'name' => 'name',
        'created_at' => 'created_at',
    ];

    /**
     * @param  array{consent?: ?string, search?: ?string, sort?: ?string, dir?: ?string, per_page?: int}  $filters
     */
    public function paginate(Shop $shop, array $filters): LengthAwarePaginator
    {
        $query = $shop->contacts();

        if (! empty($filters['consent'])) {
            $query->where('consent_status', $filters['consent']);
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.$this->escapeLike($filters['search']).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("name LIKE ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("phone LIKE ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("wa_id LIKE ? ESCAPE '\\'", [$pattern]));
        }

        // Only sort by a whitelisted column; id is a stable tie-breaker so paging
        // never repeats or skips a row when the sort column ties (or is null).
        $sort = self::SORTS[$filters['sort'] ?? ''] ?? 'last_message_at';
        $dir = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return $query
            ->orderBy($sort, $dir)
            ->orderBy('id', 'asc')
            ->paginate($filters['per_page'] ?? 25);
    }

    /**
     * @return array{all: int, subscribed: int, unsubscribed: int, none: int, opt_in_rate: int}
     */
    public function stats(Shop $shop): array
    {
        $counts = $shop->contacts()
            ->selectRaw('consent_status, count(*) as aggregate')
            ->groupBy('consent_status')
            ->pluck('aggregate', 'consent_status');

        $subscribed = (int) ($counts['subscribed'] ?? 0);
        $unsubscribed = (int) ($counts['unsubscribed'] ?? 0);
        $none = (int) ($counts['none'] ?? 0);
        $all = (int) $counts->sum();

        return [
            'all' => $all,
            'subscribed' => $subscribed,
            'unsubscribed' => $unsubscribed,
            'none' => $none,
            'opt_in_rate' => $all > 0 ? (int) round($subscribed / $all * 100) : 0,
        ];
    }

    /**
     * Bulk consent change, scoped to the shop, with an audit event.
     *
     * @param  array<int, int>  $ids
     * @return int  contacts updated
     */
    public function setConsent(Shop $shop, array $ids, string $consent, string $actor): int
    {
        $subscribing = $consent === 'subscribed';

        $count = $shop->contacts()->whereIn('id', $ids)->update([
            'consent_status' => $consent,
            'opt_in_source' => $subscribing ? 'manual' : null,
            'opt_in_at' => $subscribing ? now() : null,
        ]);

        if ($count > 0) {
            $shop->activityEvents()->create([
                'category' => 'system',
                'tone' => 'info',
                'text' => ucfirst($consent)." {$count} contact".($count === 1 ? '' : 's').'.',
                'meta' => ['type' => 'contact_consent', 'consent' => $consent, 'count' => $count, 'by' => $actor],
            ]);
        }

        return $count;
    }

    /** Escapes LIKE wildcards so a user's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
