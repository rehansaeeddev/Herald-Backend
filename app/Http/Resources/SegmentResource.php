<?php

namespace App\Http\Resources;

use App\Models\Segment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Segment
 */
class SegmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'criteria' => $this->criteria ?? [],
            'is_system' => $this->is_system,
            'member_count' => $this->cached_count,
            // Unsent campaigns targeting this segment. Deleting the segment nulls
            // their FK → they broaden to all subscribed contacts, so the UI warns
            // with these names before deleting.
            'used_by_campaigns' => $this->campaigns()
                ->whereIn('status', ['scheduled', 'sending'])
                ->orderBy('name')
                ->pluck('name')
                ->all(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
