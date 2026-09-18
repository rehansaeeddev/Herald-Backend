<?php

namespace Tests\Feature\Dashboard;

use App\Models\Automation;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class DashboardOverviewTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function overview(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/dashboard/overview');
    }

    public function test_greeting_is_computed_in_the_shops_timezone_not_the_host_clock(): void
    {
        // 13:00 UTC is "afternoon" on the host, but 18:00 in Karachi — "evening".
        // Asserting evening proves we used the shop's timezone, not the server's.
        Carbon::setTestNow('2026-09-18 13:00:00');
        $this->installedShop(['timezone' => 'Asia/Karachi']);

        $this->overview()
            ->assertOk()
            ->assertJsonPath('greeting', 'Good evening')
            ->assertJsonPath('shop_name', 'herald-test')
            ->assertJsonPath('shop_domain', $this->shopDomain);
    }

    public function test_greeting_falls_back_to_utc_when_the_shop_has_no_timezone(): void
    {
        Carbon::setTestNow('2026-09-18 09:00:00'); // 09:00 UTC → morning
        $this->installedShop(['timezone' => null]);

        $this->overview()->assertOk()->assertJsonPath('greeting', 'Good morning');
    }

    public function test_connection_state_is_none_when_there_is_no_whatsapp_connection(): void
    {
        $this->installedShop();

        $this->overview()
            ->assertOk()
            ->assertJsonPath('connection.state', 'none')
            ->assertJsonPath('connection.phone', null);
    }

    public function test_connection_state_is_connected_with_the_phone_number(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number' => '+92 317 6683449',
        ]);

        $this->overview()
            ->assertOk()
            ->assertJsonPath('connection.state', 'connected')
            ->assertJsonPath('connection.phone', '+92 317 6683449');
    }

    public function test_a_provisioned_but_unhealthy_connection_reads_disconnected(): void
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'reauth_required', 'phone_number_id' => '123456789',
        ]);

        $this->overview()->assertOk()->assertJsonPath('connection.state', 'disconnected');
    }

    public function test_active_automations_are_counted_and_top_are_by_sends_this_week(): void
    {
        Carbon::setTestNow('2026-09-18 12:00:00');
        $shop = $this->installedShop();

        $a = Automation::factory()->create(['shop_id' => $shop->id, 'name' => 'Order confirmation', 'status' => 'active']);
        $b = Automation::factory()->create(['shop_id' => $shop->id, 'name' => 'Shipping update', 'status' => 'active']);
        Automation::factory()->create(['shop_id' => $shop->id, 'status' => 'draft']); // not active

        // A: 3 sent this week; B: 1 sent this week.
        $this->sent($shop, $a, 3, now()->subDays(2));
        $this->sent($shop, $b, 1, now()->subDays(1));
        // A: an older send (10 days ago) that must NOT count toward "this week".
        $this->sent($shop, $a, 5, now()->subDays(10));
        // Noise that must be ignored: a pending send, and a campaign send (no automation).
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'automation_id' => $a->id, 'kind' => 'automation_send', 'status' => 'pending', 'run_at' => now()]);
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'kind' => 'campaign_send', 'status' => 'sent', 'run_at' => now()]);

        $this->overview()
            ->assertOk()
            ->assertJsonPath('automations.active', 2)
            ->assertJsonPath('automations.top.0.name', 'Order confirmation')
            ->assertJsonPath('automations.top.0.sends', 3)
            ->assertJsonPath('automations.top.1.name', 'Shipping update')
            ->assertJsonPath('automations.top.1.sends', 1)
            ->assertJsonCount(2, 'automations.top');
    }

    private function sent(Shop $shop, Automation $automation, int $count, Carbon $at): void
    {
        for ($i = 0; $i < $count; $i++) {
            ScheduledSend::factory()->create([
                'shop_id' => $shop->id,
                'automation_id' => $automation->id,
                'kind' => 'automation_send',
                'status' => 'sent',
                'run_at' => $at,
            ]);
        }
    }
}
