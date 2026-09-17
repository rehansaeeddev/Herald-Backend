<?php

namespace App\Services\WhatsApp\Concerns;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared plumbing for inbound-keyword services (consent STOP/START, COD YES/NO):
 * body normalization for exact matching, and a best-effort one-time auto-reply
 * recorded as an outbound message. The using class must expose a readonly
 * `CloudApi $cloudApi`.
 */
trait HandlesInboundKeywords
{
    /** Lower-case, trim, and strip surrounding punctuation/emoji for exact matching. */
    protected function normalizeKeyword(string $body): string
    {
        $body = mb_strtolower(trim($body));
        $body = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $body) ?? $body;

        return preg_replace('/\s+/', ' ', $body) ?? $body;
    }

    /**
     * Send a confirmation and store it as an outbound message. The 24h window is
     * open (the customer just messaged), so the free-form send is allowed; a
     * failure never propagates.
     */
    protected function sendAutoReply(Shop $shop, Conversation $conversation, Contact $contact, WhatsappConnection $connection, string $text): void
    {
        try {
            $wamid = $this->cloudApi->sendText($connection, (string) $contact->wa_id, $text);
        } catch (Throwable) {
            Log::warning('WhatsApp auto-reply failed to send.', ['contact_id' => $contact->id]);

            return;
        }

        $shop->messages()->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $wamid,
            'direction' => 'outbound',
            'type' => 'text',
            'body' => $text,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $conversation->forceFill([
            'last_message_at' => now(),
            'last_message_preview' => mb_substr($text, 0, 200),
        ])->save();
    }
}
