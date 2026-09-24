<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\WhatsApp\MediaProxy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Downloads one inbound message's media from Meta and caches it on our disk, so
 * the file survives past WhatsApp's ~30-day retention (item 53). Dispatched on
 * receipt; retried a few times, then the message is marked "unavailable" so the
 * inbox can say so honestly instead of showing a dead attachment.
 */
class ArchiveWhatsAppMedia implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A handful of attempts; downloads fail mostly on transient network/API blips. */
    public int $tries = 3;

    public function __construct(public readonly int $messageId) {}

    /** Growing gaps between attempts (seconds). */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(MediaProxy $proxy): void
    {
        $message = Message::with('shop.whatsappConnection')->find($this->messageId);

        // Row gone (redacted), not media, or already archived — nothing to do.
        if ($message === null || $message->media_id === null || $message->media_status === 'stored') {
            return;
        }

        $shop = $message->shop;
        $connection = $shop?->whatsappConnection;

        // No live connection to fetch through — retry; the failed() hook marks it
        // unavailable once the attempts run out.
        if ($shop === null || $connection === null || $connection->status !== 'connected') {
            throw new \RuntimeException("Cannot archive media {$message->media_id}: WhatsApp not connected.");
        }

        // Downloads (sha256-verified, size-capped) and caches to the media disk.
        $proxy->cache($shop, $connection, $message->media_id);

        $message->forceFill(['media_status' => 'stored'])->save();
    }

    /** All attempts exhausted — record it so the inbox stops promising the file. */
    public function failed(?Throwable $e): void
    {
        $message = Message::find($this->messageId);
        $message?->forceFill(['media_status' => 'unavailable'])->save();

        Log::warning('Could not archive WhatsApp media; marked unavailable.', [
            'message_id' => $this->messageId,
        ]);
    }
}
