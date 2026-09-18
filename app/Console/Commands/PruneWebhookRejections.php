<?php

namespace App\Console\Commands;

use App\Models\WebhookRejection;
use Illuminate\Console\Command;

/**
 * Delete webhook rejection records older than 48h. They only back the dashboard's
 * "events rejected" health signal, which looks at the last 24h, so 48h of history
 * is ample and the table stays small even under a bad-signature flood.
 */
class PruneWebhookRejections extends Command
{
    protected $signature = 'webhooks:prune-rejections {--hours=48}';

    protected $description = 'Delete Shopify webhook rejection records older than N hours (default 48).';

    public function handle(): int
    {
        $hours = (int) $this->option('hours');

        $deleted = WebhookRejection::query()
            ->where('created_at', '<', now()->subHours($hours))
            ->delete();

        $this->info("Pruned {$deleted} webhook rejection(s) older than {$hours}h.");

        return self::SUCCESS;
    }
}
