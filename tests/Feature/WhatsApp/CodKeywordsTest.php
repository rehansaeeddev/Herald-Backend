<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Order;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\CodKeywords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CodKeywordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_detects_confirm_and_decline_keywords(): void
    {
        $keywords = app(CodKeywords::class);

        foreach (['YES', 'confirm', 'ok', 'Haan'] as $word) {
            $this->assertSame('confirm', $keywords->intent($word));
        }
        foreach (['NO', 'cancel', 'decline', 'Nahi'] as $word) {
            $this->assertSame('decline', $keywords->intent($word));
        }
        $this->assertNull($keywords->intent('maybe later'));
    }

    private function connectedShop(): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOK',
        ]);

        return $shop;
    }

    private function inbound(string $body): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => '923001234567']],
            'messages' => [[
                'from' => '923001234567', 'id' => 'wamid.'.uniqid(), 'timestamp' => (string) now()->timestamp,
                'type' => 'text', 'text' => ['body' => $body],
            ]],
        ]]]]]];
    }

    public function test_yes_confirms_the_pending_cod_order(): void
    {
        $shop = $this->connectedShop();
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.ACK']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('YES')))->handle();

        $this->assertSame('confirmed', $order->fresh()->cod_status);
        $this->assertDatabaseHas('activity_events', ['shop_id' => $shop->id]);
        $this->assertDatabaseHas('messages', ['shop_id' => $shop->id, 'direction' => 'outbound', 'wa_message_id' => 'wamid.ACK']);
    }

    public function test_no_declines_the_pending_cod_order(): void
    {
        $shop = $this->connectedShop();
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.ACK']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('NO')))->handle();

        $this->assertSame('declined', $order->fresh()->cod_status);
    }

    public function test_only_the_newest_pending_order_flips(): void
    {
        $shop = $this->connectedShop();
        $old = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        $new = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.ACK']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('YES')))->handle();

        $this->assertSame('confirmed', $new->fresh()->cod_status);
        $this->assertSame('pending', $old->fresh()->cod_status);
    }

    public function test_a_reply_with_no_pending_order_is_ignored(): void
    {
        $shop = $this->connectedShop();
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'cod_status' => 'confirmed']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('YES')))->handle();

        $this->assertSame('confirmed', $order->fresh()->cod_status); // unchanged
        Http::assertNothingSent();
    }

    public function test_autoreply_can_be_disabled(): void
    {
        config(['whatsapp.cod_autoreply' => false]);
        $shop = $this->connectedShop();
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('YES')))->handle();

        $this->assertSame('confirmed', $order->fresh()->cod_status); // still flips
        Http::assertNothingSent();                                   // but no ack
    }

    public function test_a_normal_message_does_not_touch_cod(): void
    {
        $shop = $this->connectedShop();
        $order = Order::factory()->cod()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('when will it arrive?')))->handle();

        $this->assertSame('pending', $order->fresh()->cod_status);
    }
}
