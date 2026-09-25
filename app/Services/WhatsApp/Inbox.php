<?php

namespace App\Services\WhatsApp;

use App\Jobs\SyncShopDetails;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\CategoryDisabled;
use App\Services\WhatsApp\Exceptions\NotOptedIn;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\Exceptions\WindowClosed;
use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * The inbox: the conversation list + thread (read), and replying (write).
 */
class Inbox
{
    public function __construct(
        private readonly CloudApi $cloudApi,
        private readonly Connector $connector,
        private readonly PhoneNumber $phone,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  status, unread, search, updated_after
     */
    public function list(Shop $shop, array $filters = [], int $perPage = 30): CursorPaginator
    {
        $query = $shop->conversations()
            ->with('contact')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (array_key_exists('unread', $filters) && $filters['unread'] !== null) {
            $query->where('unread', filter_var($filters['unread'], FILTER_VALIDATE_BOOLEAN));
        }

        // AI review filters (item 63): chats the bot handed to a human, or that it
        // answered on its own (and hasn't since been handed off).
        if (($filters['ai'] ?? null) === 'needs_you') {
            $query->whereNotNull('ai_handoff_at');
        } elseif (($filters['ai'] ?? null) === 'answered') {
            $query->whereNull('ai_handoff_at')
                ->whereHas('messages', fn ($m) => $m->where('from_bot', true));
        }

        if (! empty($filters['updated_after'])) {
            $query->where('updated_at', '>', Carbon::parse($filters['updated_after']));
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.$this->escapeLike((string) $filters['search']).'%';
            $query->whereHas('contact', function ($contact) use ($pattern) {
                $contact->where(function ($q) use ($pattern) {
                    $q->whereRaw("name LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("wa_id LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("phone LIKE ? ESCAPE '\\'", [$pattern]);
                });
            });
        }

        return $query->cursorPaginate($perPage);
    }

    /** A thread's messages, newest first (the client loads older via the cursor). */
    public function thread(Conversation $conversation, int $perPage = 50): CursorPaginator
    {
        return $conversation->messages()
            ->orderByDesc('id')
            ->cursorPaginate($perPage);
    }

    /**
     * Send a reply. Text/media need an open 24h window; templates are business-
     * initiated (approved + consent). The message is recorded as `sending`
     * first, then updated to `sent` (with the wamid) or `failed`.
     *
     * @param  array<string, mixed>  $input  type + type-specific fields + client_message_id
     */
    public function reply(Shop $shop, Conversation $conversation, array $input): Message
    {
        $connection = $shop->loadMissing('whatsappConnection')->whatsappConnection;
        if ($connection === null || $connection->status !== 'connected'
            || blank($connection->access_token) || blank($connection->phone_number_id)) {
            throw new WhatsAppNotConnected('WhatsApp is not connected.');
        }

        $conversation->loadMissing('contact');
        $contact = $conversation->contact;
        $type = (string) $input['type'];
        $clientMessageId = $input['client_message_id'] ?? null;

        // Idempotency: a repeat client_message_id returns the original message.
        if ($clientMessageId !== null) {
            $prior = $shop->messages()->where('client_message_id', $clientMessageId)->first();
            if ($prior !== null) {
                return $prior;
            }
        }

        // Gates (before recording anything).
        if (in_array($type, ['text', 'media'], true) && ! $conversation->window_open) {
            throw new WindowClosed('The 24-hour reply window is closed. Send a template instead.');
        }
        if ($type === 'template') {
            $this->assertTemplateAllowed($shop, $connection, $contact, (string) $input['template'], (string) $input['language']);
        }

        $message = $this->record($shop, $conversation, $input, $clientMessageId);
        // The record() may have returned an existing message on an idempotency race.
        if ($message->status !== 'sending') {
            return $message;
        }

        $to = (string) $contact->wa_id;

        $sent = $this->attemptSend($connection, $message, fn (): string => match ($type) {
            'text' => $this->cloudApi->sendText($connection, $to, (string) $input['body']),
            'template' => $this->cloudApi->sendTemplate($connection, $to, (string) $input['template'], (string) $input['language'], $input['components'] ?? []),
            'media' => $this->sendMedia($connection, $to, $input, $message),
            default => throw new \InvalidArgumentException("Unknown reply type: {$type}"),
        });

        // A human reply clears any AI handoff flag (item 63) — the "Needs you"
        // chip empties once a person has answered. A bot reply doesn't clear it.
        if (empty($input['from_bot']) && $conversation->ai_handoff_at !== null) {
            $conversation->forceFill(['ai_handoff_at' => null])->save();
        }

        return $sent;
    }

    /**
     * Start (or reopen) a thread with a customer. Not a consent event — never
     * touches opt-in. Normalizes the number to one canonical contact.
     *
     * @param  array<string, mixed>  $input  wa_id + optional name/phone/email/shopify_customer_id
     */
    public function start(Shop $shop, array $input): Conversation
    {
        // Lazy fallback: parsing a local number needs the shop's country.
        if ($shop->country_code === null) {
            SyncShopDetails::dispatchSync($shop->id);
            $shop->refresh();
        }

        $waId = $this->phone->normalize($shop, (string) $input['wa_id']);

        $contact = $shop->contacts()->firstOrCreate(['wa_id' => $waId]);
        $details = array_filter([
            'name' => $input['name'] ?? null,
            'phone' => $input['phone'] ?? null,
            'email' => $input['email'] ?? null,
            'shopify_customer_id' => $input['shopify_customer_id'] ?? null,
        ], fn ($value) => $value !== null);
        if ($details !== []) {
            $contact->fill($details)->save();
        }

        // One thread per contact; reopen it if it was closed.
        $conversation = $shop->conversations()->firstOrCreate(
            ['contact_id' => $contact->id],
            ['status' => 'open', 'last_message_at' => now()],
        );
        if ($conversation->status === 'closed') {
            $conversation->forceFill(['status' => 'open'])->save();
        }

        return $conversation->load('contact');
    }

    /**
     * Mark a thread read: clear unread, flip its inbound messages to read, and
     * send a single read receipt for the latest inbound message (Meta marks the
     * earlier ones read automatically). Best-effort on the receipt.
     */
    public function markRead(Shop $shop, Conversation $conversation): void
    {
        $conversation->forceFill(['unread' => false])->save();

        $shop->messages()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->where('status', '!=', 'read')
            ->update(['status' => 'read']);

        $latest = $shop->messages()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->whereNotNull('wa_message_id')
            ->orderByDesc('id')
            ->first();

        $connection = $shop->loadMissing('whatsappConnection')->whatsappConnection;
        if ($latest !== null && $connection !== null && $connection->status === 'connected') {
            try {
                $this->cloudApi->markRead($connection, (string) $latest->wa_message_id);
            } catch (WhatsAppApiException) {
                // read receipts are best-effort
            }
        }
    }

    public function resolve(Conversation $conversation): void
    {
        // Resolving also clears the AI handoff flag (item 63).
        $conversation->forceFill(['status' => 'closed', 'unread' => false, 'ai_handoff_at' => null])->save();
    }

    /** Record (or withdraw) a contact's consent, with source, timestamp, and a log. */
    public function setOptIn(Shop $shop, Conversation $conversation, bool $optIn, string $source = 'manual'): Contact
    {
        $conversation->loadMissing('contact');
        $contact = $conversation->contact;

        $contact->forceFill([
            'consent_status' => $optIn ? 'subscribed' : 'unsubscribed',
            'opt_in_source' => $optIn ? $source : null,
            'opt_in_at' => $optIn ? now() : null,
        ])->save();

        // Audit trail carries ids only — never a customer's name or number.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => $optIn ? 'Contact opted in.' : 'Contact opted out.',
            'meta' => ['type' => 'consent', 'contact_id' => $contact->id, 'consent' => $optIn ? 'subscribed' : 'unsubscribed'],
        ]);

        return $contact;
    }

