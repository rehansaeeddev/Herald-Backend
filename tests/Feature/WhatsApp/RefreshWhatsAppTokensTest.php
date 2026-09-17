<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefreshWhatsAppTokensTest extends TestCase
{
    use RefreshDatabase;

    private const OAUTH = 'https://graph.facebook.com/v26.0/oauth/access_token*';

    private const DEBUG = 'https://graph.facebook.com/v26.0/debug_token*';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.app_id' => 'APP_ID', 'whatsapp.app_secret' => 'APP_SECRET']);
    }

    private function connected(array $overrides = []): WhatsappConnection
    {
        return WhatsappConnection::factory()->create(array_merge([
            'shop_id' => Shop::factory(),
            'status' => 'connected',
            'access_token' => 'CURRENT',
        ], $overrides));
    }

    public function test_refreshes_a_token_within_the_threshold(): void
    {
        $connection = $this->connected(['token_expires_at' => now()->addDays(3)]);

        Http::fake([
            self::DEBUG => Http::response(['data' => ['is_valid' => true, 'expires_at' => now()->addDays(3)->timestamp]]),
            self::OAUTH => Http::response(['access_token' => 'REFRESHED']),
        ]);

        $this->artisan('whatsapp:refresh-tokens')->assertSuccessful();

        $this->assertSame('REFRESHED', $connection->fresh()->access_token);
    }

    public function test_skips_a_token_that_is_not_near_expiry(): void
    {
        $connection = $this->connected(['token_expires_at' => now()->addDays(30)]);

        Http::fake([
            self::DEBUG => Http::response(['data' => ['is_valid' => true, 'expires_at' => now()->addDays(30)->timestamp]]),
            self::OAUTH => Http::response(['access_token' => 'SHOULD_NOT_BE_USED']),
        ]);

        $this->artisan('whatsapp:refresh-tokens')->assertSuccessful();

        $this->assertSame('CURRENT', $connection->fresh()->access_token);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'fb_exchange_token'));
    }

    public function test_invalid_token_is_flagged_reauth_required(): void
    {
        $shop = Shop::factory()->create();
        $connection = $this->connected(['shop_id' => $shop->id, 'token_expires_at' => now()->addDays(3)]);

        // Meta code 190 = the token is dead.
        Http::fake([
            self::DEBUG => Http::response(['error' => ['message' => 'expired', 'code' => 190]], 401),
        ]);

        $this->artisan('whatsapp:refresh-tokens')->assertSuccessful();

        $connection->refresh();
        $this->assertSame('reauth_required', $connection->status);
        $this->assertNotNull($connection->status_reason);
        $this->assertDatabaseHas('activity_events', [
            'shop_id' => $shop->id, 'category' => 'system', 'tone' => 'critical',
        ]);
        // A dead token is not then refreshed.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'fb_exchange_token'));
    }
}
