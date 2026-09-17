<?php

namespace App\Http\Resources;

use App\Models\Automation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Automation
 */
class AutomationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'config' => $this->config ?? [],
            'sends_count' => $this->sends_count,
            'revenue_cents' => $this->revenue_cents,
            'last_sent_at' => $this->last_sent_at?->toIso8601String(),
            'steps' => AutomationStepResource::collection($this->whenLoaded('steps')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
