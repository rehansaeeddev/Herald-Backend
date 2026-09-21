<?php

namespace Tests\Feature\Setup;

use App\Models\ActivityEvent;
use App\Models\Automation;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET /setup/status + POST /setup/dismiss — the wizard's three real signals and
 * the persisted "Skip for now".
 */
class SetupStatusTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function fetchStatus(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/setup/status');
    }

    private function dismiss(): TestResponse
    {
        return $this->withToken($this->sessionToken())->postJson('/api/herald/setup/dismiss');
    }

    private function seedTestSend(Shop $shop): void
    {
        ActivityEvent::factory()->create([
            'shop_id' => $shop->id,
            'category' => 'system',
            'tone' => 'info',
            'text' => 'Test message sent from the Connection page.',
            'meta' => ['type' => 'connection_test_send', 'message_id' => 1],
        ]);
    }

    public function test_reports_the_three_real_signals(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected']);
        Automation::factory()->count(2)->create(['shop_id' => $shop->id, 'status' => 'active']);
        Automation::factory()->create(['shop_id' => $shop->id, 'status' => 'paused']);
        $this->seedTestSend($shop);

        $this->fetchStatus()
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('automations_active', 2)
            ->assertJsonPath('test_sent', true)
            ->assertJsonPath('dismissed_at', null);
    }

    public function test_defaults_are_all_false_or_zero(): void
    {
        $this->installedShop();

        $this->fetchStatus()
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('automations_active', 0)
            ->assertJsonPath('test_sent', false)
            ->assertJsonPath('dismissed_at', null);
    }

    public function test_test_sent_needs_the_specific_activity_event(): void
    {
        $shop = $this->installedShop();
        // A different activity event must NOT count as a test send.
        ActivityEvent::factory()->create([
            'shop_id' => $shop->id, 'category' => 'send', 'tone' => 'success',
            'text' => 'Order confirmation delivered', 'meta' => ['type' => 'campaign_send'],
        ]);

        $this->fetchStatus()->assertJsonPath('test_sent', false);

        $this->seedTestSend($shop);

        $this->fetchStatus()->assertJsonPath('test_sent', true);
    }

    public function test_dismiss_persists_and_is_idempotent(): void
    {
        $shop = $this->installedShop();

        $first = $this->dismiss()->assertOk()->json('dismissed_at');
        $this->assertNotNull($first);
        $this->assertNotNull($shop->fresh()->setup_dismissed_at);

        // The status endpoint now reports the same timestamp.
        $this->fetchStatus()->assertJsonPath('dismissed_at', $first);

        // Dismissing again doesn't move the timestamp.
        $this->dismiss()->assertOk()->assertJsonPath('dismissed_at', $first);
    }

    public function test_status_is_shop_scoped(): void
    {
        $this->installedShop();
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $other->id, 'status' => 'connected']);
        Automation::factory()->create(['shop_id' => $other->id, 'status' => 'active']);
        $this->seedTestSend($other);

        $this->fetchStatus()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('automations_active', 0)
            ->assertJsonPath('test_sent', false);
    }
}
