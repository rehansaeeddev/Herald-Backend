<?php

namespace App\Services\Commerce;

use App\Models\Automation;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Per-automation performance counters (item 31b), computed from the messages an
 * automation's sends produced — never from stored columns, which drift. Mirrors
 * CampaignStats: each automation_send row gets its message_id set by the SendQueue
 * worker once it goes out; this joins those rows to messages and counts by
 * delivery status. One grouped query serves the whole list (automations are few).
 *
 * "Read" depends on WhatsApp read receipts, which the customer's privacy settings
 * can suppress — so a low read rate is honest, not a bug. Clicks are not tracked
 * at all (no link instrumentation), so there is deliberately no click figure here.
 */
class AutomationStats
{
    /**
     * Counters for every automation of a shop, keyed by automation id.
     *
     * @return array<int, array{sent: int, delivered: int, read: int}>
     */
    public function forShop(Shop $shop): array
    {
        $rows = DB::table('scheduled_sends as ss')
            ->join('messages as m', 'm.id', '=', 'ss.message_id')
            ->where('ss.shop_id', $shop->id)
            ->where('ss.kind', 'automation_send')
            ->whereNotNull('ss.automation_id')
            ->groupBy('ss.automation_id')
            ->selectRaw(
                'ss.automation_id as automation_id,'
                ."SUM(CASE WHEN m.status IN ('sent', 'delivered', 'read') THEN 1 ELSE 0 END) as sent,"
                ."SUM(CASE WHEN m.status IN ('delivered', 'read') THEN 1 ELSE 0 END) as delivered,"
                ."SUM(CASE WHEN m.status = 'read' THEN 1 ELSE 0 END) as read"
            )
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->automation_id] = [
                'sent' => (int) $row->sent,
                'delivered' => (int) $row->delivered,
                'read' => (int) $row->read,
            ];
        }

        return $map;
    }

    /**
     * Counters for one automation.
     *
     * @return array{sent: int, delivered: int, read: int}
     */
    public function for(Automation $automation): array
    {
        return $this->forShop($automation->shop)[$automation->id]
            ?? ['sent' => 0, 'delivered' => 0, 'read' => 0];
    }
}