    // ---- internals --------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     */
    private function record(Shop $shop, Conversation $conversation, array $input, ?string $clientMessageId): Message
    {
        $type = (string) $input['type'];
        $messageType = $type === 'media' ? $input['media_type']->value : $type;
        $body = $input['body'] ?? ($input['caption'] ?? null);
        $templateName = $type === 'template' ? (string) $input['template'] : null;

        try {
            $message = $shop->messages()->create([
                'conversation_id' => $conversation->id,
                'client_message_id' => $clientMessageId,
                'direction' => 'outbound',
                // AI auto-replies pass from_bot so they render with a Bot badge and
                // count toward the assistant's rate caps.
                'from_bot' => (bool) ($input['from_bot'] ?? false),
                'type' => $messageType,
                'body' => $body,
                'template_name' => $templateName,
                'status' => 'sending',
            ]);
        } catch (QueryException $e) {
            // Idempotency race: another request just inserted the same key.
            $existing = $clientMessageId !== null
                ? $shop->messages()->where('client_message_id', $clientMessageId)->first()
                : null;
            if ($existing !== null) {
                return $existing;
            }

            throw $e;
        }

        $conversation->forceFill([
            'last_message_preview' => $this->preview($messageType, $body, $templateName),
            'last_message_at' => now(),
            'unread' => false,
        ])->save();

        return $message;
    }

