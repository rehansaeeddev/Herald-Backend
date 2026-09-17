<?php

namespace App\Services\Commerce;

use App\Models\Contact;
use App\Models\Segment;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;

/**
 * TEMPORARY placeholder for the real segments build (owned by the segments
 * branch). Campaigns (item 33) depend ONLY on this documented contract:
 *
 *   query(Shop, ?Segment): Builder — the shop's SUBSCRIBED contacts matching the
 *   segment's criteria (a null segment = all subscribed contacts).
 *
 * The real version replaces this file when the segments branch merges, so keep
 * the signature and behaviour identical and don't lean on anything beyond it.
 */
class SegmentMembers
{
    /**
     * Subscribed contacts for a shop, narrowed by a segment's criteria json.
     *
     * @return Builder<Contact>
     */
    public static function query(Shop $shop, ?Segment $segment): Builder
    {
        $query = Contact::query()
            ->where('shop_id', $shop->id)
            ->where('consent_status', 'subscribed');

        $criteria = $segment?->criteria ?? [];

        if (isset($criteria['min_orders'])) {
            $query->where('orders_count', '>=', (int) $criteria['min_orders']);
        }

        if (isset($criteria['min_spend_cents'])) {
            $query->where('total_spend_cents', '>=', (int) $criteria['min_spend_cents']);
        }

        if (! empty($criteria['tag'])) {
            $query->whereJsonContains('tags', $criteria['tag']);
        }

        return $query;
    }
}
