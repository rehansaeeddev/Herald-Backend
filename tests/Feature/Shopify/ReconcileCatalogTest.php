<?php

namespace Tests\Feature\Shopify;

use App\Jobs\SyncShopifyCatalog;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ReconcileCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_delta_reconcile_queues_only_installed_shops_with_the_scope(): void
    {
        Bus::fake([SyncShopifyCatalog::class]);

        $eligible = Shop::factory()->create(['installed_at' => now(), 'scopes' => 'read_customers,read_orders,read_products']);
        $noScope = Shop::factory()->create(['installed_at' => now(), 'scopes' => 'read_customers,read_orders']);
        $uninstalled = Shop::factory()->create(['installed_at' => now(), 'uninstalled_at' => now(), 'scopes' => 'read_products']);

        $this->artisan('herald:reconcile-catalog')->assertSuccessful();

        Bus::assertDispatched(SyncShopifyCatalog::class, fn ($job) => $job->shopId === $eligible->id && $job->updatedSince !== null);
        Bus::assertNotDispatched(SyncShopifyCatalog::class, fn ($job) => $job->shopId === $noScope->id);
        Bus::assertNotDispatched(SyncShopifyCatalog::class, fn ($job) => $job->shopId === $uninstalled->id);
        Bus::assertDispatchedTimes(SyncShopifyCatalog::class, 1);
    }

    public function test_full_reconcile_dispatches_a_full_sweep(): void
    {
        Bus::fake([SyncShopifyCatalog::class]);
        $shop = Shop::factory()->create(['installed_at' => now(), 'scopes' => 'read_products']);

        $this->artisan('herald:reconcile-catalog --full')->assertSuccessful();

        // A full sweep passes no updatedSince (that's what enables deletion pruning).
        Bus::assertDispatched(SyncShopifyCatalog::class, fn ($job) => $job->shopId === $shop->id && $job->updatedSince === null);
    }
}
