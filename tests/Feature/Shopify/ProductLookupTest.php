<?php

namespace Tests\Feature\Shopify;

use App\Services\Shopify\ProductLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ProductLookupTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        // Cache is process-wide (array driver); isolate each test's lookups.
        Cache::flush();
        Http::preventStrayRequests();
    }

    /** @param array<string,mixed> $data */
    private function fakeGraphql(array $data): void
    {
        Http::fake([$this->graphqlUrl() => Http::response(['data' => $data])]);
    }

    public function test_it_returns_active_products_with_price_and_stock(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_customers,read_orders,read_products,read_inventory']);

        $this->fakeGraphql([
            'shop' => ['currencyCode' => 'PKR'],
            'products' => ['edges' => [
                ['node' => [
                    'title' => 'Blue Hoodie', 'status' => 'ACTIVE',
                    'variants' => ['edges' => [
                        ['node' => ['title' => 'M', 'price' => '2999.00', 'inventoryQuantity' => 3, 'inventoryPolicy' => 'DENY']],
                        ['node' => ['title' => 'L', 'price' => '2999.00', 'inventoryQuantity' => 0, 'inventoryPolicy' => 'DENY']],
                    ]],
                ]],
                // A draft product must never be surfaced to a shopper.
                ['node' => ['title' => 'Secret Draft', 'status' => 'DRAFT', 'variants' => ['edges' => []]]],
            ]],
        ]);

        $products = app(ProductLookup::class)->search($shop, 'blue hoodie');

        $this->assertCount(1, $products);
        $this->assertSame('Blue Hoodie', $products[0]['title']);
        $this->assertSame('PKR', $products[0]['currency']);
        $this->assertTrue($products[0]['variants'][0]['in_stock']);
        $this->assertSame(3, $products[0]['variants'][0]['quantity']);
        $this->assertFalse($products[0]['variants'][1]['in_stock']); // qty 0, DENY
    }

    public function test_an_oversellable_variant_is_in_stock_even_at_zero(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products']);
        $this->fakeGraphql([
            'shop' => ['currencyCode' => 'USD'],
            'products' => ['edges' => [['node' => [
                'title' => 'Preorder Tee', 'status' => 'ACTIVE',
                'variants' => ['edges' => [['node' => ['title' => 'Default Title', 'price' => '19.00', 'inventoryQuantity' => 0, 'inventoryPolicy' => 'CONTINUE']]]],
            ]]]],
        ]);

        $products = app(ProductLookup::class)->search($shop, 'preorder tee');

        // CONTINUE (oversell allowed) overrides the zero quantity.
        $this->assertTrue($products[0]['variants'][0]['in_stock']);
        $this->assertSame(0, $products[0]['variants'][0]['quantity']);
    }

    public function test_it_never_calls_shopify_without_the_products_scope(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_customers,read_orders']);
        Http::fake();

        $this->assertSame([], app(ProductLookup::class)->search($shop, 'blue hoodie'));
        Http::assertNothingSent();
    }

    public function test_it_fails_soft_on_a_shopify_error(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products']);
        Http::fake([$this->graphqlUrl() => Http::response('boom', 500)]);

        $this->assertSame([], app(ProductLookup::class)->search($shop, 'blue hoodie'));
    }

    public function test_a_too_short_query_is_skipped(): void
    {
        $shop = $this->installedShop(['scopes' => 'read_products']);
        Http::fake();

        $this->assertSame([], app(ProductLookup::class)->search($shop, 'a'));
        Http::assertNothingSent();
    }
}
