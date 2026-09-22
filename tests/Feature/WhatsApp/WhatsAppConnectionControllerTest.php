<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class WhatsAppConnectionControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    private const DEBUG = 'https://graph.facebook.com/v26.0/debug_token*';

    private const SUBSCRIBE = 'https://graph.facebook.com/v26.0/*/subscribed_apps';

    private const PHONE_STATUS = 'https://graph.facebook.com/v26.0/12345?*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        config([
            'whatsapp.app_id' => 'APP_ID',
            'whatsapp.app_secret' => 'APP_SECRET',
            'whatsapp.manual_connect_enabled' => true,
        ]);
    }

    private function okDebug()
    {
        return Http::response(['data' => ['is_valid' => true, 'app_id' => 'APP_ID', 'expires_at' => 0]]);
    }

    public function test_manual_connect_returns_connection_without_the_token(): void
    {
        $this->installedShop();
        Http::fake([
            self::DEBUG => $this->okDebug(),
            self::PHONE_STATUS => Http::response(['platform_type' => 'CLOUD_API']),
            self::SUBSCRIBE => Http::response(['success' => true]),
        ]);

        $response = $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/manual', [
                'phone_number_id' => '12345', 'waba_id' => '67890', 'access_token' => 'SECRET_TOKEN',
            ]);

        $response->assertOk()
            ->assertJsonPath('connection.status', 'connected')
            ->assertJsonPath('connection.has_token', true);
        $this->assertStringNotContainsString('SECRET_TOKEN', $response->getContent());
    }

    public function test_manual_connect_is_403_when_disabled(): void
    {
        config(['whatsapp.manual_connect_enabled' => false]);
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/manual', [
                'phone_number_id' => '12345', 'waba_id' => '67890', 'access_token' => 'T',
            ])
            ->assertStatus(403);
    }

    public function test_manual_connect_rejects_non_numeric_ids(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/manual', [
                'phone_number_id' => '123/../456', 'waba_id' => '67890', 'access_token' => 'T',
            ])
            ->assertStatus(422);
    }

    public function test_connecting_a_taken_number_returns_409(): void
    {
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $other->id, 'status' => 'connected', 'phone_number_id' => '12345',
        ]);
        $this->installedShop();
        Http::fake([self::DEBUG => $this->okDebug()]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/manual', [
                'phone_number_id' => '12345', 'waba_id' => '67890', 'access_token' => 'T',
            ])
            ->assertStatus(409);
    }

    public function test_manual_connect_validates_input(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/manual', [])
            ->assertStatus(422);
    }

    public function test_pin_retry_connects_with_the_correct_pin_and_never_echoes_it(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'pin_incorrect',
            'status_reason' => 'connection.pin_incorrect',
            'connected_via' => 'embedded_signup',
            'phone_number_id' => '12345',
            'waba_id' => '67890',
            'access_token' => 'T',
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*/register' => Http::response(['success' => true])]);

        $response = $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/connect/pin', ['pin' => '135790'])
            ->assertOk()
            ->assertJsonPath('connection.status', 'connected');

        // The PIN must never be returned to the client.
        $this->assertStringNotContainsString('135790', $response->getContent());
    }

    public function test_pin_retry_rejects_a_non_six_digit_pin(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'pin_incorrect',
            'phone_number_id' => '12345', 'access_token' => 'T',
        ]);

        foreach (['123', '1234567', '12ab56', ''] as $bad) {
            $this->withToken($this->sessionToken())
                ->postJson('/api/herald/whatsapp/connect/pin', ['pin' => $bad])
                ->assertStatus(422);
        }
    }

    public function test_disconnect_releases_the_number(): void
    {
        $shop = $this->installedShop();
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected',
            'phone_number_id' => '12345', 'waba_id' => '67890', 'access_token' => 'T',
            'token_expires_at' => now()->addDays(30),
        ]);
        Http::fake([self::SUBSCRIBE => Http::response(['success' => true])]);

        $this->withToken($this->sessionToken())
            ->deleteJson('/api/herald/whatsapp/connection')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $connection->refresh();
        $this->assertSame('disconnected', $connection->status);
        $this->assertNull($connection->phone_number_id);
    }

    public function test_show_returns_null_when_not_connected(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/whatsapp/connection')
            ->assertOk()
            ->assertJsonPath('connection', null);
    }

    public function test_show_returns_null_signup_when_meta_config_is_unset(): void
    {
        config(['whatsapp.app_id' => null, 'whatsapp.embedded_signup_config_id' => null]);
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/whatsapp/connection')
            ->assertOk()
            ->assertJsonPath('signup.app_id', null)
            ->assertJsonPath('signup.config_id', null);
    }

    public function test_show_returns_the_signup_config_when_set(): void
    {
        config(['whatsapp.app_id' => 'APP_ID', 'whatsapp.embedded_signup_config_id' => 'CONFIG_ID']);
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/whatsapp/connection')
            ->assertOk()
            ->assertJsonPath('signup.app_id', 'APP_ID')
            ->assertJsonPath('signup.config_id', 'CONFIG_ID');
    }

    public function test_test_message_rejects_an_invalid_number(): void
    {
        $this->installedShop(['country_code' => 'PK']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/test-message', ['to' => 'not-a-number'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_phone');
    }

    public function test_test_message_is_rate_limited_after_five_per_hour(): void
    {
        $shop = $this->installedShop(['country_code' => 'PK']);
        $key = 'wa-connection-test:'.$shop->id;
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($key, 3600);
        }

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/test-message', ['to' => '923001234567'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'rate_limited')
            ->assertJsonStructure(['code', 'message', 'retry_after']);
    }

    public function test_test_message_requires_a_connection(): void
    {
        $this->installedShop(['country_code' => 'PK']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/test-message', ['to' => '923001234567'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_connected');
    }

    public function test_test_message_sends_hello_world_and_is_idempotent(): void
    {
        $shop = $this->installedShop(['country_code' => 'PK']);
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'connected',
            'allow_utility' => true,
            'require_opt_in' => false,
        ]);
        Template::factory()->create([
            'shop_id' => $shop->id,
            'name' => 'hello_world',
            'language' => 'en_US',
            'category' => 'utility',
            'status' => TemplateStatus::Approved,
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.T']]])]);

        $first = $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/test-message', ['to' => '923001234567', 'client_message_id' => 'test-key-1'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('messages', [
            'shop_id' => $shop->id,
            'direction' => 'outbound',
            'template_name' => 'hello_world',
            'client_message_id' => 'test-key-1',
        ]);

        // Same key again → the original message, no second send (idempotent).
        $second = $this->withToken($this->sessionToken())
            ->postJson('/api/herald/whatsapp/test-message', ['to' => '923001234567', 'client_message_id' => 'test-key-1'])
            ->assertOk();

        $this->assertSame($first->json('message_id'), $second->json('message_id'));
        $this->assertSame(1, Template::query()->count()); // sanity: no dupes
        Http::assertSentCount(1);
        $this->assertDatabaseCount('messages', 1);
    }
}
