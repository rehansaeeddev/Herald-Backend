<?php

namespace App\Jobs;

use App\Enums\TemplateStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\Ai\AutoReplyPolicy;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\CodKeywords;
use App\Services\WhatsApp\ConsentKeywords;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one Meta webhook payload. Routed per change by phone_number_id, so
 * a payload can carry data for several numbers/shops. Idempotent: a re-delivered
 * message is a no-op (the unique (shop_id, wa_message_id) index backs this up).
 */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** Seconds to wait before retrying when an outbound message isn't stored yet. */
    private const RETRY_DELAY = 10;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function handle(): void
    {
        $needsRetry = false;

        foreach ($this->payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                // Template review status flips are WABA-scoped (entry.id is the
                // WABA) and carry no phone metadata — route them separately.
                if (data_get($change, 'field') === 'message_template_status_update') {
                    $this->handleTemplateStatus((string) data_get($entry, 'id', ''), (array) ($change['value'] ?? []));

                    continue;
                }

                $needsRetry = $this->handleChange($change['value'] ?? []) || $needsRetry;
            }
        }

        // A status can arrive before our synchronous send has stored the wamid.
        // The job is idempotent, so retry the whole thing a few times with a
        // delay rather than dropping the status update.
        if ($needsRetry && $this->job !== null && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_DELAY);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return bool whether a status referenced a not-yet-stored message
     */
    private function handleChange(array $value): bool
    {
        $phoneNumberId = data_get($value, 'metadata.phone_number_id');

        $connection = WhatsappConnection::query()
            ->with('shop')
            ->where('phone_number_id', $phoneNumberId)
            ->where('status', 'connected')
            ->first();

        if ($connection === null) {
            // Unknown number: log and drop. Never fall back to another shop.
            Log::info('WhatsApp webhook for an unknown number, dropped.', ['phone_number_id' => $phoneNumberId]);

            return false;
        }

        $shop = $connection->shop;
        $contactName = data_get($value, 'contacts.0.profile.name');

        foreach ($value['messages'] ?? [] as $message) {
            $this->handleInbound($connection, (array) $message, is_string($contactName) ? $contactName : null);
        }

        // Calling isn't supported (item 58). A `calls` event would otherwise fall
        // through here silently — handle it defensively so it's visible and the
        // caller isn't left hanging.
        foreach ($value['calls'] ?? [] as $call) {
            $this->handleCall($connection, (array) $call, is_string($contactName) ? $contactName : null);
        }

        $needsRetry = false;
        foreach ($value['statuses'] ?? [] as $status) {
            $needsRetry = $this->handleStatus($shop, (array) $status) || $needsRetry;
        }

        return $needsRetry;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleInbound(WhatsappConnection $connection, array $message, ?string $contactName): void
    {
        $shop = $connection->shop;

        $wamid = (string) ($message['id'] ?? '');
        if ($wamid === '') {
            return;
        }

        // Idempotent no-op on re-delivery.
        if ($shop->messages()->where('wa_message_id', $wamid)->exists()) {
            return;
        }

        $waId = (string) ($message['from'] ?? '');
        // Meta sends Unix timestamps as strings.
        $sentAt = Carbon::createFromTimestamp((int) ($message['timestamp'] ?? time()));

        $contact = $shop->contacts()->firstOrCreate(['wa_id' => $waId]);
        if ($contactName !== null && $contact->name !== $contactName) {
            $contact->name = $contactName;
        }
        $contact->last_message_at = $sentAt;
        $contact->save();

        // Fill in details from Shopify for a brand-new contact (best-effort).
        if ($contact->wasRecentlyCreated) {
            EnrichContact::dispatch($contact->id);
        }

        // last_message_at is NOT NULL — set it at creation, before the update below.
        $conversation = $shop->conversations()->firstOrCreate(
            ['contact_id' => $contact->id],
            ['last_message_at' => $sentAt],
        );

        // A reaction isn't a message of its own — attach the emoji to the message
        // it targets (item 55) rather than storing a blank standalone row.
        if ((string) ($message['type'] ?? '') === 'reaction') {
            $this->handleReaction($shop, $conversation, $message, $sentAt);

            return;
        }

        $parsed = $this->parseContent($message);
        $mediaId = $parsed['media_id'];

        $stored = $shop->messages()->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $wamid,
            'direction' => 'inbound',
            'type' => $parsed['type'],
            'body' => $parsed['body'],
            'media_id' => $mediaId,
            'media_type' => $mediaId !== null ? $parsed['type'] : null,
            'media_mime' => $parsed['media_mime'],
            // Media is archived from Meta before it ages out (item 53).
            'media_status' => $mediaId !== null ? 'pending' : null,
            'is_voice' => $parsed['is_voice'],
            'media_filename' => $parsed['media_filename'],
            'payload' => $parsed['payload'],
            'status' => 'received',
            'sent_at' => $sentAt,
        ]);

        // Download and cache the media now rather than hoping a merchant opens it
        // within Meta's ~30-day retention (queued, retried, capped).
        if ($mediaId !== null) {
            ArchiveWhatsAppMedia::dispatch($stored->id);
        }

        $conversation->forceFill([
            'status' => 'open',
            'unread' => true,
            'last_message_at' => $sentAt,
            'last_message_preview' => $this->preview($parsed),
            // The 24-hour customer-service window re-opens on each inbound message.
            'window_expires_at' => $sentAt->copy()->addDay(),
        ])->save();

        // Opt-out/opt-in keywords (STOP / UNSUBSCRIBE / START …) — item 25.
        $consentHandled = app(ConsentKeywords::class)->apply($shop, $conversation, $contact, $connection, $parsed['body']);
        // COD confirmation replies (YES / NO) — item 30.
        $codHandled = app(CodKeywords::class)->apply($shop, $conversation, $contact, $connection, $parsed['body']);

        // AI auto-reply (item 42 stage 2) — only when a keyword didn't already
        // answer and the cheap eligibility guards pass. The queued job re-checks
        // everything and does the sending; the webhook just decides to enqueue.
        if (! $consentHandled && ! $codHandled
            && app(AutoReplyPolicy::class)->shouldConsider($conversation, $connection, $stored)) {
            AutoReplyToConversation::dispatch($conversation->id, $stored->id);
        }
    }

    /**
     * A `calls` webhook event (item 58). We don't offer calling, so it never
     * "rings" — we log it (ids-only) and, once per call, record the attempt and
     * optionally send a "please message us" reply. Meta can send several events
     * for one call; the stateful side-effects are de-duped by the call id.
     *
     * @param  array<string, mixed>  $call
     */
    private function handleCall(WhatsappConnection $connection, array $call, ?string $contactName): void
    {
        $callId = (string) ($call['id'] ?? '');
        $event = (string) ($call['event'] ?? ($call['status'] ?? ''));
        $from = (string) ($call['from'] ?? '');

        // Visible on every event; never carries a name or number.
        Log::info('WhatsApp call event received (calling is not supported).', [
            'shop_id' => $connection->shop_id,
            'call_id' => $callId,
            'event' => $event,
        ]);

        // Can't attribute a call with no sender — nothing more to do.
        if ($from === '') {
            return;
        }

        // Do the stateful work once per call, whatever repeat events arrive.
        $dedupeKey = 'wa_call_reply:'.$connection->id.':'.($callId !== '' ? $callId : $from);
        if (! Cache::add($dedupeKey, true, now()->addDay())) {
            return;
        }

        $shop = $connection->shop;
        $contact = $shop->contacts()->firstOrCreate(['wa_id' => $from]);
        if ($contactName !== null && $contact->name !== $contactName) {
            $contact->name = $contactName;
            $contact->save();
        }

        $conversation = $shop->conversations()->firstOrCreate(
            ['contact_id' => $contact->id],
            ['last_message_at' => now()],
        );
        $conversation->forceFill([
            'status' => 'open',
            'unread' => true,
            'last_message_at' => now(),
            'last_message_preview' => '📞 Tried to call',
        ])->save();

        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => 'Customer tried to call (calling not supported).',
            'meta' => ['type' => 'call', 'contact_id' => $contact->id, 'call_id' => $callId],
        ]);

        if (config('whatsapp.calls.auto_reply')) {
            $text = (string) (config('whatsapp.calls.auto_reply_message') ?: __('whatsapp.calls_unsupported'));
            $this->sendCallAutoReply($shop, $conversation, $contact, $connection, $text);
        }
    }

    /**
     * Best-effort "we don't take calls" reply, stored as an outbound message.
     * Mirrors the keyword auto-reply path; a failure never propagates.
     */
    private function sendCallAutoReply(Shop $shop, Conversation $conversation, Contact $contact, WhatsappConnection $connection, string $text): void
    {
        try {
            $wamid = app(CloudApi::class)->sendText($connection, (string) $contact->wa_id, $text);
        } catch (Throwable) {
            Log::warning('WhatsApp call auto-reply failed to send.', ['contact_id' => $contact->id]);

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

    /**
     * Meta's message_template_status_update webhook — an instant review-status
     * flip for one template. WABA-scoped (entry.id is the WABA id), so it updates
     * every connected shop that shares the account. A template we haven't synced
     * yet is ignored; the next sync will pick it up.
     *
     * @param  array<string, mixed>  $value
     */
    private function handleTemplateStatus(string $wabaId, array $value): void
    {
        $event = (string) data_get($value, 'event', '');
        if ($wabaId === '' || $event === '') {
            return;
        }

        $status = TemplateStatus::fromMeta($event);
        $name = (string) data_get($value, 'message_template_name', '');
        $language = (string) data_get($value, 'message_template_language', '');

        $metaId = data_get($value, 'message_template_id');
        $metaId = ($metaId !== null && $metaId !== '') ? (string) $metaId : null;

        $reason = data_get($value, 'reason');
        $reason = (is_string($reason) && $reason !== '' && strtolower($reason) !== 'none') ? $reason : null;

        WhatsappConnection::query()
            ->where('waba_id', $wabaId)
            ->where('status', 'connected')
            ->with('shop')
            ->get()
            ->each(function (WhatsappConnection $connection) use ($status, $name, $language, $metaId, $reason): void {
                $shop = $connection->shop;
                if ($shop === null) {
                    return;
                }

                $template = null;
                if ($metaId !== null) {
                    $template = $shop->templates()->where('meta_template_id', $metaId)->first();
                }
                if ($template === null && $name !== '') {
                    $query = $shop->templates()->where('name', $name);
                    if ($language !== '') {
                        $query->where('language', $language);
                    }
                    $template = $query->first();
                }
                if ($template === null) {
                    return;
                }

                $template->status = $status;
                if ($status === TemplateStatus::Approved) {
                    $template->rejection_reason = null;
                } elseif ($reason !== null) {
                    $template->rejection_reason = $reason;
                }
                if ($metaId !== null && blank($template->meta_template_id)) {
                    $template->meta_template_id = $metaId;
                }
                $template->save();
            });
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function handleStatus(Shop $shop, array $status): bool
    {
        $wamid = (string) ($status['id'] ?? '');
        if ($wamid === '') {
            return false;
        }

        $message = $shop->messages()->where('wa_message_id', $wamid)->first();
        if ($message === null) {
            return true; // outbound not stored yet — signal a retry
        }

        $new = (string) ($status['status'] ?? '');

        if ($new === 'failed') {
            $error = (array) data_get($status, 'errors.0', []);
            $message->forceFill([
                'status' => 'failed',
                'error_reason' => trim(((string) data_get($error, 'code', '')).': '.((string) data_get($error, 'title', '')), ': '),
            ])->save();

            return false;
        }

        // Only move a status forward — Meta can deliver these out of order.
        $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        if (($rank[$new] ?? 0) > ($rank[$message->status] ?? 0)) {
            $message->forceFill(['status' => $new])->save();
        }

        return false;
    }

    /**
     * Attach a customer's reaction to the message it targets rather than storing
     * a blank standalone row (item 55). An empty emoji means the reaction was
     * removed. A reaction to a message we never stored is logged (ids-only) and
     * dropped — there's nothing to attach it to.
     *
     * @param  array<string, mixed>  $message
     */
    private function handleReaction(Shop $shop, Conversation $conversation, array $message, Carbon $sentAt): void
    {
        $targetWamid = (string) data_get($message, 'reaction.message_id', '');
        if ($targetWamid === '') {
            return;
        }

        $target = $shop->messages()->where('wa_message_id', $targetWamid)->first();
        if ($target === null) {
            Log::info('WhatsApp reaction for an unknown message, dropped.', ['wa_message_id' => $targetWamid]);

            return;
        }

        $emoji = (string) data_get($message, 'reaction.emoji', '');
        $target->forceFill(['reaction_emoji' => $emoji !== '' ? $emoji : null])->save();

        // A reaction is customer activity: it reopens the 24-hour window and
        // marks the thread unread so the agent sees it.
        $conversation->forceFill([
            'status' => 'open',
            'unread' => true,
            'last_message_at' => $sentAt,
            'last_message_preview' => $emoji !== '' ? 'Reacted '.$emoji : 'Removed a reaction',
            'window_expires_at' => $sentAt->copy()->addDay(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{type: string, body: ?string, media_id: ?string, media_mime: ?string, is_voice: bool, media_filename: ?string, payload: ?array<string, mixed>}
     */
    private function parseContent(array $message): array
    {
        $type = (string) ($message['type'] ?? 'text');

        $parsed = [
            'type' => $type,
            'body' => null,
            'media_id' => null,
            'media_mime' => null,
            'is_voice' => false,
            'media_filename' => null,
            'payload' => null,
        ];

        if ($type === 'text') {
            $parsed['body'] = data_get($message, 'text.body');

            return $parsed;
        }

        if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            $parsed['body'] = data_get($message, "{$type}.caption");
            $parsed['media_id'] = data_get($message, "{$type}.id");
            $parsed['media_mime'] = data_get($message, "{$type}.mime_type");
            // A voice note vs an uploaded audio file — Meta flags it on the audio.
            $parsed['is_voice'] = $type === 'audio' && (bool) data_get($message, 'audio.voice', false);
            $parsed['media_filename'] = $type === 'document' ? data_get($message, 'document.filename') : null;

            return $parsed;
        }

        // A shared pin: keep the coordinates and any label/address (item 56).
        if ($type === 'location') {
            $parsed['payload'] = array_filter([
                'latitude' => data_get($message, 'location.latitude'),
                'longitude' => data_get($message, 'location.longitude'),
                'name' => data_get($message, 'location.name'),
                'address' => data_get($message, 'location.address'),
            ], fn ($value) => $value !== null && $value !== '');

            return $parsed;
        }

        // One or more contact cards: keep each name + its phone numbers (item 56).
        if ($type === 'contacts') {
            $cards = [];
            foreach ((array) data_get($message, 'contacts', []) as $card) {
                $phones = [];
                foreach ((array) data_get($card, 'phones', []) as $phone) {
                    $number = data_get($phone, 'phone');
                    if ($number !== null && $number !== '') {
                        $phones[] = array_filter([
                            'phone' => $number,
                            'wa_id' => data_get($phone, 'wa_id'),
                        ], fn ($value) => $value !== null && $value !== '');
                    }
                }
                $cards[] = array_filter([
                    'name' => data_get($card, 'name.formatted_name'),
                    'phones' => $phones,
                ], fn ($value) => $value !== null && $value !== '' && $value !== []);
            }
            $parsed['payload'] = ['contacts' => $cards];

            return $parsed;
        }

        // interactive / button / … — keep the type, best-effort body.
        // Covers template quick-reply buttons and both interactive reply kinds so
        // a tapped "Stop promotions" reaches the keyword check (item 25).
        $parsed['body'] = data_get($message, 'button.text')
            ?? data_get($message, 'interactive.list_reply.title')
            ?? data_get($message, 'interactive.button_reply.title');

        return $parsed;
    }

    /**
     * A short, human list-preview. Falls back to a friendly per-type label so a
     * media / location / contact message reads as more than "[image]".
     *
     * @param  array{type: string, body: ?string, is_voice: bool, media_filename: ?string, payload: ?array<string, mixed>}  $parsed
     */
    private function preview(array $parsed): string
    {
        $body = $parsed['body'];
        if ($body !== null && $body !== '') {
            return mb_substr($body, 0, 200);
        }

        return match ($parsed['type']) {
            'image' => '📷 Photo',
            'video' => '🎥 Video',
            'audio' => $parsed['is_voice'] ? '🎤 Voice message' : '🎵 Audio',
            'document' => '📄 '.($parsed['media_filename'] ?? 'Document'),
            'sticker' => 'Sticker',
            'location' => '📍 '.((string) (data_get($parsed, 'payload.name') ?: data_get($parsed, 'payload.address') ?: 'Location')),
            'contacts' => '👤 '.((string) (data_get($parsed, 'payload.contacts.0.name') ?: 'Contact card')),
            default => '['.$parsed['type'].']',
        };
    }
}
