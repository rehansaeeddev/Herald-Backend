<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Models\Order;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class OrderCodConfirmTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function connectShop(Shop $shop, bool $requireOptIn = false): void
    {
        $shop->update(['country_code' => 'PK']);
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'access_token' => 'TOK', 'require_opt_in' => $requireOptIn, 'allow_utility' => true,
        ]);
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'cod_confirm', 'language' => 'en_US',
            'category' => 'utility', 'status' => TemplateStatus::Approved,
        ]);
    }

    private function confirm(int $orderId): TestResponse
    {
        return $this->withToken($this->sessionToken())
            ->postJson("/api/herald/orders/{$orderId}/cod/confirm", ['template' => 'cod_confirm', 'language' => 'en_US']);
    }

    public function test_sends_the_confirmation_and_sets_pending(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop);
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'cod_status' => 'none']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.C']]])]);

        $this->confirm($order->id)
            ->assertCreated()
            ->assertJsonPath('cod_status', 'pending');

        $this->assertSame('pending', $order->fresh()->cod_status);
        $this->assertDatabaseHas('messages', ['shop_id' => $shop->id, 'direction' => 'outbound', 'wa_message_id' => 'wamid.C']);
    }

    public function test_rejects_a_non_cod_order(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop);
        $order = Order::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'is_cod' => false]);

        $this->confirm($order->id)->assertStatus(422)->assertJsonPath('code', 'not_cod');
    }

    public function test_respects_the_consent_gate(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop, requireOptIn: true);
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        $this->confirm($order->id)->assertStatus(403)->assertJsonPath('code', 'not_opted_in');
        Http::assertNothingSent();
    }

    public function test_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersOrder = Order::factory()->cod()->create(['shop_id' => Shop::factory()->create()->id, 'wa_id' => '923001234567']);

        $this->confirm($othersOrder->id)->assertNotFound();
    }
}
