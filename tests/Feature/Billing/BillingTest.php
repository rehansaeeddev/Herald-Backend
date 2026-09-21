<?php

namespace Tests\Feature\Billing;

use App\Models\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * Billing — the Shopify Billing API flow. Shopify HTTP is always faked; no test
 * ever starts a real charge.
 */
class BillingTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    /** A single real-shaped plan, injected into config for the flow tests. */
    private function withPlan(): void
    {
        config(['herald.billing.plans' => [[
            'key' => 'growth', 'name' => 'Growth', 'amount' => 29.0, 'currency' => 'USD',
            'interval' => 'EVERY_30_DAYS', 'trial_days' => 0, 'conversation_limit' => 1000,
        ]]]);
    }

    private function billing(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/billing');
    }

    private function subscribe(string $plan): TestResponse
    {
        return $this->withToken($this->sessionToken())->postJson('/api/herald/billing/subscribe', ['plan' => $plan]);
    }

    public function test_show_reports_no_plans_by_default(): void
    {
        $this->installedShop();

        $this->billing()
            ->assertOk()
            ->assertJsonPath('plans', [])
            ->assertJsonPath('current.plan', null)
            ->assertJsonPath('current.status', null)
            ->assertJsonPath('test', true)
            ->assertJsonStructure(['usage' => ['conversations_this_month']]);
    }

    public function test_show_lists_configured_plans(): void
    {
        $this->installedShop();
        $this->withPlan();

        $this->billing()
            ->assertOk()
            ->assertJsonCount(1, 'plans')
            ->assertJsonPath('plans.0.key', 'growth');
    }

    public function test_subscribe_is_rejected_when_the_plan_is_not_offered(): void
    {
        $this->installedShop();

        $this->subscribe('growth')
            ->assertStatus(422)
            ->assertJsonPath('code', 'plan_unavailable');
    }

    public function test_subscribe_creates_a_pending_subscription(): void
    {
        $shop = $this->installedShop();
        $this->withPlan();
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['appSubscriptionCreate' => [
            'appSubscription' => ['id' => 'gid://shopify/AppSubscription/1', 'status' => 'PENDING'],
            'confirmationUrl' => 'https://herald-test.myshopify.com/admin/charges/confirm/1',
            'userErrors' => [],
        ]]])]);

        $this->subscribe('growth')
            ->assertOk()
            ->assertJsonPath('confirmation_url', 'https://herald-test.myshopify.com/admin/charges/confirm/1');

        $shop->refresh();
        $this->assertSame('growth', $shop->plan);
        $this->assertSame('pending', $shop->billing_status);
        $this->assertSame('gid://shopify/AppSubscription/1', $shop->subscription_id);
    }

    public function test_subscribe_surfaces_a_billing_failure(): void
    {
        $this->installedShop();
        $this->withPlan();
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['appSubscriptionCreate' => [
            'appSubscription' => null, 'confirmationUrl' => null,
            'userErrors' => [['field' => ['lineItems'], 'message' => 'is invalid']],
        ]]])]);

        $this->subscribe('growth')
            ->assertStatus(502)
            ->assertJsonPath('code', 'billing_failed');
    }

    public function test_show_promotes_a_pending_subscription_that_went_active(): void
    {
        $shop = $this->installedShop(['billing_status' => 'pending', 'plan' => 'growth', 'subscription_id' => 'gid://shopify/AppSubscription/1']);
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['node' => ['status' => 'ACTIVE']]])]);

        $this->billing()
            ->assertOk()
            ->assertJsonPath('current.status', 'active')
            ->assertJsonPath('current.plan', 'growth');

        $this->assertSame('active', $shop->refresh()->billing_status);
    }

    public function test_usage_counts_conversations_this_month(): void
    {
        $shop = $this->installedShop();
        Conversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()]);
        Conversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->startOfMonth()->subDay()]); // last month

        $this->billing()->assertOk()->assertJsonPath('usage.conversations_this_month', 1);
    }

    // ---- webhook -----------------------------------------------------------

    public function test_subscription_update_webhook_syncs_status(): void
    {
        $shop = $this->installedShop(['billing_status' => 'pending', 'plan' => 'growth', 'subscription_id' => 'gid://shopify/AppSubscription/1']);

        $this->postWebhook('/webhooks/app_subscriptions/update', [
            'app_subscription' => ['admin_graphql_api_id' => 'gid://shopify/AppSubscription/1', 'status' => 'CANCELLED', 'name' => 'Growth'],
        ])->assertStatus(200);

        $shop->refresh();
        $this->assertSame('cancelled', $shop->billing_status);
        $this->assertNull($shop->plan); // no live plan once it's not active
    }

    public function test_subscription_update_webhook_ignores_a_different_subscription(): void
    {
        $shop = $this->installedShop(['billing_status' => 'active', 'plan' => 'growth', 'subscription_id' => 'gid://shopify/AppSubscription/1']);

        $this->postWebhook('/webhooks/app_subscriptions/update', [
            'app_subscription' => ['admin_graphql_api_id' => 'gid://shopify/AppSubscription/999', 'status' => 'CANCELLED', 'name' => 'Growth'],
        ])->assertStatus(200);

        $shop->refresh();
        $this->assertSame('active', $shop->billing_status); // untouched
        $this->assertSame('growth', $shop->plan);
    }
}
