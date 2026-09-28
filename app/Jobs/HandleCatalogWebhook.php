<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\CatalogSync;
use App\Services\Shopify\Exceptions\ShopifyReauthRequired;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Keeps the local catalog mirror fresh from Shopify product/inventory webhooks.
 *
 * On a product create/update, or an inventory change, we RE-FETCH that one
 * product from the Admin GraphQL API and upsert it via CatalogSync — rather than
 * mapping the (differently shaped, snake_case) webhook body. That keeps a single
 * mapping path and, crucially, gives the accurate multi-location inventory total,
 * which the raw inventory_levels/update payload (one location's `available`)
 * cannot. A delete removes the product locally (variants cascade).
 */
class HandleCatalogWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    private const PRODUCT_QUERY = <<<'GQL'
    query ($id: ID!) {
      product(id: $id) {
        id title handle status productType vendor tags updatedAt
        featuredImage { url }
        variants(first: 100) { edges { node {
          id title sku price compareAtPrice inventoryQuantity inventoryPolicy position
          inventoryItem { id }
        } } }
      }
    }
    GQL;

    /**
     * @param  'upsert'|'delete'|'inventory'  $kind
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $shopDomain,
        public readonly array $payload,
    ) {}

    /** @return array{30: int, 120: int, 300: int} */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(AdminApi $api, CatalogSync $sync): void
    {
        $shop = Shop::query()->where('domain', $this->shopDomain)->first();
        if ($shop === null) {
            return;
        }

        match ($this->kind) {
            'delete' => $this->deleteProduct($shop, (string) data_get($this->payload, 'id')),
            'upsert' => $this->refetch($shop, $api, $sync, (string) data_get($this->payload, 'id')),
            'inventory' => $this->inventory($shop, $api, $sync),
            default => null,
        };
    }

    private function inventory(Shop $shop, AdminApi $api, CatalogSync $sync): void
    {
        $itemId = (string) data_get($this->payload, 'inventory_item_id');
        if ($itemId === '') {
            return;
        }

        // Map the inventory item back to its variant → product, then re-fetch.
        $variant = $shop->productVariants()->with('product')->where('inventory_item_id', $itemId)->first();
        if ($variant?->product === null) {
            return; // not mirrored yet — backfill/reconciliation will catch it
        }

        $this->refetch($shop, $api, $sync, (string) $variant->product->product_id);
    }

    private function refetch(Shop $shop, AdminApi $api, CatalogSync $sync, string $productId): void
    {
        if ($productId === '' || ! $shop->hasUsableToken()) {
            return;
        }
        if (! Str::contains((string) $shop->scopes, 'read_products')) {
            return;
        }

        try {
            $data = $api->graphql($shop, self::PRODUCT_QUERY, ['id' => "gid://shopify/Product/{$productId}"]);
        } catch (ShopifyReauthRequired) {
            return;
        }

        $node = data_get($data, 'product');
        if ($node === null) {
            // Vanished between the webhook and our fetch — treat it as a delete.
            $this->deleteProduct($shop, $productId);

            return;
        }

        $sync->upsertProduct($shop, (array) $node);
    }

    private function deleteProduct(Shop $shop, string $productId): void
    {
        if ($productId === '') {
            return;
        }
        $shop->products()->where('product_id', $productId)->delete(); // variants cascade
    }
}
