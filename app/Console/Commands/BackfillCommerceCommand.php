<?php

namespace App\Console\Commands;

use App\Jobs\BackfillCommerce;
use App\Models\Shop;
use Illuminate\Console\Command;

/**
 * Ops/testing trigger for the one-time carts+orders import (item 28). The
 * embedded app uses POST /api/herald/commerce/backfill; this is the CLI path.
 */
class BackfillCommerceCommand extends Command
{
    protected $signature = 'herald:backfill-commerce {shop : Shop id or myshopify domain}';

    protected $description = 'Import a shop\'s existing carts and orders from Shopify into the local tables.';

    public function handle(): int
    {
        $argument = $this->argument('shop');

        $shop = Shop::query()
            ->where('id', $argument)
            ->orWhere('domain', $argument)
            ->first();

        if ($shop === null) {
            $this->error("Shop \"{$argument}\" not found.");

            return self::FAILURE;
        }

        BackfillCommerce::dispatch($shop->id);
        $this->info("Commerce backfill queued for {$shop->domain}.");

        return self::SUCCESS;
    }
}
