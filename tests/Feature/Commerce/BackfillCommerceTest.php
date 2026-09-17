<?php

namespace Tests\Feature\Commerce;

use App\Jobs\BackfillCommerce;
use App\Models\Automation;
use App\Models\Shop;
use App\Services\Shopify\AdminApi;
use App\Services\Shopify\CommerceIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class BackfillCommerceTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function orderEdge(string $id, string $gateway = 'Cash on Delivery (COD)'): array
    {
        return ['node' => [
            'id' => "gid://shopify/Order/{$id}",
            'name' => '#'.$id,
            'phone' => null,
            'processedAt' => '2026-09-15T10:00:00Z',
            'updatedAt' => '2026-09-15T10:00:00Z',
            'displayFinancialStatus' => 'PAID',
            'displayFulfillmentStatus' => 'FULFILLED',
            'paymentGatewayNames' => [$gateway],
            'totalPriceSet' => ['shopMoney' => ['amount' => '39.90', 'currencyCode' => 'USD']],
            'customer' => ['id' => 'gid://shopify/Customer/191167', 'firstName' => 'John', 'lastName' => 'Doe', 'phone' => '+923001234567'],
            'shippingAddress' => null,
            'lineItems' => ['edges' => [['node' => ['title' => 'Serum', 'quantity' => 2]]]],
        ]];
    }

    private function checkoutEdge(string $id): array
    {
        return ['node' => [
            'id' => "gid://shopify/AbandonedCheckout/{$id}",
            'createdAt' => '2026-09-14T10:00:00Z',
            'updatedAt' => '2026-09-14T10:00:00Z',
            'completedAt' => null,
            'totalPriceSet' => ['shopMoney' => ['amount' => '25.00', 'currencyCode' => 'USD']],
            'customer' => ['id' => 'gid://shopify/Customer/191167', 'firstName' => 'John', 'lastName' => 'Doe', 'phone' => '+923001234567'],
            'billingAddress' => null,
            'shippingAddress' => null,
            'lineItems' => ['edges' => [['node' => ['title' => 'Tote', 'quantity' => 1]]]],
        ]];
    }

    private function page(string $root, array $edges, bool $hasNext = false, ?string $cursor = null): array
    {
        return ['data' => [$root => [
            'pageInfo' => ['hasNextPage' => $hasNext, 'endCursor' => $cursor],
            'edges' => $edges,
        ]]];
    }

    private function runBackfill(Shop $shop): void
    {
        (new BackfillCommerce($shop->id))->handle(app(AdminApi::class), app(CommerceIngest::class));
    }

    public function test_imports_orders_and_checkouts_mapped(): void
    {
        $shop = $this->installedShop();
        Http::fake([$this->graphqlUrl() => Http::sequence()
            ->push($this->page('orders', [$this->orderEdge('5001')]))
            ->push($this->page('abandonedCheckouts', [$this->checkoutEdge('9001')])),
        ]);

        $this->runBackfill($shop);

        $order = $shop->orders()->sole();
        $this->assertSame('5001', $order->order_id);          // gid stripped
        $this->assertSame(3990, $order->total_cents);         // string → minor units
        $this->assertTrue($order->is_cod);
        $this->assertSame('paid', $order->financial_status);  // lowercased
        $this->assertSame('191167', $order->shopify_customer_id);

        $checkout = $shop->checkouts()->sole();
        $this->assertSame('9001', $checkout->checkout_id);
        $this->assertSame('open', $checkout->status);
        $this->assertSame(2500, $checkout->total_cents);
        $this->assertSame('923001234567', $checkout->wa_id);
    }

    public function test_backfill_never_enqueues_recovery_sends(): void
    {
        $shop = $this->installedShop();
        Automation::factory()->active()->create([
            'shop_id' => $shop->id, 'trigger' => 'cart_abandoned',
            'config' => ['templateName' => 'cart_reminder_1', 'delayMinutes' => 60],
        ]);
        Http::fake([$this->graphqlUrl() => Http::sequence()
            ->push($this->page('orders', []))
            ->push($this->page('abandonedCheckouts', [$this->checkoutEdge('9001')])),
        ]);

        $this->runBackfill($shop);

        $this->assertSame(1, $shop->checkouts()->count());
        $this->assertSame(0, $shop->scheduledSends()->count()); // imported cart queues nothing
    }

    public function test_paginates_within_the_cap(): void
    {
        $shop = $this->installedShop();
        Http::fake([$this->graphqlUrl() => Http::sequence()
            ->push($this->page('orders', [$this->orderEdge('5001')], hasNext: true, cursor: 'CUR'))
            ->push($this->page('orders', [$this->orderEdge('5002')]))
            ->push($this->page('abandonedCheckouts', [])),
        ]);

        $this->runBackfill($shop);

        $this->assertSame(2, $shop->orders()->count());
    }

    public function test_a_graphql_error_is_handled_gracefully(): void
    {
        $shop = $this->installedShop();
        Http::fake([$this->graphqlUrl() => Http::response(['errors' => [['message' => 'ACCESS_DENIED']]])]);

        $this->runBackfill($shop); // must not throw

        $this->assertSame(0, $shop->orders()->count());
        $this->assertSame(0, $shop->checkouts()->count());
    }

    public function test_endpoint_queues_the_job(): void
    {
        Bus::fake();
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/commerce/backfill')
            ->assertStatus(202);

        Bus::assertDispatched(BackfillCommerce::class);
    }

    public function test_command_queues_the_job(): void
    {
        Bus::fake();
        $shop = Shop::factory()->create();

        $this->artisan('herald:backfill-commerce', ['shop' => $shop->id])->assertSuccessful();

        Bus::assertDispatched(BackfillCommerce::class);
    }
}
