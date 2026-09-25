<?php

namespace App\Http\Resources;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'unread' => $this->unread,
            'window_open' => $this->window_open,
            'window_expires_at' => $this->window_expires_at?->toIso8601String(),
            'last_message_preview' => $this->last_message_preview,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'tags' => $this->tags ?? [],
            // AI review state (item 63): handed to a human, and per-chat pause.
            'ai_handoff_at' => $this->ai_handoff_at?->toIso8601String(),
            'ai_paused' => (bool) $this->ai_paused,
            'contact' => new ContactResource($this->whenLoaded('contact')),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
