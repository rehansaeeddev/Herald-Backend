<?php

namespace App\Services\Shopify;

use App\Models\Product;
use App\Models\Shop;
use App\Support\Money;

/**
 * Finds catalog matches for a shopper's message so the AI can quote real price
 * and stock (grounding for item 64). Reads the LOCAL mirror (item 65) — a ~8ms
 * DB query with no Shopify rate limit and always as fresh as the last webhook —
 * instead of hitting the Admin API on every reply.
 *
 * Matching is a simple token search: split the message into meaningful words and
 * find ACTIVE products whose title/vendor/type contains any of them, ranked by
 * how many words hit the title. Good enough to resolve "do you have the blue
 * hoodie?" to the Blue Hoodie without a search engine.
 */
class ProductLookup
{
    /** Common English + Roman-Urdu filler that shouldn't drive a product match. */
    private const STOPWORDS = [
        'the', 'and', 'for', 'you', 'have', 'are', 'this', 'that', 'with', 'your', 'can', 'get',
        'want', 'need', 'much', 'how', 'what', 'does', 'available', 'stock', 'price', 'cost', 'order',
        'please', 'about', 'any', 'some', 'from', 'kya', 'hai', 'hain', 'mera', 'meri', 'mujhe',
        'chahiye', 'kitna', 'kitne', 'kitni', 'aur', 'kesa', 'kaisa', 'wala', 'wali',
    ];

    /**
     * @return list<array{title: string, currency: string, variants: list<array{title: string, price: string, in_stock: bool, quantity: ?int}>}>
     */
    public function search(Shop $shop, string $query): array
    {
        $tokens = $this->tokenize($query);
        if ($tokens === []) {
            return [];
        }

        $max = (int) config('ai.products.max_products', 4);
        $variantsPer = (int) config('ai.products.max_variants', 5);

        $products = $shop->products()
            ->where('status', 'ACTIVE')
            ->where(function ($builder) use ($tokens) {
                foreach ($tokens as $token) {
                    $builder->orWhere('title', 'like', "%{$token}%")
                        ->orWhere('vendor', 'like', "%{$token}%")
                        ->orWhere('product_type', 'like', "%{$token}%");
                }
            })
            ->with('variants')
            ->limit($max * 3) // over-fetch, then rank by title relevance
            ->get()
            ->sortByDesc(fn (Product $product) => $this->score((string) $product->title, $tokens))
            ->take($max)
            ->values();

        return $products->map(fn (Product $product) => [
            'title' => (string) $product->title,
            'currency' => (string) ($product->variants->first()->currency ?? $shop->currency ?? ''),
            'variants' => $product->variants
                ->sortBy('position')
                ->take($variantsPer)
                ->map(fn ($variant) => [
                    'title' => (string) $variant->title,
                    'price' => $this->formatPrice((int) $variant->price_cents, $variant->currency ?? $shop->currency),
                    'in_stock' => (bool) $variant->available,
                    'quantity' => $variant->inventory_quantity,
                ])->values()->all(),
        ])->all();
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($query))) ?: [];

        return collect($words)
            ->filter(fn ($word) => mb_strlen($word) >= 3 && ! in_array($word, self::STOPWORDS, true))
            ->unique()
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $tokens
     */
    private function score(string $title, array $tokens): int
    {
        $lower = mb_strtolower($title);

        return count(array_filter($tokens, fn ($token) => str_contains($lower, $token)));
    }

    private function formatPrice(int $cents, ?string $currency): string
    {
        $decimals = Money::decimals($currency);

        return number_format($cents / (10 ** $decimals), $decimals, '.', '');
    }
}
