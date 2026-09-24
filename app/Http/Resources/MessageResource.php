<?php

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The caller's idempotency key — lets the client match an optimistic
            // bubble to its real row (and dedupe on retry).
            'client_message_id' => $this->client_message_id,
            'direction' => $this->direction,
            'from_bot' => $this->from_bot,
            'type' => $this->type,
            'body' => $this->body,
            'template_name' => $this->template_name,
            'media_id' => $this->media_id,
            'media_type' => $this->media_type,
            'media_mime' => $this->media_mime,
            // null | pending | stored | unavailable (item 53) — lets the inbox
            // show "no longer available" honestly instead of a dead attachment.
            'media_status' => $this->media_status,
            'status' => $this->status,
            'error_reason' => $this->error_reason,
            'wa_message_id' => $this->wa_message_id,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
