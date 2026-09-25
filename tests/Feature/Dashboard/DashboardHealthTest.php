<?php

namespace Tests\Feature\Dashboard;

use App\Console\Commands\CheckAiModel;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WebhookRejection;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class DashboardHealthTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        Carbon::setTestNow('2026-09-18 12:00:00');
    }

    private function health(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/dashboard/health');
    }

    private function connection(Shop $shop, array $attributes = []): WhatsappConnection
    {
        return WhatsappConnection::factory()->create(array_merge(['shop_id' => $shop->id], $attributes));
    }

    private function rejectionAt(Shop $shop, Carbon $at): void
    {
        WebhookRejection::create(['shop_id' => $shop->id, 'topic' => 'orders/create'])
            ->forceFill(['created_at' => $at])->save();
    }

    // ---- shape -------------------------------------------------------------

    public function test_returns_five_rows_in_a_stable_order(): void
    {
        $this->installedShop();

        $this->health()
            ->assertOk()
            ->assertJsonCount(5, 'rows')
            ->assertJsonPath('rows.0.key', 'meta_cloud_api')
            ->assertJsonPath('rows.1.key', 'shopify_webhooks')
            ->assertJsonPath('rows.2.key', 'send_queue')
            ->assertJsonPath('rows.3.key', 'template_drafts')
            ->assertJsonPath('rows.4.key', 'access_token');
    }

    public function test_ai_row_is_absent_when_ai_is_off_but_appears_when_configured(): void
    {
        $this->installedShop();

        // AI off (default in tests) → no sixth row.
        $this->health()->assertOk()->assertJsonCount(5, 'rows');

        // Configured + last check passed → a success 'ai_model' row is appended.
        config(['ai.api_key' => 'k', 'ai.base_url' => 'https://ai.test/v1', 'ai.model' => 'good-model']);
        Cache::put(CheckAiModel::CACHE_KEY, ['ok' => true, 'checked_at' => now()->toIso8601String()], now()->addDay());

        $this->health()->assertOk()
            ->assertJsonCount(6, 'rows')
            ->assertJsonPath('rows.5.key', 'ai_model')
            ->assertJsonPath('rows.5.tone', 'success');

        // A failed model check → the row turns critical.
        Cache::put(CheckAiModel::CACHE_KEY, ['ok' => false, 'checked_at' => now()->toIso8601String()], now()->addDay());
        $this->health()->assertOk()->assertJsonPath('rows.5.tone', 'critical');
    }

    // ---- meta cloud api ----------------------------------------------------

    public function test_meta_row_is_live_with_freshness_when_connected(): void
    {
        $shop = $this->installedShop();
        $this->connection($shop, ['status' => 'connected', 'last_health_checked_at' => now()->subHours(3)]);

        $response = $this->health()->assertOk()->assertJsonPath('rows.0.tone', 'success');
        $this->assertSame('Live · checked 3h ago', $response->json('rows.0.value'));
    }

    public function test_meta_row_is_critical_when_reauth_required(): void
    {
        $shop = $this->installedShop();
        $this->connection($shop, ['status' => 'reauth_required']);

        $this->health()->assertOk()
            ->assertJsonPath('rows.0.value', 'Reconnect needed')
            ->assertJsonPath('rows.0.tone', 'critical');
    }

    public function test_meta_row_is_not_connected_without_a_connection(): void
    {
        $this->installedShop();

        $this->health()->assertOk()
            ->assertJsonPath('rows.0.value', 'Not connected')
            ->assertJsonPath('rows.0.tone', 'attention');
    }

    // ---- shopify webhooks --------------------------------------------------

    public function test_webhooks_row_is_neutral_when_nothing_has_arrived_yet(): void
    {
        $this->installedShop();

        $this->health()->assertOk()
            ->assertJsonPath('rows.1.value', 'No events yet')
            ->assertJsonPath('rows.1.tone', 'neutral');
    }

    public function test_webhooks_row_reports_recent_delivery_as_success(): void
    {
        $this->installedShop(['last_webhook_received_at' => now()->subMinutes(12)]);

        $response = $this->health()->assertOk()->assertJsonPath('rows.1.tone', 'success');
        $this->assertStringStartsWith('Last event', $response->json('rows.1.value'));
    }

    public function test_webhooks_row_is_critical_when_a_wrong_secret_rejects_everything(): void
    {
        // Rejections in the last 24h AND no valid delivery since (never received one).
        $shop = $this->installedShop(['last_webhook_received_at' => null]);
        $this->rejectionAt($shop, now()->subHours(2));
        $this->rejectionAt($shop, now()->subHour());

        $this->health()->assertOk()
            ->assertJsonPath('rows.1.value', 'Events rejected — reconnect the app')
            ->assertJsonPath('rows.1.tone', 'critical');
    }

    public function test_webhooks_row_ignores_rejections_when_valid_events_still_arrive(): void
    {
        // Junk was rejected 30 min ago, but a valid webhook verified 5 min ago —
        // the secret is fine, so this is noise: keep the count, raise no alarm.
        $shop = $this->installedShop(['last_webhook_received_at' => now()->subMinutes(5)]);
        $this->rejectionAt($shop, now()->subMinutes(30));

        $this->health()->assertOk()
            ->assertJsonPath('rows.1.tone', 'success');
    }

    public function test_webhooks_row_ignores_rejections_older_than_24h(): void
    {
        $shop = $this->installedShop(['last_webhook_received_at' => null]);
        $this->rejectionAt($shop, now()->subHours(30)); // outside the 24h window

        $this->health()->assertOk()
            ->assertJsonPath('rows.1.value', 'No events yet')
            ->assertJsonPath('rows.1.tone', 'neutral');
    }

    // ---- send queue --------------------------------------------------------

    public function test_send_queue_is_clear_with_no_due_backlog(): void
    {
        $shop = $this->installedShop();
        // A future send is not "due" yet — must not count.
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'run_at' => now()->addHour()]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.2.value', 'Clear')
            ->assertJsonPath('rows.2.tone', 'success');
    }

    public function test_send_queue_backlog_is_healthy_when_the_oldest_due_row_is_fresh(): void
    {
        $shop = $this->installedShop();
        // A big backlog, but the oldest is only 5 min old — a campaign, not a stall.
        ScheduledSend::factory()->count(3)->create(['shop_id' => $shop->id, 'status' => 'pending', 'run_at' => now()->subMinutes(5)]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.2.value', '3 due')
            ->assertJsonPath('rows.2.tone', 'success');
    }

    public function test_send_queue_is_attention_past_fifteen_minutes(): void
    {
        $shop = $this->installedShop();
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'run_at' => now()->subMinutes(20)]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.2.value', '1 due')
            ->assertJsonPath('rows.2.tone', 'attention');
    }

    public function test_send_queue_is_critical_when_the_oldest_due_row_is_stuck(): void
    {
        $shop = $this->installedShop();
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'run_at' => now()->subMinutes(45)]);
        // A fresh one too — tone comes from the OLDEST, so this stays critical.
        ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'run_at' => now()->subMinute()]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.2.value', '2 due')
            ->assertJsonPath('rows.2.tone', 'critical');
    }

    // ---- template drafts ---------------------------------------------------

    public function test_template_drafts_none(): void
    {
        $shop = $this->installedShop();
        Template::factory()->create(['shop_id' => $shop->id]); // approved by default

        $this->health()->assertOk()
            ->assertJsonPath('rows.3.value', 'None')
            ->assertJsonPath('rows.3.tone', 'success');
    }

    public function test_template_drafts_counted(): void
    {
        $shop = $this->installedShop();
        Template::factory()->count(2)->draft()->create(['shop_id' => $shop->id]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.3.value', '2 drafts')
            ->assertJsonPath('rows.3.tone', 'attention');
    }

    // ---- access token ------------------------------------------------------

    public function test_access_token_renews_when_far_from_expiry(): void
    {
        $shop = $this->installedShop();
        $this->connection($shop, ['token_expires_at' => now()->addDays(60)]);

        $response = $this->health()->assertOk()->assertJsonPath('rows.4.tone', 'success');
        $this->assertSame('renews Nov 17', $response->json('rows.4.value'));
    }

    public function test_access_token_expires_soon_within_seven_days(): void
    {
        $shop = $this->installedShop();
        $this->connection($shop, ['token_expires_at' => now()->addDays(3)]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.4.value', 'Expires soon')
            ->assertJsonPath('rows.4.tone', 'attention');
    }

    public function test_access_token_expired(): void
    {
        $shop = $this->installedShop();
        $this->connection($shop, ['token_expires_at' => now()->subDay()]);

        $this->health()->assertOk()
            ->assertJsonPath('rows.4.value', 'Expired')
            ->assertJsonPath('rows.4.tone', 'critical');
    }

    public function test_access_token_is_a_dash_without_a_connection(): void
    {
        $this->installedShop();

        $this->health()->assertOk()
            ->assertJsonPath('rows.4.value', '—')
            ->assertJsonPath('rows.4.tone', 'neutral');
    }
}
