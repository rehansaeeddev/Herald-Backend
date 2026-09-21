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
     * The counters (sent/delivered/replied) and recipient_count are computed live
     * by the controller — never the stored columns, which drift — and stamped onto
     * the model before it reaches this resource. They're only present when computed
     * (show / single-campaign responses), not on the list, which skips them.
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
            'template_language' => $this->template_language,
            // The variable mapping used, so the detail page can show how a sent or
            // scheduled message was filled ("first_name ← contact first name").
            'template_variables' => $this->template_variables,
            'variable_fallback' => $this->variable_fallback,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            $this->mergeWhen($this->resource->getAttribute('stats_computed') === true, [
                'recipient_count' => (int) $this->recipient_count,
                'sent_count' => (int) $this->sent_count,
                'delivered_count' => (int) $this->delivered_count,
                'replied_count' => (int) $this->replied_count,
            ]),
        ];
    }
}
