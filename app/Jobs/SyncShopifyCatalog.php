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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Mirrors a shop's Shopify catalog into the local products/variants tables by
 * paging the Admin GraphQL API and upserting each product via CatalogSync.
 *
 * Used two ways:
 *  - install backfill (no filter) — pull the whole catalog once;
 *  - reconciliation (updatedSince set) — pull only what changed since the last
 *    sweep, healing anything a webhook dropped.
 *
 * Idempotent (upserts by Shopify id), so a retry re-running from the first page
 * is safe. Self-gates on the read_products scope, like ProductLookup.
 */
class SyncShopifyCatalog implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    private const PAGE_SIZE = 100;

    /** Safety valve against an unbounded loop; 500 × 100 = 50k products. */
    private const MAX_PAGES = 500;

    private const QUERY = <<<'GQL'
    query ($cursor: String, $query: String) {
      products(first: 100, after: $cursor, query: $query, sortKey: UPDATED_AT) {
        pageInfo { hasNextPage endCursor }
        edges { node {
          id title handle status productType vendor tags updatedAt
          featuredImage { url }
          variants(first: 100) { edges { node {
            id title sku price compareAtPrice inventoryQuantity inventoryPolicy position
            inventoryItem { id }
          } } }
        } }
      }
    }
    GQL;

    public function __construct(
        public readonly int $shopId,
        /** RFC3339/ISO time; when set, only products updated after it are pulled. */
        public readonly ?string $updatedSince = null,
    ) {}

    /** @return array{60: int, 300: int, 900: int} */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(AdminApi $api, CatalogSync $sync): void
    {
        $shop = Shop::find($this->shopId);
        if ($shop === null || ! $shop->hasUsableToken()) {
            return;
        }

        // Only call Shopify for a scope the merchant granted (self-gates).
        if (! Str::contains((string) $shop->scopes, 'read_products')) {
            return;
        }

        $currency = $shop->currency;
        $isFull = $this->updatedSince === null;
        $search = $isFull ? null : "updated_at:>'{$this->updatedSince}'";
        $cursor = null;
        $synced = 0;
        $seen = [];
        $complete = false;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            try {
                $data = $api->graphql($shop, self::QUERY, ['cursor' => $cursor, 'query' => $search]);
            } catch (ShopifyReauthRequired) {
                return; // token gone — a reinstall re-triggers the backfill
            }

            foreach (data_get($data, 'products.edges', []) as $edge) {
                $product = $sync->upsertProduct($shop, (array) ($edge['node'] ?? []), $currency);
                if ($isFull && $product !== null) {
                    $seen[] = $product->product_id;
                }
                $synced++;
            }

            if (! data_get($data, 'products.pageInfo.hasNextPage')) {
                $complete = true;
                break;
            }
            $cursor = data_get($data, 'products.pageInfo.endCursor');

            if ($page === self::MAX_PAGES - 1) {
                Log::warning('Catalog sync hit the page cap; reconciliation will catch the rest.', ['shop_id' => $shop->id]);
            }
        }

        // On a COMPLETE full sweep, prune products deleted in Shopify (heals a
        // dropped products/delete webhook). Guarded on a non-empty result so a
        // transient empty response can never wipe the mirror.
        if ($isFull && $complete && $seen !== []) {
            $shop->products()->whereNotIn('product_id', $seen)->delete(); // variants cascade
        }

        Log::info('Catalog sync complete.', ['shop_id' => $shop->id, 'products' => $synced, 'delta' => ! $isFull]);
    }
}