    private function attemptSend(WhatsappConnection $connection, Message $message, Closure $send): Message
    {
        try {
            $wamid = $send();
            $message->forceFill(['wa_message_id' => $wamid, 'status' => 'sent'])->save();
        } catch (WhatsAppApiException $e) {
            $message->forceFill(['status' => 'failed', 'error_reason' => $e->getMessage()])->save();

            if ($e->isWindowClosed()) {
                throw new WindowClosed('The 24-hour reply window closed before the message sent.');
            }
            if ($e instanceof WhatsAppReauthRequired) {
                $this->connector->markReauthRequired($connection, $e->getMessage());
            }

            throw $e;
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function sendMedia(WhatsappConnection $connection, string $to, array $input, Message $message): string
    {
        /** @var MediaType $mediaType */
        $mediaType = $input['media_type'];

        $mediaId = $this->cloudApi->uploadMedia($connection, $input['contents'], $input['filename'], $input['mime']);

        $message->forceFill([
            'media_id' => $mediaId,
            'media_type' => $mediaType->value,
            'media_mime' => $input['mime'],
        ])->save();

        $filename = $mediaType === MediaType::Document ? $input['filename'] : null;

        return $this->cloudApi->sendMedia($connection, $to, $mediaType, ['id' => $mediaId], $input['caption'] ?? null, $filename);
    }

    private function assertTemplateAllowed(Shop $shop, WhatsappConnection $connection, Contact $contact, string $name, string $language): void
    {
        $template = $shop->templates()->where('name', $name)->where('language', $language)->first();
        if ($template === null || ! $template->status->canSend()) {
            throw new TemplateNotApproved("Template '{$name}' ({$language}) is not approved for this shop.");
        }

        $subscribed = $contact->consent_status === 'subscribed';

        if ($template->category === 'marketing') {
            if (! $connection->allow_marketing) {
                throw new CategoryDisabled('Marketing messages are disabled for this shop.');
            }
            if (! $subscribed) {
                throw new NotOptedIn('This contact has not opted in to marketing.');
            }

            return;
        }

        // utility / authentication
        if (! $connection->allow_utility) {
            throw new CategoryDisabled('Utility messages are disabled for this shop.');
        }
        if ($connection->require_opt_in && ! $subscribed) {
            throw new NotOptedIn('This contact has not opted in.');
        }
    }

    private function preview(string $type, ?string $body, ?string $templateName): string
    {
        if ($body !== null && $body !== '') {
            return mb_substr($body, 0, 120);
        }
        if ($templateName !== null) {
            return "Template: {$templateName}";
        }

        return '['.$type.']';
    }

    /** Escapes LIKE wildcards so a user's %, _ or \ is matched literally. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
