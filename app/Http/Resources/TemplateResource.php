<?php

namespace App\Http\Resources;

use App\Models\Template;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Template
 */
class TemplateResource extends JsonResource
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
            'language' => $this->language,
            'status' => $this->status?->value,
            'meta_template_id' => $this->meta_template_id,
            'rejection_reason' => $this->rejection_reason,

            // Structure — read from the components blob by the model.
            'body' => $this->body,
            'header' => $this->header,          // {format, text}
            'footer' => $this->footer,
            'buttons' => $this->buttons,        // [{type, text, value}]
            'variables' => $this->body_variables,
            'sample_values' => $this->sample_values,
            'send_spec' => $this->send_spec,    // what a send needs

            'sends_count' => $this->sends_count,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            // Who sends this template — {automations:[names], campaigns:[names]}.
            // Stamped by the controller (index/show); empty on other callers.
            'used_by' => $this->used_by ?? ['automations' => [], 'campaigns' => []],
            'is_draft' => $this->is_draft,
            'can_send' => $this->can_send,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
