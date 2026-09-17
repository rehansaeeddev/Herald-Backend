<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\Commerce\SendQueue;
use App\Services\WhatsApp\Concerns\HandlesInboundKeywords;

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
    use HandlesInboundKeywords;

    /** "cancel"/"end" are deliberately excluded — they collide with order/COD replies. */
    private const OPT_OUT = ['stop', 'unsubscribe', 'unsub', 'quit', 'stop promotions', 'opt out', 'optout'];

    private const OPT_IN = ['start', 'subscribe', 'resume', 'unstop'];

    public function __construct(
        private readonly CloudApi $cloudApi,
        private readonly SendQueue $sendQueue,
    ) {}

    /** @return 'opt_out'|'opt_in'|null */
    public function intent(?string $body): ?string
    {
        $normalized = $this->normalizeKeyword((string) $body);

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

        // Opting out cancels any marketing sends still queued for this contact
        // (item 34) — a recovery nudge or campaign must not follow a STOP.
        if ($intent === 'opt_out') {
            $this->sendQueue->cancelPendingMarketing($shop, $contact);
        }

        // Audit trail carries ids only — never a name or number.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => $intent === 'opt_out' ? 'Contact opted out via keyword.' : 'Contact opted in via keyword.',
            'meta' => ['type' => 'consent', 'contact_id' => $contact->id, 'consent' => $target, 'source' => 'keyword'],
        ]);

        if (config('whatsapp.consent_autoreply', true)) {
            $text = $intent === 'opt_out'
                ? (string) __('whatsapp.opt_out_confirmation')
                : (string) __('whatsapp.opt_in_confirmation');
            $this->sendAutoReply($shop, $conversation, $contact, $connection, $text);
        }

        return true;
    }
}
