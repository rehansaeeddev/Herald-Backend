<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Services\WhatsApp\MediaStore;
use Illuminate\Console\Command;

/**
 * Delete archived WhatsApp media older than the retention window (item 53) and
 * mark those messages "unavailable", so per-shop storage stays bounded and the
 * inbox stops offering a file we no longer hold. Retention defaults to
 * `whatsapp.media_retention_days`; Meta itself only keeps media ~30 days.
 */
class PruneWhatsAppMedia extends Command
{
    protected $signature = 'whatsapp:prune-media {--days=}';

    protected $description = 'Delete archived WhatsApp media past its retention window and mark those messages unavailable.';

    public function handle(MediaStore $store): int
    {
        $days = (int) ($this->option('days') ?? config('whatsapp.media_retention_days', 90));
        $cutoff = now()->subDays($days);
        $pruned = 0;

        Message::query()
            ->where('media_status', 'stored')
            ->whereNotNull('media_id')
            ->where('sent_at', '<', $cutoff)
            ->chunkById(200, function ($messages) use ($store, &$pruned): void {
                foreach ($messages as $message) {
                    $store->forget($message->shop_id, $message->media_id);
                    $message->forceFill(['media_status' => 'unavailable'])->save();
                    $pruned++;
                }
            });

        $this->info("Pruned {$pruned} archived media file(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
