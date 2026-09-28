<?php

namespace Tests\Feature\Shopify;

use App\Jobs\HandleCatalogWebhook;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\CatalogSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class HandleCatalogWebhookTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        Http::preventStrayRequests();
    }

    // --- routes dispatch the right kind -------------------------------------

    public function test_products_webhook_dispatches_an_upsert(): void
    {
        $this->installedShop();
        Bus::fake([HandleCatalogWebhook::class]);

        $this->postWebhook('/webhooks/products', ['id' => 111])->assertOk();

        Bus::assertDispatched(HandleCatalogWebhook::class, fn ($job) => $job->kind === 'upsert' && (string) $job->payload['id'] === '111');
    }

    public function test_products_delete_topic_dispatches_a_delete(): void
    {
        $this->installedShop();
        Bus::fake([HandleCatalogWebhook::class]);

        $this->postWebhook('/webhooks/products', ['id' => 111], ['X-Shopify-Topic' => 'products/delete'])->assertOk();

        Bus::assertDispatched(HandleCatalogWebhook::class, fn ($job) => $job->kind === 'delete');
    }

    public function test_inventory_webhook_dispatches_inventory(): void
    {
        $this->installedShop();
        Bus::fake([HandleCatalogWebhook::class]);

        $this->postWebhook('/webhooks/inventory', ['inventory_item_id' => 301])->assertOk();

        Bus::assertDispatched(HandleCatalogWebhook::class, fn ($job) => $job->kind === 'inventory');
    }

    // --- job logic ----------------------------------------------------------

    private function productResponse(string $id, int $qty): array
    {
        return ['data' => ['product' => [
            'id' => "gid://shopify/Product/{$id}", 'title' => "Product {$id}", 'status' => 'ACTIVE',
            'tags' => [], 'updatedAt' => '2026-09-28T12:00:00Z',
            'variants' => ['edges' => [['node' => [
                'id' => "gid://shopify/ProductVariant/{$id}00", 'price' => '5.00',
                'inventoryQuantity' => $qty, 'inventoryPolicy' => 'DENY',
                'inventoryItem' => ['id' => "gid://shopify/InventoryItem/{$id}99"],
            ]]]],
        ]]];
    }

    public function test_job_upserts_by_refetching_the_product(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);
        Http::fake([$this->graphqlUrl() => Http::response($this->productResponse('55', 4))]);

        (new HandleCatalogWebhook('upsert', $shop->domain, ['id' => 55]))
            ->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseHas('products', ['shop_id' => $shop->id, 'product_id' => '55']);
        $this->assertDatabaseHas('product_variants', ['variant_id' => '5500', 'inventory_quantity' => 4]);
    }

    public function test_job_deletes_a_product(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);
        $product = $shop->products()->create(['product_id' => '77', 'title' => 'Gone']);
        $shop->productVariants()->create(['product_id' => $product->id, 'variant_id' => '7700', 'price_cents' => 100]);
        Http::fake(); // delete needs no API call

        (new HandleCatalogWebhook('delete', $shop->domain, ['id' => 77]))
            ->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseMissing('products', ['product_id' => '77']);
        $this->assertDatabaseMissing('product_variants', ['variant_id' => '7700']); // cascaded
        Http::assertNothingSent();
    }

    public function test_job_inventory_refetches_via_the_variant(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);
        $product = $shop->products()->create(['product_id' => '88', 'title' => 'Tee']);
        $shop->productVariants()->create([
            'product_id' => $product->id, 'variant_id' => '8800', 'inventory_item_id' => '8899',
            'price_cents' => 500, 'inventory_quantity' => 10, 'available' => true,
        ]);
        // The refetch returns the fresh (lower) quantity.
        Http::fake([$this->graphqlUrl() => Http::response($this->productResponse('88', 2))]);

        (new HandleCatalogWebhook('inventory', $shop->domain, ['inventory_item_id' => '8899']))
            ->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseHas('product_variants', ['variant_id' => '8800', 'inventory_quantity' => 2]);
    }

    public function test_job_inventory_ignores_an_unknown_item(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products']);
        Http::fake();

        (new HandleCatalogWebhook('inventory', $shop->domain, ['inventory_item_id' => 'nope']))
            ->handle(app(AdminApi::class), app(CatalogSync::class));

        Http::assertNothingSent(); // no local variant → nothing to refetch
    }
}
