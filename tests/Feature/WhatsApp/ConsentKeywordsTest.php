<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\ConsentKeywords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsentKeywordsTest extends TestCase
{
    use RefreshDatabase;

    private function keywords(): ConsentKeywords
    {
        return app(ConsentKeywords::class);
    }

    // ---- intent() detection -------------------------------------------------

    public function test_detects_opt_out_keywords(): void
    {
        foreach (['STOP', 'stop', 'Unsubscribe', 'unsub', 'QUIT', 'Stop promotions', 'opt out', 'optout'] as $word) {
            $this->assertSame('opt_out', $this->keywords()->intent($word), "“{$word}” should opt out");
        }
    }

    public function test_detects_opt_in_keywords(): void
    {
        foreach (['START', 'start', 'Subscribe', 'resume', 'unstop'] as $word) {
            $this->assertSame('opt_in', $this->keywords()->intent($word), "“{$word}” should opt in");
        }
    }

    public function test_ignores_cancel_and_end_which_clash_with_orders(): void
    {
        $this->assertNull($this->keywords()->intent('cancel'));
        $this->assertNull($this->keywords()->intent('end'));
    }

    public function test_matches_exactly_not_as_a_substring(): void
    {
        $this->assertNull($this->keywords()->intent('can you stop my order?'));
        $this->assertNull($this->keywords()->intent('please start my subscription tomorrow'));
    }

    public function test_normalizes_surrounding_punctuation_and_emoji(): void
    {
        $this->assertSame('opt_out', $this->keywords()->intent('STOP.'));
        $this->assertSame('opt_out', $this->keywords()->intent('🛑 stop'));
        $this->assertSame('opt_out', $this->keywords()->intent('  Stop!  '));
    }

    // ---- webhook integration ------------------------------------------------

    private function connectedShop(): Shop
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN', 'access_token' => 'TOK',
        ]);

        return $shop;
    }

    private function inbound(string $body, array $messageOverrides = []): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => '923001234567']],
            'messages' => [array_merge([
                'from' => '923001234567', 'id' => 'wamid.'.uniqid(), 'timestamp' => (string) now()->timestamp,
                'type' => 'text', 'text' => ['body' => $body],
            ], $messageOverrides)],
        ]]]]]];
    }

    public function test_inbound_stop_unsubscribes_and_sends_a_confirmation(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.CONFIRM']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('STOP')))->handle();

        $this->assertSame('unsubscribed', $shop->contacts()->first()->consent_status);
        $this->assertDatabaseHas('activity_events', ['shop_id' => $shop->id]);
        // Confirmation stored as an outbound message.
        $this->assertDatabaseHas('messages', ['shop_id' => $shop->id, 'direction' => 'outbound', 'wa_message_id' => 'wamid.CONFIRM']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/messages'));
    }

    public function test_inbound_start_resubscribes_with_keyword_source(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.C']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('START')))->handle();

        $contact = $shop->contacts()->first();
        $this->assertSame('subscribed', $contact->consent_status);
        $this->assertSame('keyword', $contact->opt_in_source);
        $this->assertNotNull($contact->opt_in_at);
    }

    public function test_a_tapped_stop_promotions_button_opts_out(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.C']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('', [
            'type' => 'button', 'button' => ['text' => 'Stop promotions'],
        ])))->handle();

        $this->assertSame('unsubscribed', $shop->contacts()->first()->consent_status);
    }

    public function test_an_interactive_button_reply_opts_out(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.C']]])]);

        (new ProcessWhatsAppWebhook($this->inbound('', [
            'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'stop', 'title' => 'STOP']],
        ])))->handle();

        $this->assertSame('unsubscribed', $shop->contacts()->first()->consent_status);
    }

    public function test_repeated_stop_makes_no_change_and_sends_nothing(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('STOP')))->handle();

        $this->assertSame('unsubscribed', $shop->contacts()->first()->consent_status);
        // No consent change → no confirmation send.
        Http::assertNothingSent();
        $this->assertDatabaseMissing('messages', ['shop_id' => $shop->id, 'direction' => 'outbound']);
    }

    public function test_autoreply_can_be_disabled(): void
    {
        config(['whatsapp.consent_autoreply' => false]);
        $shop = $this->connectedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('STOP')))->handle();

        $this->assertSame('unsubscribed', $shop->contacts()->first()->consent_status);   // still changes
        Http::assertNothingSent();                                                        // but no reply
    }

    public function test_a_normal_message_does_not_change_consent(): void
    {
        $shop = $this->connectedShop();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        Http::fake();

        (new ProcessWhatsAppWebhook($this->inbound('hi there')))->handle();

        $this->assertSame('subscribed', $shop->contacts()->first()->consent_status);
        Http::assertNothingSent();
    }
}
