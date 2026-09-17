<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Concerns\HandlesInboundKeywords;

/**
 * Handles a customer's reply to a cash-on-delivery confirmation (item 30). A
 * YES/NO reply flips the contact's most-recent pending COD order to confirmed or
 * declined, and — only on a real change — sends a one-time acknowledgement.
 *
 * Exact match on the normalised body, and decline wins any ambiguity (a false
 * confirm ships an unwanted COD order; a false decline is merely cautious).
 */
class CodKeywords
{
    use HandlesInboundKeywords;

    private const CONFIRM = ['yes', 'confirm', 'ok', 'okay', 'haan', 'han'];

    private const DECLINE = ['no', 'cancel', 'decline', 'nahi', 'nahin'];

    public function __construct(private readonly CloudApi $cloudApi) {}

    /** @return 'confirm'|'decline'|null */
    public function intent(?string $body): ?string
    {
        $normalized = $this->normalizeKeyword((string) $body);

        return match (true) {
            $normalized === '' => null,
            in_array($normalized, self::DECLINE, true) => 'decline', // decline wins ties
            in_array($normalized, self::CONFIRM, true) => 'confirm',
            default => null,
        };
    }

    /**
     * Apply a YES/NO reply to the contact's newest pending COD order. Returns true
     * if an order's status changed.
     */
    public function apply(Shop $shop, Conversation $conversation, Contact $contact, WhatsappConnection $connection, ?string $body): bool
    {
        $intent = $this->intent($body);
        if ($intent === null) {
            return false;
        }

        $order = $shop->orders()
            ->where('wa_id', $contact->wa_id)
            ->where('is_cod', true)
            ->where('cod_status', 'pending')
            ->latest('id')
            ->first();

        if ($order === null) {
            return false; // nothing awaiting confirmation
        }

        $target = $intent === 'confirm' ? 'confirmed' : 'declined';
        $order->forceFill(['cod_status' => $target])->save();

        // Audit trail carries ids only.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => $intent === 'confirm' ? 'success' : 'warning',
            'text' => $intent === 'confirm' ? 'COD order confirmed by the customer.' : 'COD order declined by the customer.',
            'meta' => ['type' => 'cod', 'order_id' => $order->id, 'cod_status' => $target],
        ]);

        if (config('whatsapp.cod_autoreply', true)) {
            $text = $intent === 'confirm'
                ? (string) __('whatsapp.cod_confirmed')
                : (string) __('whatsapp.cod_declined');
            $this->sendAutoReply($shop, $conversation, $contact, $connection, $text);
        }

        return true;
    }
}
