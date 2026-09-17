<?php

namespace App\Http\Resources;

use App\Models\Campaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Campaign
 */
class CampaignResource extends JsonResource
{
    /**
     * The counters (sent/delivered/replied) and recipient_count are computed by
     * the controller and stamped onto the model before it reaches this resource,
     * so what's surfaced is always live — never the stored columns, which drift.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'segment_id' => $this->segment_id,
            'template_name' => $this->template_name,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'recipient_count' => (int) ($this->recipient_count ?? 0),
            'sent_count' => (int) $this->sent_count,
            'delivered_count' => (int) $this->delivered_count,
            'replied_count' => (int) $this->replied_count,
            'revenue_cents' => (int) $this->revenue_cents,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
