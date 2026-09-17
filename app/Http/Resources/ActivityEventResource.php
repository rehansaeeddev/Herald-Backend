<?php

namespace App\Http\Resources;

use App\Models\ActivityEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ActivityEvent
 *
 * Ids only. The activity log is written across the app with generic text and
 * an id-bearing `meta` (contact_id, order_id, …) — never a customer's name,
 * phone or email. This Resource passes those stored fields straight through and
 * deliberately loads no relations, so no personal data can leak into the feed.
 */
class ActivityEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'tone' => $this->tone,
            'text' => $this->text,
            'meta' => $this->meta ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
