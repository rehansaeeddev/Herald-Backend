<?php

namespace App\Services\Commerce;

use App\Models\Segment;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;

/**
 * Works out which contacts belong to a segment (item 32).
 *
 * A segment is ALWAYS opted-in only: the query starts from the shop's subscribed
 * contacts and narrows by the segment's criteria ({min_orders?, min_spend_cents?,
 * tag?}). A null segment means "every subscribed contact" — no extra filter.
 *
 * This is the single place membership is computed, so counts, the members list and
 * campaign recipients all agree and a campaign can never reach someone who hasn't
 * opted in. An absent criteria key never filters on that dimension.
 */
class SegmentMembers
{
    /**
     * Query builder for $shop's subscribed contacts matching $segment.
     * A null $segment resolves to all of the shop's subscribed contacts.
     */
    public function query(Shop $shop, ?Segment $segment): Builder
    {
        // getQuery() keeps the shop_id constraint from the relation while giving
        // us a plain Eloquent builder (not the HasMany) to return and chain on.
        $query = $shop->contacts()->getQuery()->subscribed();

        $criteria = $segment?->criteria ?? [];

        $minOrders = (int) ($criteria['min_orders'] ?? 0);
        if ($minOrders > 0) {
            $query->where('orders_count', '>=', $minOrders);
        }

        $minSpend = (int) ($criteria['min_spend_cents'] ?? 0);
        if ($minSpend > 0) {
            $query->where('total_spend_cents', '>=', $minSpend);
        }

        $tag = $criteria['tag'] ?? null;
        if (is_string($tag) && $tag !== '') {
            $query->whereJsonContains('tags', $tag);
        }

        return $query;
    }
}
