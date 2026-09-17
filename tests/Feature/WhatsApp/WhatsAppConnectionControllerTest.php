<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
}
