<?php

namespace App\Console\Commands;

use App\Jobs\SyncShopifyCatalog;
use App\Models\Shop;
use Illuminate\Console\Command;

/**
 * Heals the local product mirror so a dropped webhook never leaves it stale.
 *
 *  - default (delta): queue a pull of every product changed in the last few days
 *    per shop — cheap, catches missed create/update/inventory. Run daily.
 *  - --full: queue a full sweep per shop that also PRUNES products deleted in
 *    Shopify. Heavier; run weekly.
 *
 * Both self-gate inside the job on the read_products scope, so a shop that never
 * granted it is skipped.
 */
class ReconcileCatalog extends Command
{
    protected $signature = 'herald:reconcile-catalog {--full : Full sweep that also prunes products deleted in Shopify}';

    protected $description = 'Reconcile the local product mirror with Shopify (delta by default, --full prunes deletions).';

    public function handle(): int
    {
        $full = (bool) $this->option('full');
        $since = $full
            ? null
            : now()->subDays((int) config('shopify.catalog.reconcile_lookback_days', 2))->toIso8601String();

        $count = 0;
        Shop::query()
            ->whereNotNull('installed_at')
            ->whereNull('uninstalled_at')
            ->where('scopes', 'like', '%read_products%')
            ->chunkById(200, function ($shops) use ($since, &$count): void {
                foreach ($shops as $shop) {
                    SyncShopifyCatalog::dispatch($shop->id, $since);
                    $count++;
                }
            });

        $this->info(($full ? 'Full' : 'Delta')." catalog reconcile queued for {$count} shop(s).");

        return self::SUCCESS;
    }
}
