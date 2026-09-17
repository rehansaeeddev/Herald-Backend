<?php

namespace App\Http\Resources;

use App\Models\AutomationStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AutomationStep
 */
class AutomationStepResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            'template_name' => $this->template_name,
            'delay_minutes' => $this->delay_minutes,
            'body' => $this->body,
        ];
    }
}
