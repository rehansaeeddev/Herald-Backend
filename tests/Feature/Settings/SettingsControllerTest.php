<?php

namespace Tests\Feature\Settings;

use App\Enums\TemplateStatus;
use App\Models\Automation;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use App\Services\Commerce\AutomationScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET /settings (grouped) + PATCH /settings/{category}, plus proof that a saved
 * setting really changes the backend behaviour it claims.
 */
class SettingsControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    /** @param  array<string, mixed>  $overrides */
    private function connect(Shop $shop, array $overrides = []): WhatsappConnection
    {
        $shop->update(['country_code' => 'PK']);
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'cart_reminder', 'language' => 'en_US',
            'category' => 'utility', 'status' => TemplateStatus::Approved,
        ]);

        return WhatsappConnection::factory()->create(array_merge([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'access_token' => 'TOK', 'phone_number' => '+92 300 1112222', 'display_name' => 'Demo Store',
        ], $overrides));
    }

    private function settings(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/settings');
    }

    /** @param  array<string, mixed>  $body */
    private function save(string $category, array $body): TestResponse
    {
        return $this->withToken($this->sessionToken())->patchJson("/api/herald/settings/{$category}", $body);
    }

    private function recover(int $checkoutId): TestResponse
    {
        return $this->withToken($this->sessionToken())
            ->postJson("/api/herald/checkouts/{$checkoutId}/recover", ['template' => 'cart_reminder', 'language' => 'en_US']);
    }

    public function test_show_groups_every_category_when_connected(): void
    {
        $shop = $this->installedShop(['name' => 'Demo Store', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi']);
        $this->connect($shop, ['allow_marketing' => false, 'require_opt_in' => false, 'quiet_hours' => '22:00-08:00', 'send_expiry_hours' => 6]);

        $this->settings()
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('general.store_name', 'Demo Store')
            ->assertJsonPath('general.currency', 'PKR')
            ->assertJsonPath('general.timezone', 'Asia/Karachi')
            ->assertJsonPath('whatsapp.status', 'connected')
            ->assertJsonPath('whatsapp.display_name', 'Demo Store')
            ->assertJsonPath('sending.allow_utility', true)
            ->assertJsonPath('sending.allow_marketing', false)
            ->assertJsonPath('sending.quiet_hours', '22:00-08:00')
            ->assertJsonPath('sending.message_expiry_hours', 6)
            ->assertJsonPath('consent.require_opt_in', false);
    }

    public function test_show_returns_defaults_when_not_connected(): void
    {
        $this->installedShop();

        $this->settings()
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('whatsapp.status', null)
            ->assertJsonPath('sending.allow_utility', true)
            ->assertJsonPath('sending.quiet_hours', null)
            ->assertJsonPath('sending.message_expiry_hours', 24) // app default
            ->assertJsonPath('consent.require_opt_in', true);
    }

    public function test_patch_sending_persists_only_the_fields_sent(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop);

        $this->save('sending', ['allow_marketing' => false, 'quiet_hours' => '21:00-07:00', 'message_expiry_hours' => 6])
            ->assertOk()
            ->assertJsonPath('sending.allow_marketing', false)
            ->assertJsonPath('sending.quiet_hours', '21:00-07:00')
            ->assertJsonPath('sending.message_expiry_hours', 6);

        $connection->refresh();
        $this->assertFalse($connection->allow_marketing);
        $this->assertTrue($connection->allow_utility);           // not sent → untouched
        $this->assertSame('21:00-07:00', $connection->quiet_hours);
        $this->assertSame(6, $connection->send_expiry_hours);
    }

    public function test_patch_sending_clears_quiet_hours_with_empty_string(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop, ['quiet_hours' => '22:00-08:00']);

        $this->save('sending', ['quiet_hours' => ''])->assertOk()->assertJsonPath('sending.quiet_hours', null);
        $this->assertNull($connection->refresh()->quiet_hours);
    }

    public function test_patch_sending_rejects_bad_quiet_hours(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save('sending', ['quiet_hours' => 'evenings'])
            ->assertStatus(422)
            ->assertJsonPath('errors.quiet_hours.0', __('errors.invalid_quiet_hours'));
    }

    public function test_patch_sending_rejects_bad_expiry(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save('sending', ['message_expiry_hours' => 0])
            ->assertStatus(422)
            ->assertJsonPath('errors.message_expiry_hours.0', __('errors.invalid_expiry'));
        $this->save('sending', ['message_expiry_hours' => 999])->assertStatus(422);
    }

    public function test_patch_consent_persists(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop);

        $this->save('consent', ['require_opt_in' => false])->assertOk()->assertJsonPath('consent.require_opt_in', false);
        $this->assertFalse($connection->refresh()->require_opt_in);
    }

    public function test_show_includes_assistant_defaults_when_connected(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->settings()
            ->assertOk()
            ->assertJsonPath('assistant.mode', 'suggest') // configured shop keeps the Suggest button
            ->assertJsonPath('assistant.confidence', 'balanced')
            ->assertJsonPath('assistant.away', false)
            ->assertJsonPath('assistant.kill', false)
            ->assertJsonPath('assistant.daily_cap', 200)
            ->assertJsonPath('assistant.per_conversation_cap', 3);
    }

    public function test_patch_assistant_persists_settings(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop);

        $this->save('assistant', [
            'mode' => 'auto', 'away' => true, 'confidence' => 'confident',
            'holding_enabled' => true, 'holding_message' => 'We are closed; we open at 10am.',
            'greeting' => 'This is an automated assistant.', 'knowledge' => 'We ship in 3 days.',
            'daily_cap' => 50, 'per_conversation_cap' => 2, 'kill' => false,
        ])->assertOk()
            ->assertJsonPath('assistant.mode', 'auto')
            ->assertJsonPath('assistant.away', true)
            ->assertJsonPath('assistant.confidence', 'confident')
            ->assertJsonPath('assistant.holding_enabled', true)
            ->assertJsonPath('assistant.daily_cap', 50);

        $connection->refresh();
        $this->assertSame('auto', $connection->ai_mode);
        $this->assertSame('We ship in 3 days.', $connection->ai_knowledge);
        $this->assertSame(2, $connection->ai_per_conversation_cap);
    }

    public function test_patch_assistant_keeps_only_known_business_hours_days(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop);

        $this->save('assistant', ['business_hours' => [
            'mon' => ['open' => '09:00', 'close' => '18:00'],
            'notaday' => ['open' => '00:00', 'close' => '23:59'],
        ]])->assertOk();

        $this->assertSame(['mon' => ['open' => '09:00', 'close' => '18:00']], $connection->refresh()->ai_business_hours);
    }

    public function test_patch_assistant_rejects_bad_values(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save('assistant', ['mode' => 'sideways'])->assertStatus(422);
        $this->save('assistant', ['confidence' => 'reckless'])->assertStatus(422);
        $this->save('assistant', ['business_hours' => ['mon' => ['open' => '9am', 'close' => '18:00']]])->assertStatus(422);
    }

    public function test_patch_assistant_clears_text_with_empty_string(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop, ['ai_greeting' => 'old greeting']);

        $this->save('assistant', ['greeting' => ''])->assertOk()->assertJsonPath('assistant.greeting', null);
        $this->assertNull($connection->refresh()->ai_greeting);
    }

    public function test_patch_an_unknown_category_is_404(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save('general', ['store_name' => 'Nope'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'unknown_settings_category');
    }

    public function test_patch_requires_a_connection(): void
    {
        $this->installedShop();

        $this->save('sending', ['allow_utility' => false])
            ->assertStatus(409)
            ->assertJsonPath('code', 'not_connected');
    }

    // ---- behaviour proofs ---------------------------------------------------

    public function test_disabling_utility_blocks_a_utility_send(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);
        Http::fake();

        $this->save('sending', ['allow_utility' => false])->assertOk();

        $this->recover($checkout->id)->assertStatus(403)->assertJsonPath('code', 'category_disabled');
        Http::assertNothingSent();
    }

    public function test_dropping_opt_in_lets_utility_reach_a_non_subscribed_contact(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop, ['require_opt_in' => true]);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923009999999', 'status' => 'open']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.OK']]])]);

        $this->save('consent', ['require_opt_in' => false])->assertOk();

        $this->recover($checkout->id)->assertCreated();
    }

    public function test_message_expiry_sets_the_scheduled_send_ttl(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);
        $this->save('sending', ['message_expiry_hours' => 2])->assertOk();

        // A freshly-enqueued send now expires 2 hours after its run time, not 24.
        $automation = Automation::factory()->active()->create([
            'shop_id' => $shop->id, 'trigger' => 'order_placed', 'category' => 'transactional',
            'config' => ['templateName' => 'cart_reminder', 'delayMinutes' => 10, 'language' => 'en_US'],
        ]);
        $order = Order::factory()->create(['shop_id' => $shop->id, 'order_id' => 'ORD1', 'wa_id' => '923001234567']);

        app(AutomationScheduler::class)->fireOrderTriggers($shop->fresh(), $order, true, null);

        $send = $shop->scheduledSends()->sole();
        $this->assertTrue($send->expires_at->equalTo($send->run_at->copy()->addHours(2)));
    }
}
