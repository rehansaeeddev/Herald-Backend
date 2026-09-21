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
            // False → stuck on a trigger we can't fire yet; the UI shows "Trigger
            // not available yet" (never "Paused") and the builder lets them switch.
            'trigger_supported' => $this->resource->triggerSupported(),
            'status' => $this->status,
            'config' => $this->config ?? [],
            // Funnel counters computed live from the messages this automation's
            // sends produced (stamped by the controller). Revenue is intentionally
            // absent — nothing attributes an order to an automation (see TASKS.md).
            'sent_count' => (int) ($this->sent_count ?? 0),
            'delivered_count' => (int) ($this->delivered_count ?? 0),
            'read_count' => (int) ($this->read_count ?? 0),
            'last_sent_at' => $this->last_sent_at?->toIso8601String(),
            'steps' => AutomationStepResource::collection($this->whenLoaded('steps')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
