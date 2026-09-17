<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\CommerceIngest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One-time import of a shop's recent orders and abandoned checkouts from the
 * Shopify Admin API into our tables (item 28). Reuses CommerceIngest's upserts,
 * so it's idempotent (upsert by Shopify id) and stale-safe (never clobbers newer
 * webhook data). Importing carts deliberately does NOT enqueue recovery sends.
 */
class BackfillCommerce implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const PAGE_SIZE = 100;

    /** Cap the pull so a large store's history can't run away. */
    private const MAX_PAGES = 5;

    public function __construct(public readonly int $shopId) {}

    public function handle(AdminApi $api, CommerceIngest $ingest): void
    {
        $shop = Shop::find($this->shopId);
        if ($shop === null) {
            return;
        }

        $orders = $this->paginate($shop, $api, self::ORDERS_QUERY, 'orders',
            fn (array $node) => $ingest->upsertOrder($shop, $this->mapOrder($node), fireAutomations: false));

        $checkouts = $this->paginate($shop, $api, self::ABANDONED_QUERY, 'abandonedCheckouts',
            fn (array $node) => $ingest->upsertCheckout($shop, $this->mapCheckout($node), enqueueRecovery: false));

        Log::info('Commerce backfill finished.', ['shop_id' => $shop->id, 'orders' => $orders, 'checkouts' => $checkouts]);
    }

    /**
     * Run one paginated query, applying $handle to each node. Returns how many
     * nodes were processed. Errors are logged and end that resource, not the job.
     *
     * @param  callable(array<string, mixed>): void  $handle
     */
    private function paginate(Shop $shop, AdminApi $api, string $query, string $root, callable $handle): int
    {
        $cursor = null;
        $count = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            try {
                $data = $api->graphql($shop, $query, ['cursor' => $cursor]);
            } catch (Throwable $e) {
                Log::warning("Commerce backfill: {$root} query failed.", [
                    'shop_id' => $shop->id,
                    'needs_pcd' => (bool) preg_match('/Customer object|protected|not approved|ACCESS_DENIED/i', $e->getMessage()),
                ]);

                return $count;
            }

            foreach (data_get($data, "{$root}.edges", []) as $edge) {
                $handle((array) ($edge['node'] ?? []));
                $count++;
            }

            if (! data_get($data, "{$root}.pageInfo.hasNextPage")) {
                break;
            }
            $cursor = data_get($data, "{$root}.pageInfo.endCursor");
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed> webhook/REST-shaped, for CommerceIngest::upsertOrder
     */
    private function mapOrder(array $node): array
    {
        return [
            'id' => $this->stripGid(data_get($node, 'id')),
            'name' => data_get($node, 'name'),
            'phone' => data_get($node, 'phone'),
            'customer' => $this->mapCustomer($node),
            'shipping_address' => $this->mapAddress($node, 'shippingAddress'),
            'line_items' => $this->mapLineItems($node),
            'total_price' => data_get($node, 'totalPriceSet.shopMoney.amount'),
            'currency' => data_get($node, 'totalPriceSet.shopMoney.currencyCode'),
            'financial_status' => $this->lower(data_get($node, 'displayFinancialStatus')),
            'fulfillment_status' => $this->lower(data_get($node, 'displayFulfillmentStatus')),
            'payment_gateway_names' => data_get($node, 'paymentGatewayNames', []),
            'processed_at' => data_get($node, 'processedAt'),
            'updated_at' => data_get($node, 'updatedAt'),
            // checkout_id isn't exposed on the GraphQL order node — leave unlinked.
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed> for CommerceIngest::upsertCheckout
     */
    private function mapCheckout(array $node): array
    {
        return [
            'id' => $this->stripGid(data_get($node, 'id')),
            'customer' => $this->mapCustomer($node),
            'shipping_address' => $this->mapAddress($node, 'shippingAddress'),
            'billing_address' => $this->mapAddress($node, 'billingAddress'),
            'line_items' => $this->mapLineItems($node),
            'total_price' => data_get($node, 'totalPriceSet.shopMoney.amount'),
            'currency' => data_get($node, 'totalPriceSet.shopMoney.currencyCode'),
            'created_at' => data_get($node, 'createdAt'),
            'updated_at' => data_get($node, 'updatedAt'),
            'completed_at' => data_get($node, 'completedAt'),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function mapCustomer(array $node): array
    {
        return [
            'id' => $this->stripGid(data_get($node, 'customer.id')),
            'first_name' => data_get($node, 'customer.firstName'),
            'last_name' => data_get($node, 'customer.lastName'),
            'phone' => data_get($node, 'customer.phone'),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function mapAddress(array $node, string $key): array
    {
        return [
            'phone' => data_get($node, "{$key}.phone"),
            'first_name' => data_get($node, "{$key}.firstName"),
            'last_name' => data_get($node, "{$key}.lastName"),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<int, array{title: mixed, quantity: mixed}>
     */
    private function mapLineItems(array $node): array
    {
        return array_map(fn ($edge) => [
            'title' => data_get($edge, 'node.title'),
            'quantity' => data_get($edge, 'node.quantity'),
        ], data_get($node, 'lineItems.edges', []));
    }

    /** "gid://shopify/Order/5001" → "5001"; null/empty → null. */
    private function stripGid(mixed $gid): ?string
    {
        $gid = (string) $gid;

        return $gid === '' ? null : Str::afterLast($gid, '/');
    }

    private function lower(mixed $value): ?string
    {
        return filled($value) ? strtolower((string) $value) : null;
    }

    private const ORDERS_QUERY = <<<'GQL'
    query HeraldBackfillOrders($cursor: String) {
      orders(first: 100, after: $cursor, sortKey: PROCESSED_AT, reverse: true) {
        pageInfo { hasNextPage endCursor }
        edges { node {
          id
          name
          phone
          processedAt
          updatedAt
          displayFinancialStatus
          displayFulfillmentStatus
          paymentGatewayNames
          totalPriceSet { shopMoney { amount currencyCode } }
          customer { id firstName lastName phone }
          shippingAddress { phone firstName lastName }
          lineItems(first: 20) { edges { node { title quantity } } }
        } }
      }
    }
    GQL;

    private const ABANDONED_QUERY = <<<'GQL'
    query HeraldBackfillAbandoned($cursor: String) {
      abandonedCheckouts(first: 100, after: $cursor, sortKey: CREATED_AT, reverse: true) {
        pageInfo { hasNextPage endCursor }
        edges { node {
          id
          createdAt
          updatedAt
          completedAt
          totalPriceSet { shopMoney { amount currencyCode } }
          customer { id firstName lastName phone }
          billingAddress { phone firstName lastName }
          shippingAddress { phone firstName lastName }
          lineItems(first: 20) { edges { node { title quantity } } }
        } }
      }
    }
    GQL;
}
