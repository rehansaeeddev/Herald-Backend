<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_secret' => 'APP_SECRET', 'whatsapp.verify_token' => 'VERIFY_ME']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSigned(array $payload, ?string $secret = 'APP_SECRET', bool $withSignature = true): TestResponse
    {
        $body = (string) json_encode($payload);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($withSignature) {
            $headers['X-Hub-Signature-256'] = 'sha256='.hash_hmac('sha256', $body, (string) $secret);
        }

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_challenge_succeeds_with_matching_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=VERIFY_ME&hub.challenge=1234567')
            ->assertOk()
            ->assertSee('1234567');
    }

    public function test_challenge_fails_with_wrong_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=WRONG&hub.challenge=1234567')
            ->assertStatus(403);
    }

    public function test_post_rejects_a_bad_signature(): void
    {
        $body = (string) json_encode(['entry' => []]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'X-Hub-Signature-256' => 'sha256=deadbeef', 'Content-Type' => 'application/json',
        ]), $body)->assertStatus(403);
    }

    public function test_post_rejects_a_missing_signature(): void
    {
        $this->postSigned(['entry' => []], withSignature: false)->assertStatus(403);
    }

    public function test_post_fails_closed_when_the_secret_is_absent(): void
    {
        config(['whatsapp.app_secret' => null]);

        // Even a "signed" request is rejected when no secret is configured.
        $this->postSigned(['entry' => []])->assertStatus(403);
    }

    public function test_valid_post_returns_200_and_saves_the_inbound_message(): void
    {
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
        ]);

        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => '923001112233']],
            'messages' => [[
                'from' => '923001112233', 'id' => 'wamid.A', 'timestamp' => (string) now()->timestamp,
                'type' => 'text', 'text' => ['body' => 'Hello'],
            ]],
        ]]]]]];

        $this->postSigned($payload)->assertOk();

        $this->assertDatabaseHas('messages', [
            'shop_id' => $shop->id, 'wa_message_id' => 'wamid.A', 'direction' => 'inbound',
        ]);
    }
}
