<?php

namespace Tests\Feature\Shopify;

use App\Models\Shop;
use App\Services\Shopify\CatalogSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $variants  variant nodes
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function node(array $variants, array $overrides = []): array
    {
        return array_merge([
            'id' => 'gid://shopify/Product/111',
            'title' => 'Blue Hoodie',
            'handle' => 'blue-hoodie',
            'status' => 'ACTIVE',
            'productType' => 'Apparel',
            'vendor' => 'Acme',
            'tags' => ['winter', 'sale'],
            'updatedAt' => '2026-09-28T10:00:00Z',
            'featuredImage' => ['url' => 'https://cdn.example/x.jpg'],
            'variants' => ['edges' => array_map(fn ($v) => ['node' => $v], $variants)],
        ], $overrides);
    }

    public function test_it_upserts_a_product_and_its_variants(): void
    {
        $shop = Shop::factory()->create(['currency' => 'PKR']);

        app(CatalogSync::class)->upsertProduct($shop, $this->node([
            ['id' => 'gid://shopify/ProductVariant/201', 'title' => 'M', 'sku' => 'BH-M', 'price' => '2999.00', 'compareAtPrice' => '3499.00', 'inventoryQuantity' => 3, 'inventoryPolicy' => 'DENY', 'position' => 1, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/301']],
            ['id' => 'gid://shopify/ProductVariant/202', 'title' => 'L', 'sku' => 'BH-L', 'price' => '2999.00', 'compareAtPrice' => null, 'inventoryQuantity' => 0, 'inventoryPolicy' => 'DENY', 'position' => 2, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/302']],
        ]));

        $this->assertDatabaseHas('products', [
            'shop_id' => $shop->id, 'product_id' => '111', 'title' => 'Blue Hoodie',
            'status' => 'ACTIVE', 'handle' => 'blue-hoodie', 'image_url' => 'https://cdn.example/x.jpg',
        ]);
        $this->assertSame(['winter', 'sale'], $shop->products()->first()->tags);

        $this->assertDatabaseHas('product_variants', [
            'shop_id' => $shop->id, 'variant_id' => '201', 'sku' => 'BH-M',
            'price_cents' => 299900, 'compare_at_price_cents' => 349900,
            'inventory_quantity' => 3, 'available' => true, 'inventory_item_id' => '301', 'currency' => 'PKR',
        ]);
        // Zero stock with DENY policy is out of stock.
        $this->assertDatabaseHas('product_variants', ['variant_id' => '202', 'inventory_quantity' => 0, 'available' => false]);
    }

    public function test_an_oversellable_zero_stock_variant_is_available(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);

        app(CatalogSync::class)->upsertProduct($shop, $this->node([
            ['id' => 'gid://shopify/ProductVariant/5', 'title' => 'Default', 'price' => '10.00', 'inventoryQuantity' => 0, 'inventoryPolicy' => 'CONTINUE', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/9']],
        ]));

        $this->assertDatabaseHas('product_variants', ['variant_id' => '5', 'inventory_quantity' => 0, 'available' => true, 'price_cents' => 1000]);
    }

    public function test_it_ignores_a_stale_out_of_order_delivery(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);
        $variant = ['id' => 'gid://shopify/ProductVariant/1', 'price' => '5.00', 'inventoryQuantity' => 1, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1']];

        app(CatalogSync::class)->upsertProduct($shop, $this->node([$variant], ['title' => 'Current', 'updatedAt' => '2026-09-28T10:00:00Z']));
        // An older delivery arrives late — must not overwrite.
        app(CatalogSync::class)->upsertProduct($shop, $this->node([$variant], ['title' => 'Older', 'updatedAt' => '2026-09-27T10:00:00Z']));

        $this->assertDatabaseHas('products', ['product_id' => '111', 'title' => 'Current']);
        $this->assertDatabaseMissing('products', ['title' => 'Older']);
    }

    public function test_it_removes_variants_deleted_in_shopify(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);
        $v201 = ['id' => 'gid://shopify/ProductVariant/201', 'price' => '1.00', 'inventoryQuantity' => 1, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/a']];
        $v202 = ['id' => 'gid://shopify/ProductVariant/202', 'price' => '1.00', 'inventoryQuantity' => 1, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/b']];

        app(CatalogSync::class)->upsertProduct($shop, $this->node([$v201, $v202], ['updatedAt' => '2026-09-28T10:00:00Z']));
        // A newer delivery with only one variant — the other was deleted.
        app(CatalogSync::class)->upsertProduct($shop, $this->node([$v201], ['updatedAt' => '2026-09-28T11:00:00Z']));

        $this->assertDatabaseHas('product_variants', ['variant_id' => '201']);
        $this->assertDatabaseMissing('product_variants', ['variant_id' => '202']);
    }
}
