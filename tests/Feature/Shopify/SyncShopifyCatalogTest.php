<?php

namespace Tests\Feature\Shopify;

use App\Jobs\SyncShopifyCatalog;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\CatalogSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class SyncShopifyCatalogTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        Http::preventStrayRequests();
    }

    /** @param array<string,mixed> $productsConnection */
    private function page(array $productsConnection): array
    {
        return ['data' => ['products' => $productsConnection]];
    }

    /** One product node with a single variant. */
    private function productNode(string $id): array
    {
        return ['node' => [
            'id' => "gid://shopify/Product/{$id}", 'title' => "Product {$id}", 'status' => 'ACTIVE',
            'tags' => [], 'updatedAt' => '2026-09-28T10:00:00Z',
            'variants' => ['edges' => [['node' => [
                'id' => "gid://shopify/ProductVariant/{$id}00", 'price' => '9.99',
                'inventoryQuantity' => 2, 'inventoryPolicy' => 'DENY',
                'inventoryItem' => ['id' => "gid://shopify/InventoryItem/{$id}99"],
            ]]],
            ]]];
    }

    public function test_it_pages_through_and_mirrors_the_catalog(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_customers,read_orders,read_products,read_inventory', 'currency' => 'USD']);

        Http::fake([$this->graphqlUrl() => Http::sequence()
            ->push($this->page(['pageInfo' => ['hasNextPage' => true, 'endCursor' => 'CUR1'], 'edges' => [$this->productNode('1')]]))
            ->push($this->page(['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [$this->productNode('2')]])),
        ]);

        (new SyncShopifyCatalog($shop->id))->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseHas('products', ['shop_id' => $shop->id, 'product_id' => '1']);
        $this->assertDatabaseHas('products', ['shop_id' => $shop->id, 'product_id' => '2']);
        $this->assertDatabaseHas('product_variants', ['variant_id' => '100', 'price_cents' => 999]);
        $this->assertDatabaseCount('products', 2);
        Http::assertSentCount(2); // two pages
    }

    public function test_it_does_nothing_without_the_products_scope(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_customers,read_orders']);
        Http::fake();

        (new SyncShopifyCatalog($shop->id))->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseCount('products', 0);
        Http::assertNothingSent();
    }

    public function test_reconciliation_mode_filters_by_updated_at(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);

        Http::fake([$this->graphqlUrl() => Http::response($this->page([
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [$this->productNode('7')],
        ]))]);

        (new SyncShopifyCatalog($shop->id, '2026-09-27T00:00:00Z'))->handle(app(AdminApi::class), app(CatalogSync::class));

        // The delta filter is passed to Shopify as a query string.
        Http::assertSent(fn ($request) => str_contains((string) ($request['variables']['query'] ?? ''), "updated_at:>'2026-09-27T00:00:00Z'"));
        $this->assertDatabaseHas('products', ['product_id' => '7']);
    }

    public function test_a_full_sweep_prunes_products_deleted_in_shopify(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);
        // Exists locally, but Shopify no longer returns it → should be pruned.
        $shop->products()->create(['product_id' => '999', 'title' => 'Ghost']);

        Http::fake([$this->graphqlUrl() => Http::response($this->page([
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [$this->productNode('1')],
        ]))]);

        (new SyncShopifyCatalog($shop->id))->handle(app(AdminApi::class), app(CatalogSync::class));

        $this->assertDatabaseHas('products', ['product_id' => '1']);
        $this->assertDatabaseMissing('products', ['product_id' => '999']);
    }

    public function test_a_delta_sweep_never_prunes(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products', 'currency' => 'USD']);
        $shop->products()->create(['product_id' => '999', 'title' => 'Keep']);

        Http::fake([$this->graphqlUrl() => Http::response($this->page([
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [$this->productNode('1')],
        ]))]);

        (new SyncShopifyCatalog($shop->id, '2026-09-27T00:00:00Z'))->handle(app(AdminApi::class), app(CatalogSync::class));

        // A delta pull only saw part of the catalog, so it must not delete anything.
        $this->assertDatabaseHas('products', ['product_id' => '999']);
    }
}
