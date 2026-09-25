<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Shopify\Exceptions\ShopifyApiException;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Live catalog search for the AI assistant (grounding for price/stock answers).
 * Given a shopper's free-text query it returns a few matching ACTIVE products
 * with per-variant price and exact inventory, so the assistant can answer from
 * real data instead of guessing.
 *
 * Fails soft: any Shopify problem (missing scope, reauth, transient error)
 * returns [] so the caller just omits the product block and the assistant hands
 * off — the price/stock question is never answered from a guess. Results are
 * cached briefly per (shop, query) to bound Shopify API calls under load.
 */
class ProductLookup
{
    public function __construct(private readonly AdminApi $api) {}

    /**
     * @return list<array{title: string, currency: string, variants: list<array{title: string, price: string, in_stock: bool, quantity: ?int}>}>
     */
    public function search(Shop $shop, string $query): array
    {
        // A short query (or none) matches too much to be useful — skip it.
        $query = Str::limit(trim($query), 120, '');
        if (mb_strlen($query) < 2) {
            return [];
        }

        // Only call Shopify for a scope the merchant actually granted — this also
        // lights the feature up exactly when re-consent lands, not before, and
        // avoids a guaranteed 403 for shops still on the old scopes.
        if (! Str::contains((string) $shop->scopes, 'read_products')) {
            return [];
        }

        $max = (int) config('ai.products.max_products', 4);
        $variantsPer = (int) config('ai.products.max_variants', 5);
        $ttl = (int) config('ai.products.cache_ttl', 300);

        $cacheKey = 'ai_products:'.$shop->id.':'.md5(mb_strtolower($query)).":{$max}:{$variantsPer}";

        return Cache::remember($cacheKey, $ttl, function () use ($shop, $query, $max, $variantsPer): array {
            try {
                return $this->fetch($shop, $query, $max, $variantsPer);
            } catch (ShopifyApiException|ShopifyReauthRequired) {
                // No products scope yet, reauth needed, or a transient error →
                // degrade to no catalog context. Log ids-only (never the query).
                Log::info('AI product lookup unavailable.', ['shop_id' => $shop->id]);

                return [];
            }
        });
    }

    /**
     * @return list<array{title: string, currency: string, variants: list<array{title: string, price: string, in_stock: bool, quantity: ?int}>}>
     */
    private function fetch(Shop $shop, string $query, int $max, int $variantsPer): array
    {
        // Escape the user's text for Shopify's search syntax before matching it.
        $term = str_replace(['\\', '"'], ['\\\\', '\\"'], $query);

        $gql = <<<'GQL'
        query ($q: String!, $max: Int!, $variants: Int!) {
          shop { currencyCode }
          products(first: $max, query: $q, sortKey: RELEVANCE) {
            edges { node {
              title
              status
              variants(first: $variants) {
                edges { node { title price inventoryQuantity inventoryPolicy } }
              }
            } }
          }
        }
        GQL;

        $data = $this->api->graphql($shop, $gql, [
            'q' => $term,
            'max' => $max,
            'variants' => $variantsPer,
        ]);

        $currency = (string) data_get($data, 'shop.currencyCode', '');
        $out = [];

        foreach (data_get($data, 'products.edges', []) as $edge) {
            $node = (array) ($edge['node'] ?? []);
            // Never surface draft or archived products to a shopper.
            if ((string) data_get($node, 'status') !== 'ACTIVE') {
                continue;
            }

            $variants = [];
            foreach (data_get($node, 'variants.edges', []) as $variantEdge) {
                $variant = (array) ($variantEdge['node'] ?? []);
                $quantity = data_get($variant, 'inventoryQuantity');
                $quantity = is_numeric($quantity) ? (int) $quantity : null;
                // DENY = stop at zero; CONTINUE = allow overselling (always buyable).
                $policy = (string) data_get($variant, 'inventoryPolicy', '');
                $inStock = ($quantity !== null && $quantity > 0) || $policy === 'CONTINUE';

                $variants[] = [
                    'title' => (string) data_get($variant, 'title', ''),
                    'price' => (string) data_get($variant, 'price', ''),
                    'in_stock' => $inStock,
                    'quantity' => $quantity,
                ];
            }

            $out[] = [
                'title' => (string) data_get($node, 'title', ''),
                'currency' => $currency,
                'variants' => $variants,
            ];
        }

        return $out;
    }
}
