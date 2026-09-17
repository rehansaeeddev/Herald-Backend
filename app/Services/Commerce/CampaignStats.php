<?php

namespace App\Services\Commerce;

use App\Models\Campaign;
use Illuminate\Support\Facades\DB;

/**
 * Computes a campaign's performance counters from the messages its sends produced
 * (item 33) — never from stored columns, which would drift. Each campaign_send
 * row gets its message_id set by the SendQueue worker (item 34) once it goes out;
 * this joins those rows to messages and counts by delivery status, and counts a
 * reply as a contact answering after the campaign's message reached them.
 *
 * Uses the query builder directly (no relations) so it stays a couple of
 * aggregate queries and never trips preventLazyLoading.
 */
class CampaignStats
{
    /**
     * @return array{sent: int, delivered: int, replied: int}
     */
    public function for(Campaign $campaign): array
    {
        // sent = messages that actually went out; delivered = reached the handset.
        $counts = DB::table('scheduled_sends as ss')
            ->join('messages as m', 'm.id', '=', 'ss.message_id')
            ->where('ss.shop_id', $campaign->shop_id)
            ->where('ss.campaign_id', $campaign->id)
            ->selectRaw(
                "SUM(CASE WHEN m.status IN ('sent', 'delivered', 'read') THEN 1 ELSE 0 END) as sent,"
                ."SUM(CASE WHEN m.status IN ('delivered', 'read') THEN 1 ELSE 0 END) as delivered"
            )
            ->first();

        // replied = recipients who sent an inbound message after ours reached them.
        $replied = DB::table('scheduled_sends as ss')
            ->join('messages as out', 'out.id', '=', 'ss.message_id')
            ->where('ss.shop_id', $campaign->shop_id)
            ->where('ss.campaign_id', $campaign->id)
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('messages as r')
                    ->whereColumn('r.conversation_id', 'out.conversation_id')
                    ->where('r.direction', 'inbound')
                    ->whereColumn('r.id', '>', 'out.id');
            })
            ->distinct()
            ->count('out.conversation_id');

        return [
            'sent' => (int) ($counts->sent ?? 0),
            'delivered' => (int) ($counts->delivered ?? 0),
            'replied' => $replied,
        ];
    }
}
