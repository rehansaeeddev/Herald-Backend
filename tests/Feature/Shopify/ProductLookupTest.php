<?php

namespace Tests\Feature\Shopify;

use App\Models\Product;
use App\Models\Shop;
use App\Services\Shopify\ProductLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductLookupTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $variants
     */
    private function seedProduct(Shop $shop, string $title, array $variants, string $status = 'ACTIVE'): Product
    {
        $product = $shop->products()->create([
            'product_id' => (string) fake()->unique()->numberBetween(1, 999999),
            'title' => $title,
            'status' => $status,
        ]);

        foreach ($variants as $i => $variant) {
            $shop->productVariants()->create(array_merge([
                'product_id' => $product->id,
                'variant_id' => (string) fake()->unique()->numberBetween(1000, 9999999),
                'currency' => $shop->currency,
                'position' => $i + 1,
            ], $variant));
        }

        return $product;
    }

    public function test_it_finds_a_product_by_token_and_returns_price_and_stock(): void
    {
        $shop = Shop::factory()->create(['currency' => 'PKR']);
        $this->seedProduct($shop, 'Blue Hoodie', [
            ['title' => 'M', 'price_cents' => 299900, 'inventory_quantity' => 3, 'available' => true],
            ['title' => 'L', 'price_cents' => 299900, 'inventory_quantity' => 0, 'available' => false],
        ]);
        $this->seedProduct($shop, 'Red Cap', [['title' => 'Default', 'price_cents' => 99900, 'inventory_quantity' => 5, 'available' => true]]);

        $results = app(ProductLookup::class)->search($shop, 'do you have the blue hoodie in stock?');

        $this->assertCount(1, $results);
        $this->assertSame('Blue Hoodie', $results[0]['title']);
        $this->assertSame('PKR', $results[0]['currency']);
        $this->assertSame('2999.00', $results[0]['variants'][0]['price']);
        $this->assertTrue($results[0]['variants'][0]['in_stock']);
        $this->assertSame(3, $results[0]['variants'][0]['quantity']);
        $this->assertFalse($results[0]['variants'][1]['in_stock']);
    }

    public function test_it_excludes_draft_products(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);
        $this->seedProduct($shop, 'Secret Hoodie', [['price_cents' => 1000, 'available' => true]], 'DRAFT');

        $this->assertSame([], app(ProductLookup::class)->search($shop, 'hoodie'));
    }

    public function test_a_query_of_only_stopwords_or_short_words_matches_nothing(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);
        $this->seedProduct($shop, 'Blue Hoodie', [['price_cents' => 1000, 'available' => true]]);

        $this->assertSame([], app(ProductLookup::class)->search($shop, 'do you have it in stock?'));
    }

    public function test_it_ranks_the_strongest_title_match_first(): void
    {
        $shop = Shop::factory()->create(['currency' => 'USD']);
        $this->seedProduct($shop, 'Blue Running Shoes', [['price_cents' => 5000, 'available' => true]]);
        $this->seedProduct($shop, 'Blue Hoodie', [['price_cents' => 3000, 'available' => true]]);

        // Both match "blue"; only Blue Hoodie matches both tokens, so it ranks first.
        $results = app(ProductLookup::class)->search($shop, 'blue hoodie');

        $this->assertSame('Blue Hoodie', $results[0]['title']);
    }
}
