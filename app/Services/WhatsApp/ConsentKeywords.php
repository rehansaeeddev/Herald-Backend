<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Handles inbound STOP/UNSUBSCRIBE (opt-out) and START/SUBSCRIBE (opt-in)
 * keywords (item 25). WhatsApp's Cloud API doesn't process these itself, so the
 * app must: a matching message changes the contact's consent and — only when the
 * consent actually changes — sends a one-time confirmation.
 *
 * Matching is exact on the whole normalised message, so "STOP" and a tapped
 * "Stop promotions" button opt out, but "can you stop my order?" does not.
 */
class ConsentKeywords
{
    /** "cancel"/"end" are deliberately excluded — they collide with order/COD replies. */
    private const OPT_OUT = ['stop', 'unsubscribe', 'unsub', 'quit', 'stop promotions', 'opt out', 'optout'];

    private const OPT_IN = ['start', 'subscribe', 'resume', 'unstop'];

    public function __construct(private readonly CloudApi $cloudApi) {}

    /** @return 'opt_out'|'opt_in'|null */
    public function intent(?string $body): ?string
    {
        $normalized = $this->normalize((string) $body);

        return match (true) {
            $normalized === '' => null,
            in_array($normalized, self::OPT_OUT, true) => 'opt_out',
            in_array($normalized, self::OPT_IN, true) => 'opt_in',
            default => null,
        };
    }

    /**
     * Apply a keyword's consent change to the contact. Returns true if consent
     * actually changed (in which case a confirmation may have been sent).
     */
    public function apply(Shop $shop, Conversation $conversation, Contact $contact, WhatsappConnection $connection, ?string $body): bool
    {
        $intent = $this->intent($body);
        if ($intent === null) {
            return false;
        }

        $target = $intent === 'opt_out' ? 'unsubscribed' : 'subscribed';
        if ($contact->consent_status === $target) {
            return false; // no change → no confirmation, no log
        }

        $contact->forceFill([
            'consent_status' => $target,
            'opt_in_source' => $intent === 'opt_in' ? 'keyword' : null,
            'opt_in_at' => $intent === 'opt_in' ? now() : null,
        ])->save();

        // Audit trail carries ids only — never a name or number.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => $intent === 'opt_out' ? 'Contact opted out via keyword.' : 'Contact opted in via keyword.',
            'meta' => ['type' => 'consent', 'contact_id' => $contact->id, 'consent' => $target, 'source' => 'keyword'],
        ]);

        if (config('whatsapp.consent_autoreply', true)) {
            $this->confirm($shop, $conversation, $contact, $connection, $intent);
        }

        return true;
    }

    private function confirm(Shop $shop, Conversation $conversation, Contact $contact, WhatsappConnection $connection, string $intent): void
    {
        $text = $intent === 'opt_out'
            ? (string) __('whatsapp.opt_out_confirmation')
            : (string) __('whatsapp.opt_in_confirmation');

        try {
            // The 24h window is open (they just messaged), so this free-form send
            // is allowed. A failure must never fail the webhook.
            $wamid = $this->cloudApi->sendText($connection, (string) $contact->wa_id, $text);
        } catch (Throwable) {
            Log::warning('WhatsApp consent confirmation failed to send.', ['contact_id' => $contact->id]);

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

    private function normalize(string $body): string
    {
        $body = mb_strtolower(trim($body));
        // Strip leading/trailing punctuation, symbols and whitespace (e.g. "STOP.", "🛑 stop").
        $body = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $body) ?? $body;
        // Collapse internal whitespace so "stop  promotions" matches "stop promotions".
        return preg_replace('/\s+/', ' ', $body) ?? $body;
    }
}
