<?php

namespace Tests\Feature\Analytics;

use App\Models\Checkout;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET /analytics — the daily time series. Aggregation is grouped SQL; the
 * timezone test pins the day-boundary behaviour.
 */
class AnalyticsTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function analytics(?int $range = null): TestResponse
    {
        $uri = 'analytics'.($range !== null ? "?range={$range}" : '');

        return $this->withToken($this->sessionToken())->getJson("/api/herald/{$uri}");
    }

    private function outbound(Shop $shop, Conversation $convo, string $status, Carbon $at): void
    {
        Message::factory()->create(['shop_id' => $shop->id, 'conversation_id' => $convo->id, 'direction' => 'outbound', 'status' => $status, 'created_at' => $at]);
    }

    public function test_defaults_to_30_days_with_the_expected_shape(): void
    {
        $this->installedShop();

        $this->analytics()
            ->assertOk()
            ->assertJsonPath('range_days', 30)
            ->assertJsonCount(30, 'series')
            ->assertJsonPath('has_data', false)
            ->assertJsonStructure(['range_days', 'timezone', 'has_data', 'totals' => ['sent', 'delivered', 'read', 'inbound', 'carts_recovered'], 'series']);
    }

    public function test_range_7_and_90(): void
    {
        $this->installedShop();

        $this->analytics(7)->assertOk()->assertJsonPath('range_days', 7)->assertJsonCount(7, 'series');
        $this->analytics(90)->assertOk()->assertJsonPath('range_days', 90)->assertJsonCount(90, 'series');
    }

    public function test_rejects_an_unknown_range(): void
    {
        $this->installedShop();

        $this->analytics(5)
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_range_days')
            ->assertJsonPath('field', 'range');
    }

    public function test_aggregates_messages_and_recovered_by_day_shop_scoped(): void
    {
        Carbon::setTestNow('2026-01-20 12:00:00');
        $shop = $this->installedShop(['timezone' => 'UTC']);
        $convo = Conversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(60)]);

        $dayA = Carbon::parse('2026-01-15 10:00:00');
        $this->outbound($shop, $convo, 'sent', $dayA);
        $this->outbound($shop, $convo, 'sent', $dayA);
        $this->outbound($shop, $convo, 'delivered', $dayA);
        $this->outbound($shop, $convo, 'read', $dayA);
        Message::factory()->create(['shop_id' => $shop->id, 'conversation_id' => $convo->id, 'direction' => 'inbound', 'status' => 'received', 'created_at' => $dayA]);
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'recovered_at' => $dayA]);

        // Out of range (200 days ago) — excluded.
        $this->outbound($shop, $convo, 'sent', now()->subDays(200));
        // Another shop's data on the same day — excluded.
        $other = Shop::factory()->create();
        $otherConvo = Conversation::factory()->create(['shop_id' => $other->id]);
        $this->outbound($other, $otherConvo, 'sent', $dayA);

        $response = $this->analytics(30)->assertOk();
        $series = collect($response->json('series'));
        $point = $series->firstWhere('date', '2026-01-15');

        $this->assertSame(4, $point['sent']);       // 2 sent + 1 delivered + 1 read
        $this->assertSame(2, $point['delivered']);  // delivered + read
        $this->assertSame(1, $point['read']);
        $this->assertSame(1, $point['inbound']);
        $this->assertSame(1, $point['carts_recovered']);

        $response->assertJsonPath('has_data', true)
            ->assertJsonPath('totals.sent', 4)
            ->assertJsonPath('totals.inbound', 1)
            ->assertJsonPath('totals.carts_recovered', 1);
    }

    public function test_buckets_days_in_the_shop_timezone(): void
    {
        Carbon::setTestNow('2026-01-20 12:00:00');
        $shop = $this->installedShop(['timezone' => 'Asia/Karachi']); // UTC+5, no DST
        $convo = Conversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(60)]);

        // 23:30 UTC on the 15th is 04:30 on the 16th in Karachi → next local day.
        $this->outbound($shop, $convo, 'sent', Carbon::parse('2026-01-15 23:30:00'));
        // 18:00 UTC on the 15th is 23:00 the same day in Karachi → same local day.
        $this->outbound($shop, $convo, 'sent', Carbon::parse('2026-01-15 18:00:00'));

        $series = collect($this->analytics(30)->assertOk()->json('series'));

        $this->assertSame(1, $series->firstWhere('date', '2026-01-16')['sent'], 'the 23:30 UTC message lands on the next local day');
        $this->assertSame(1, $series->firstWhere('date', '2026-01-15')['sent'], 'the 18:00 UTC message stays on the local day');
    }
}
