<?php

namespace App\Services\Shopify;

use App\Models\Product;
use App\Models\Shop;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Idempotent upsert of a Shopify product (a GraphQL node) + its variants into the
 * local mirror. Shared by the install backfill, the product webhooks, and the
 * reconciliation sweep, so the mapping lives in exactly one place.
 *
 * An out-of-order delivery is ignored via `shopify_updated_at` (the same
 * stale-guard the commerce ingest uses), so a late webhook can't clobber newer
 * data.
 */
class CatalogSync
{
    /**
     * @param  array<string, mixed>  $node  a Shopify Product GraphQL node
     */
    public function upsertProduct(Shop $shop, array $node, ?string $currency = null): ?Product
    {
        $productId = $this->stripGid((string) data_get($node, 'id'));
        if ($productId === '') {
            return null;
        }

        $currency ??= $shop->currency;

        $product = $shop->products()->firstOrNew(['product_id' => $productId]);

        // Stale guard: never let an older delivery overwrite newer data.
        $incoming = $this->parseTime(data_get($node, 'updatedAt'));
        if ($product->exists && $incoming !== null && $product->shopify_updated_at !== null
            && $incoming->lessThanOrEqualTo($product->shopify_updated_at)) {
            return $product;
        }

        $product->fill([
            'title' => (string) data_get($node, 'title', ''),
            'handle' => data_get($node, 'handle'),
            'status' => data_get($node, 'status'),
            'product_type' => data_get($node, 'productType'),
            'vendor' => data_get($node, 'vendor'),
            'tags' => array_values(array_filter((array) data_get($node, 'tags', []), 'is_string')),
            'image_url' => data_get($node, 'featuredImage.url'),
            'shopify_updated_at' => $incoming,
            'synced_at' => now(),
        ])->save();

        $this->syncVariants($shop, $product, (array) data_get($node, 'variants.edges', []), $currency);

        return $product;
    }

    /**
     * @param  list<array<string, mixed>>  $edges
     */
    private function syncVariants(Shop $shop, Product $product, array $edges, ?string $currency): void
    {
        $seen = [];

        foreach ($edges as $edge) {
            $node = (array) ($edge['node'] ?? []);
            $variantId = $this->stripGid((string) data_get($node, 'id'));
            if ($variantId === '') {
                continue;
            }
            $seen[] = $variantId;

            $quantity = data_get($node, 'inventoryQuantity');
            $quantity = is_numeric($quantity) ? (int) $quantity : null;
            $policy = strtoupper((string) data_get($node, 'inventoryPolicy', ''));
            // In stock if there's quantity, or the store allows overselling.
            $available = ($quantity !== null && $quantity > 0) || $policy === 'CONTINUE';

            $compareAt = data_get($node, 'compareAtPrice');
            $inventoryItemId = $this->stripGid((string) data_get($node, 'inventoryItem.id'));

            // Unique key is (shop_id, variant_id); look up shop-wide so a variant
            // that moved products is reassigned rather than duplicated.
            $variant = $shop->productVariants()->firstOrNew(['variant_id' => $variantId]);
            $variant->product_id = $product->id;
            $variant->fill([
                'inventory_item_id' => $inventoryItemId !== '' ? $inventoryItemId : null,
                'title' => data_get($node, 'title'),
                'sku' => data_get($node, 'sku'),
                'price_cents' => Money::toMinorUnits((string) data_get($node, 'price'), $currency),
                'compare_at_price_cents' => $compareAt !== null ? Money::toMinorUnits((string) $compareAt, $currency) : null,
                'currency' => $currency,
                'inventory_quantity' => $quantity,
                'inventory_policy' => $policy !== '' ? $policy : null,
                'available' => $available,
                'position' => is_numeric(data_get($node, 'position')) ? (int) data_get($node, 'position') : null,
            ])->save();
        }

        // Drop variants that no longer exist on the product (deleted in Shopify).
        if ($seen !== []) {
            $product->variants()->whereNotIn('variant_id', $seen)->delete();
        }
    }

    /** `gid://shopify/Product/123` → `"123"`; a bare id passes through unchanged. */
    public function stripGid(string $gid): string
    {
        return Str::afterLast($gid, '/');
    }

    private function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
