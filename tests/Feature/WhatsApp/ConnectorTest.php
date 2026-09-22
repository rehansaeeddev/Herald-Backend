<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Connector;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppForeignToken;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConfigured;
use App\Services\WhatsApp\Exceptions\WhatsAppNumberTaken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const OAUTH = 'https://graph.facebook.com/v26.0/oauth/access_token*';

    private const DEBUG = 'https://graph.facebook.com/v26.0/debug_token*';

    private const SUBSCRIBE = 'https://graph.facebook.com/v26.0/*/subscribed_apps';

    private const REGISTER = 'https://graph.facebook.com/v26.0/*/register';

    private const PHONE_NUMBERS = 'https://graph.facebook.com/v26.0/*/phone_numbers*';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_id' => 'APP_ID', 'whatsapp.app_secret' => 'APP_SECRET']);
    }

    private function connector(): Connector
    {
        return new Connector;
    }

    private function okDebug(int $expiresAt = 0)
    {
        return Http::response(['data' => ['is_valid' => true, 'app_id' => 'APP_ID', 'expires_at' => $expiresAt]]);
    }

    public function test_embedded_signup_connects_and_onboards(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'EMB_TOKEN']),
            self::DEBUG => $this->okDebug(now()->addDays(50)->timestamp),
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $shop = Shop::factory()->create();
        $connection = $this->connector()->connectViaEmbeddedSignup($shop, 'CODE', 'PHONE_1', 'WABA_1');

        $this->assertSame('connected', $connection->status);
        $this->assertSame('embedded_signup', $connection->connected_via);
        $this->assertSame('PHONE_1', $connection->phone_number_id);
        $this->assertSame('EMB_TOKEN', $connection->access_token);
        $this->assertNotNull($connection->token_expires_at);
        $this->assertNotNull($connection->registration_pin);
    }

    public function test_no_invented_expiry_for_a_permanent_token(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'PERM']),
            self::DEBUG => $this->okDebug(0), // 0 = never expires
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $connection = $this->connector()->connectViaEmbeddedSignup(Shop::factory()->create(), 'CODE', 'P', 'W');

        $this->assertNull($connection->token_expires_at);
    }

    public function test_failed_code_exchange_throws_never_pending(): void
    {
        Http::fake([self::OAUTH => Http::response(['error' => ['message' => 'bad code', 'code' => 100]], 400)]);

        $this->expectException(WhatsAppApiException::class);
        $this->connector()->connectViaEmbeddedSignup(Shop::factory()->create(), 'BAD', 'P', 'W');
    }

    public function test_missing_app_secret_is_a_config_error_before_any_call(): void
    {
        config(['whatsapp.app_secret' => null]);
        Http::fake();

        try {
            $this->connector()->connectViaEmbeddedSignup(Shop::factory()->create(), 'CODE', 'P', 'W');
            $this->fail('expected WhatsAppNotConfigured');
        } catch (WhatsAppNotConfigured) {
            Http::assertNothingSent();
        }
    }

    public function test_onboarding_failure_lands_pending_then_retry_connects(): void
    {
        // subscribed_apps fails on the first connect, succeeds on the retry.
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'T']),
            self::DEBUG => $this->okDebug(now()->addDays(50)->timestamp),
            self::SUBSCRIBE => Http::sequence()
                ->push(['error' => ['message' => 'subscribe failed', 'code' => 100]], 400)
                ->push(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $shop = Shop::factory()->create();
        $connection = $this->connector()->connectViaEmbeddedSignup($shop, 'CODE', 'P', 'W');

        $this->assertSame('pending', $connection->status);
        // Merchants never see raw Meta text — the reason is a mapped code.
        $this->assertSame('connection.registration_failed', $connection->status_reason);
        // Token was still stored, so retry has something to work with.
        $this->assertSame('T', $connection->access_token);

        $retried = $this->connector()->retryOnboarding($connection->fresh());

        $this->assertSame('connected', $retried->status);
        $this->assertNull($retried->status_reason);
    }

    public function test_reconnecting_the_same_number_reuses_the_pin(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'T']),
            self::DEBUG => $this->okDebug(now()->addDays(50)->timestamp),
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $shop = Shop::factory()->create();

        $first = $this->connector()->connectViaEmbeddedSignup($shop, 'CODE', 'PHONE_1', 'WABA_1');
        $pin = $first->registration_pin;
        $this->assertNotNull($pin);

        // Disconnect keeps the PIN (Meta still holds it on the number).
        $this->connector()->disconnect($shop->fresh());
        $this->assertNotNull($first->fresh()->registration_pin);

        $second = $this->connector()->connectViaEmbeddedSignup($shop->fresh(), 'CODE2', 'PHONE_1', 'WABA_1');

        $this->assertSame('connected', $second->status);
        $this->assertSame($pin, $second->registration_pin, 'same number must reuse the PIN Meta already has');
    }

    public function test_reconnecting_a_different_number_generates_a_new_pin(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'T']),
            self::DEBUG => $this->okDebug(now()->addDays(50)->timestamp),
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $shop = Shop::factory()->create();

        $first = $this->connector()->connectViaEmbeddedSignup($shop, 'CODE', 'PHONE_1', 'WABA_1');
        $pin = $first->registration_pin;

        $this->connector()->disconnect($shop->fresh());

        $second = $this->connector()->connectViaEmbeddedSignup($shop->fresh(), 'CODE2', 'PHONE_2', 'WABA_1');

        $this->assertSame('connected', $second->status);
        $this->assertNotSame($pin, $second->registration_pin, 'a different number must start with a fresh PIN');
        $this->assertSame('PHONE_2', $second->registration_pin_number_id);
    }

    public function test_pin_mismatch_lands_pin_incorrect_and_does_not_auto_retry(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'T']),
            self::DEBUG => $this->okDebug(now()->addDays(50)->timestamp),
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['error' => ['message' => '(#133005) Two step verification PIN Mismatch', 'code' => 133005]], 400),
        ]);

        $connection = $this->connector()->connectViaEmbeddedSignup(Shop::factory()->create(), 'CODE', 'PHONE_1', 'WABA_1');

        $this->assertSame('pin_incorrect', $connection->status);
        $this->assertSame('connection.pin_incorrect', $connection->status_reason);

        // No auto-retry: the register step is attempted exactly once.
        $registerCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/register'))
            ->count();
        $this->assertSame(1, $registerCalls, 'a PIN mismatch must not auto-retry');
    }

    public function test_register_with_the_correct_pin_connects_and_stores_it(): void
    {
        $shop = Shop::factory()->create();
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'pin_incorrect',
            'status_reason' => 'connection.pin_incorrect',
            'connected_via' => 'embedded_signup',
            'phone_number_id' => 'PHONE_1',
            'waba_id' => 'WABA_1',
            'access_token' => 'T',
        ]);

        Http::fake([self::REGISTER => Http::response(['success' => true])]);

        $result = $this->connector()->registerWithPin($connection, '246810');

        $this->assertSame('connected', $result->status);
        $this->assertNull($result->status_reason);
        $this->assertSame('246810', $result->registration_pin);
        $this->assertSame('PHONE_1', $result->registration_pin_number_id);
    }

    public function test_register_with_a_wrong_pin_stays_pin_incorrect(): void
    {
        $shop = Shop::factory()->create();
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => $shop->id,
            'status' => 'pin_incorrect',
            'connected_via' => 'embedded_signup',
            'phone_number_id' => 'PHONE_1',
            'waba_id' => 'WABA_1',
            'access_token' => 'T',
        ]);

        Http::fake([self::REGISTER => Http::response(['error' => ['message' => '(#133005) Two step verification PIN Mismatch', 'code' => 133005]], 400)]);

        $result = $this->connector()->registerWithPin($connection, '000000');

        $this->assertSame('pin_incorrect', $result->status);
        $this->assertSame('connection.pin_incorrect', $result->status_reason);
    }

    public function test_connecting_a_number_held_by_another_shop_throws_taken(): void
    {
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create([
            'shop_id' => $other->id, 'status' => 'connected', 'phone_number_id' => 'SHARED',
        ]);

        Http::fake([self::DEBUG => $this->okDebug()]);

        $this->expectException(WhatsAppNumberTaken::class);
        $this->connector()->connectManually(Shop::factory()->create(), 'SHARED', 'WABA', 'TOKEN');
    }

    public function test_coexistence_resolves_phone_and_skips_register(): void
    {
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'T']),
            self::DEBUG => $this->okDebug(0),
            self::PHONE_NUMBERS => Http::response(['data' => [['id' => 'RESOLVED_PHONE']]]),
            self::SUBSCRIBE => Http::response(['success' => true]),
            self::REGISTER => Http::response(['success' => true]),
        ]);

        $connection = $this->connector()->connectViaEmbeddedSignup(
            Shop::factory()->create(), 'CODE', null, 'WABA', coexistence: true,
        );

        $this->assertSame('connected', $connection->status);
        $this->assertSame('coexistence', $connection->connected_via);
        $this->assertSame('RESOLVED_PHONE', $connection->phone_number_id);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/register'));
    }

    public function test_manual_connect_rejects_a_token_from_another_app(): void
    {
        Http::fake([self::DEBUG => Http::response(['data' => ['is_valid' => true, 'app_id' => 'OTHER_APP', 'expires_at' => 0]])]);

        $this->expectException(WhatsAppForeignToken::class);
        $this->connector()->connectManually(Shop::factory()->create(), '12345', '67890', 'FOREIGN');
    }

    public function test_manual_connect_pends_when_number_is_not_on_the_cloud_api(): void
    {
        Http::fake([
            self::DEBUG => $this->okDebug(),
            'https://graph.facebook.com/v26.0/12345?*' => Http::response(['platform_type' => 'NOT_APPLICABLE']),
            self::SUBSCRIBE => Http::response(['success' => true]),
        ]);

        $connection = $this->connector()->connectManually(Shop::factory()->create(), '12345', '67890', 'TOKEN');

        $this->assertSame('pending', $connection->status);
        $this->assertStringContainsString('Register this number', (string) $connection->status_reason);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/register'));
    }

    public function test_manual_connect_succeeds_when_number_is_on_the_cloud_api(): void
    {
        Http::fake([
            self::DEBUG => $this->okDebug(),
            'https://graph.facebook.com/v26.0/12345?*' => Http::response(['platform_type' => 'CLOUD_API']),
            self::SUBSCRIBE => Http::response(['success' => true]),
        ]);

        $connection = $this->connector()->connectManually(Shop::factory()->create(), '12345', '67890', 'TOKEN');

        $this->assertSame('connected', $connection->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/register'));
    }

    public function test_disconnect_releases_the_number_and_keeps_profile(): void
    {
        $shop = Shop::factory()->create();
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected',
            'phone_number_id' => 'P', 'waba_id' => 'W', 'access_token' => 'T',
            'token_expires_at' => now()->addDays(30), 'display_name' => 'Keep Me',
        ]);

        Http::fake([self::SUBSCRIBE => Http::response(['success' => true])]);

        $this->connector()->disconnect($shop);
        $connection->refresh();

        $this->assertSame('disconnected', $connection->status);
        $this->assertNull($connection->phone_number_id);
        $this->assertNull($connection->waba_id);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->token_expires_at);
        $this->assertSame('Keep Me', $connection->display_name);
        // best-effort unsubscribe was attempted
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/subscribed_apps'));
    }
}
