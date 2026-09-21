<?php

namespace Tests\Feature\Commerce;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET /commerce/metrics — the four headline numbers + three tab counts.
 *
 * The load-bearing assertion is the recovery rate: it counts only carts WITH a
 * phone, on both sides of the fraction, and only within the 3-day window — that's
 * what makes the "Of carts with a phone number" caption honest.
 */
class CartMetricsTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function metrics(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/commerce/metrics');
    }

    public function test_headline_numbers_and_counts(): void
    {
        $shop = $this->installedShop(['currency' => 'PKR']);

        $inWindow = now()->subDay();
        $outOfWindow = now()->subDays(5);

        // --- Recovered carts ---
        // Two recovered WITH a phone, in the window → rate numerator + revenue.
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'wa_id' => '923000000001', 'total_cents' => 1000, 'recovered_at' => $inWindow]);
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'wa_id' => '923000000002', 'total_cents' => 2500, 'recovered_at' => $inWindow]);
        // One recovered with NO phone, in the window → real money back (counts in
        // revenue + count) but NOT in the phone-restricted rate numerator.
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'wa_id' => null, 'total_cents' => 5000, 'recovered_at' => $inWindow]);
        // One recovered with a phone but OUTSIDE the window → excluded everywhere.
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'wa_id' => '923000000003', 'total_cents' => 9999, 'recovered_at' => $outOfWindow]);

        // --- Open carts ---
        // Two open WITH a phone, abandoned in the window → rate denominator.
        Checkout::factory()->create(['shop_id' => $shop->id, 'status' => 'open', 'wa_id' => '923000000004', 'abandoned_at' => $inWindow]);
        Checkout::factory()->create(['shop_id' => $shop->id, 'status' => 'open', 'wa_id' => '923000000005', 'abandoned_at' => $inWindow]);
        // Open with a phone but abandoned OUTSIDE the window → not in the denominator.
        Checkout::factory()->create(['shop_id' => $shop->id, 'status' => 'open', 'wa_id' => '923000000006', 'abandoned_at' => $outOfWindow]);
        // Three open with NO phone → the missing-phone backlog (not windowed).
        Checkout::factory()->count(3)->create(['shop_id' => $shop->id, 'status' => 'open', 'wa_id' => null]);

        // --- COD orders ---
        Order::factory()->cod()->count(3)->create(['shop_id' => $shop->id, 'cod_status' => 'confirmed', 'processed_at' => $inWindow]);
        Order::factory()->cod()->count(2)->create(['shop_id' => $shop->id, 'cod_status' => 'pending', 'processed_at' => $inWindow]);
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'declined', 'processed_at' => $inWindow]);
        // COD outside the window → excluded from the rate, still in the tab count.
        Order::factory()->cod()->create(['shop_id' => $shop->id, 'cod_status' => 'confirmed', 'processed_at' => $outOfWindow]);
        // A non-COD order → in the Orders tab count only.
        Order::factory()->create(['shop_id' => $shop->id, 'processed_at' => $inWindow]);

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('window_days', 3)
            ->assertJsonPath('currency', 'PKR')
            // Revenue + count are ALL recovered in the window (1000+2500+5000).
            ->assertJsonPath('recovered_revenue_cents', 8500)
            ->assertJsonPath('recovered_count', 3)
            // Rate: recovered-with-phone (2) ÷ [that (2) + open-with-phone (2)] = 50%.
            ->assertJsonPath('recovery_rate', 50)
            // COD confirmed (3) ÷ COD in window (6) = 50%; 2 pending waiting.
            ->assertJsonPath('cod_confirmation_rate', 50)
            ->assertJsonPath('cod_waiting', 2)
            // Currently-open carts with no phone (live, not windowed).
            ->assertJsonPath('missing_phone', 3)
            // Tab counts: all open (2+1+3=6), all orders (7 COD + 1 = 8), all COD (7).
            ->assertJsonPath('counts.abandoned', 6)
            ->assertJsonPath('counts.orders', 8)
            ->assertJsonPath('counts.cod', 7);
    }

    public function test_empty_shop_is_all_zeros(): void
    {
        $this->installedShop(['currency' => 'PKR']);

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('recovered_revenue_cents', 0)
            ->assertJsonPath('recovered_count', 0)
            ->assertJsonPath('recovery_rate', 0)
            ->assertJsonPath('cod_confirmation_rate', 0)
            ->assertJsonPath('cod_waiting', 0)
            ->assertJsonPath('missing_phone', 0)
            ->assertJsonPath('counts.abandoned', 0)
            ->assertJsonPath('counts.orders', 0)
            ->assertJsonPath('counts.cod', 0);
    }

    public function test_metrics_are_shop_scoped(): void
    {
        $this->installedShop(['currency' => 'PKR']);
        $other = Shop::factory()->create();
        Checkout::factory()->recovered()->create(['shop_id' => $other->id, 'wa_id' => '923000000009', 'total_cents' => 7777, 'recovered_at' => now()->subDay()]);
        Order::factory()->cod()->create(['shop_id' => $other->id, 'cod_status' => 'confirmed', 'processed_at' => now()->subDay()]);

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('recovered_revenue_cents', 0)
            ->assertJsonPath('counts.cod', 0);
    }

    public function test_recovered_revenue_counts_only_the_shop_currency(): void
    {
        $shop = $this->installedShop(['currency' => 'PKR']);
        $in = now()->subDay();

        // Shop-currency recovered cart — counts.
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'currency' => 'PKR', 'wa_id' => '923000000001', 'total_cents' => 1000, 'recovered_at' => $in]);
        // Null currency — treated as the shop's, counts.
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'currency' => null, 'wa_id' => '923000000002', 'total_cents' => 500, 'recovered_at' => $in]);
        // A presentment currency that isn't the shop's — excluded from the shop-
        // currency total (and the recovered count, so the two agree).
        Checkout::factory()->recovered()->create(['shop_id' => $shop->id, 'currency' => 'USD', 'wa_id' => '923000000003', 'total_cents' => 9999, 'recovered_at' => $in]);

        $this->metrics()
            ->assertOk()
            ->assertJsonPath('currency', 'PKR')
            ->assertJsonPath('recovered_revenue_cents', 1500)
            ->assertJsonPath('recovered_count', 2);
    }
}
