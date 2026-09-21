<?php

namespace Tests\Feature\Commerce;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET /commerce/checkouts, /commerce/orders — the Carts page read lists. Cursor
 * paginated, shop-scoped, filterable.
 */
class CommerceReadTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function req(string $uri): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson("/api/herald/{$uri}");
    }

    public function test_checkouts_lists_open_by_default_and_is_shop_scoped(): void
    {
        $shop = $this->installedShop();
        $mine = Checkout::factory()->create(['shop_id' => $shop->id, 'status' => 'open']);
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id]); // not open
        Checkout::factory()->create(['shop_id' => Shop::factory()->create()->id, 'status' => 'open']); // other shop

        $this->req('commerce/checkouts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.status', 'open');
    }

    public function test_checkouts_expose_the_resource_shape(): void
    {
        $shop = $this->installedShop();
        Checkout::factory()->create([
            'shop_id' => $shop->id, 'status' => 'open',
            'customer_name' => 'Ayesha', 'wa_id' => '923001234567',
            'line_items' => [['title' => 'Kurta', 'quantity' => 2]],
            'total_cents' => 45000, 'currency' => 'PKR', 'contacted_at' => now(),
        ]);

        $this->req('commerce/checkouts')
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Ayesha')
            ->assertJsonPath('data.0.wa_id', '923001234567')
            ->assertJsonPath('data.0.line_items.0.title', 'Kurta')
            ->assertJsonPath('data.0.line_items.0.quantity', 2)
            ->assertJsonPath('data.0.total_cents', 45000)
            ->assertJsonPath('data.0.currency', 'PKR')
            ->assertJsonPath('data.0.contacted', true)
            // recovered_order_id is dead data — never exposed.
            ->assertJsonMissingPath('data.0.recovered_order_id');
    }

    public function test_checkouts_filter_by_recovered_status(): void
    {
        $shop = $this->installedShop();
        Checkout::factory()->create(['shop_id' => $shop->id, 'status' => 'open']);
        $recovered = Checkout::factory()->recovered()->create(['shop_id' => $shop->id]);

        $this->req('commerce/checkouts?status=recovered')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $recovered->id);
    }

    public function test_checkouts_reject_an_unknown_status(): void
    {
        $this->installedShop();

        $this->req('commerce/checkouts?status=bogus')->assertStatus(422);
    }

    public function test_checkouts_are_cursor_paginated(): void
    {
        $shop = $this->installedShop();
        Checkout::factory()->count(3)->create(['shop_id' => $shop->id, 'status' => 'open']);

        $first = $this->req('commerce/checkouts?per_page=2')->assertOk();
        $first->assertJsonCount(2, 'data');
        $cursor = $first->json('meta.next_cursor');
        $this->assertNotNull($cursor);

        $this->req('commerce/checkouts?per_page=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_orders_list_all_then_filter_to_cod(): void
    {
        $shop = $this->installedShop();
        Order::factory()->create(['shop_id' => $shop->id]); // not COD
        $cod = Order::factory()->cod()->create(['shop_id' => $shop->id]);
        Order::factory()->create(['shop_id' => Shop::factory()->create()->id]); // other shop

        $this->req('commerce/orders')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->req('commerce/orders?cod=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cod->id)
            ->assertJsonPath('data.0.is_cod', true)
            ->assertJsonPath('data.0.cod_status', 'pending');
    }

    public function test_orders_expose_wa_id_for_the_cod_button_gate(): void
    {
        $shop = $this->installedShop();
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => null, 'order_number' => '#1042']);

        $this->req('commerce/orders?cod=1')
            ->assertOk()
            ->assertJsonPath('data.0.order_number', '#1042')
            ->assertJsonPath('data.0.wa_id', null);
    }
}
