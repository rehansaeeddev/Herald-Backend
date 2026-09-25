<?php

namespace App\Jobs;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\Ai\AutoReplyPolicy;
use App\Services\WhatsApp\CodKeywords;
use App\Services\WhatsApp\ConsentKeywords;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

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

        [$type, $body, $mediaId, $mediaMime] = $this->parseContent($message);

        $stored = $shop->messages()->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $wamid,
            'direction' => 'inbound',
            'type' => $type,
            'body' => $body,
            'media_id' => $mediaId,
            'media_type' => $mediaId !== null ? $type : null,
            'media_mime' => $mediaMime,
            // Media is archived from Meta before it ages out (item 53).
            'media_status' => $mediaId !== null ? 'pending' : null,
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
            'last_message_preview' => $this->preview($type, $body),
            // The 24-hour customer-service window re-opens on each inbound message.
            'window_expires_at' => $sentAt->copy()->addDay(),
        ])->save();

        // Opt-out/opt-in keywords (STOP / UNSUBSCRIBE / START …) — item 25.
        $consentHandled = app(ConsentKeywords::class)->apply($shop, $conversation, $contact, $connection, $body);
        // COD confirmation replies (YES / NO) — item 30.
        $codHandled = app(CodKeywords::class)->apply($shop, $conversation, $contact, $connection, $body);

        // AI auto-reply (item 42 stage 2) — only when a keyword didn't already
        // answer and the cheap eligibility guards pass. The queued job re-checks
        // everything and does the sending; the webhook just decides to enqueue.
        if (! $consentHandled && ! $codHandled
            && app(AutoReplyPolicy::class)->shouldConsider($conversation, $connection, $stored)) {
            AutoReplyToConversation::dispatch($conversation->id, $stored->id);
        }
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
     * @param  array<string, mixed>  $message
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string} [type, body, mediaId, mediaMime]
     */
    private function parseContent(array $message): array
    {
        $type = (string) ($message['type'] ?? 'text');

        if ($type === 'text') {
            return ['text', data_get($message, 'text.body'), null, null];
        }

        if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            return [
                $type,
                data_get($message, "{$type}.caption"),
                data_get($message, "{$type}.id"),
                data_get($message, "{$type}.mime_type"),
            ];
        }

        // interactive / button / location / … — keep the type, best-effort body.
        // Covers template quick-reply buttons and both interactive reply kinds so
        // a tapped "Stop promotions" reaches the keyword check (item 25).
        $body = data_get($message, 'button.text')
            ?? data_get($message, 'interactive.list_reply.title')
            ?? data_get($message, 'interactive.button_reply.title');

        return [$type, $body, null, null];
    }

    private function preview(string $type, ?string $body): string
    {
        return ($body !== null && $body !== '') ? mb_substr($body, 0, 200) : '['.$type.']';
    }
}
