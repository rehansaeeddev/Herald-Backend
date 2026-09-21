<?php

namespace Tests\Feature\Settings;

use App\Enums\TemplateStatus;
use App\Models\Checkout;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * GET/PUT /settings — the messaging policy, plus proof that a saved setting
 * really flips the backend behaviour it claims.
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
            'access_token' => 'TOK',
        ], $overrides));
    }

    private function settings(): TestResponse
    {
        return $this->withToken($this->sessionToken())->getJson('/api/herald/settings');
    }

    /** @param  array<string, mixed>  $body */
    private function save(array $body): TestResponse
    {
        return $this->withToken($this->sessionToken())->putJson('/api/herald/settings', $body);
    }

    private function recover(int $checkoutId): TestResponse
    {
        return $this->withToken($this->sessionToken())
            ->postJson("/api/herald/checkouts/{$checkoutId}/recover", ['template' => 'cart_reminder', 'language' => 'en_US']);
    }

    public function test_show_returns_the_current_policy_when_connected(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop, ['allow_marketing' => false, 'require_opt_in' => false, 'quiet_hours' => '22:00-08:00']);

        $this->settings()
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('messaging.allow_utility', true)
            ->assertJsonPath('messaging.allow_marketing', false)
            ->assertJsonPath('messaging.require_opt_in', false)
            ->assertJsonPath('messaging.quiet_hours', '22:00-08:00');
    }

    public function test_show_returns_defaults_when_not_connected(): void
    {
        $this->installedShop();

        $this->settings()
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('messaging.allow_utility', true)
            ->assertJsonPath('messaging.allow_marketing', true)
            ->assertJsonPath('messaging.require_opt_in', true)
            ->assertJsonPath('messaging.quiet_hours', null);
    }

    public function test_save_persists_all_four_settings(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop);

        $this->save([
            'allow_utility' => false, 'allow_marketing' => false,
            'require_opt_in' => false, 'quiet_hours' => '21:00-07:00',
        ])
            ->assertOk()
            ->assertJsonPath('messaging.allow_utility', false)
            ->assertJsonPath('messaging.quiet_hours', '21:00-07:00');

        $connection->refresh();
        $this->assertFalse($connection->allow_utility);
        $this->assertFalse($connection->allow_marketing);
        $this->assertFalse($connection->require_opt_in);
        $this->assertSame('21:00-07:00', $connection->quiet_hours);
    }

    public function test_empty_quiet_hours_clears_it(): void
    {
        $shop = $this->installedShop();
        $connection = $this->connect($shop, ['quiet_hours' => '22:00-08:00']);

        $this->save(['allow_utility' => true, 'allow_marketing' => true, 'require_opt_in' => true, 'quiet_hours' => ''])
            ->assertOk()
            ->assertJsonPath('messaging.quiet_hours', null);

        $this->assertNull($connection->refresh()->quiet_hours);
    }

    public function test_save_rejects_a_malformed_quiet_hours(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save(['allow_utility' => true, 'allow_marketing' => true, 'require_opt_in' => true, 'quiet_hours' => '9pm to 7am'])
            ->assertStatus(422)
            ->assertJsonPath('errors.quiet_hours.0', __('errors.invalid_quiet_hours'));
    }

    public function test_save_rejects_a_non_boolean(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);

        $this->save(['allow_utility' => 'maybe', 'allow_marketing' => true, 'require_opt_in' => true, 'quiet_hours' => null])
            ->assertStatus(422);
    }

    public function test_save_requires_a_connection(): void
    {
        $this->installedShop();

        $this->save(['allow_utility' => true, 'allow_marketing' => true, 'require_opt_in' => true, 'quiet_hours' => null])
            ->assertStatus(409)
            ->assertJsonPath('code', 'not_connected');
    }

    // ---- behaviour proof: a saved setting flips the real gate ----------------

    public function test_disabling_utility_blocks_a_utility_send(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);
        Http::fake();

        // Turn utility off through the settings endpoint...
        $this->save(['allow_utility' => false, 'allow_marketing' => true, 'require_opt_in' => true, 'quiet_hours' => null])->assertOk();

        // ...and the same recovery send is now refused by the consent gate.
        $this->recover($checkout->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'category_disabled');
        Http::assertNothingSent();
    }

    public function test_dropping_opt_in_lets_utility_reach_a_non_subscribed_contact(): void
    {
        $shop = $this->installedShop();
        $this->connect($shop, ['require_opt_in' => true]);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923009999999', 'status' => 'open']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.OK']]])]);

        // With opt-in required, a fresh (non-subscribed) contact would be blocked;
        // turn it off through settings and the utility send goes through.
        $this->save(['allow_utility' => true, 'allow_marketing' => true, 'require_opt_in' => false, 'quiet_hours' => null])->assertOk();

        $this->recover($checkout->id)->assertCreated();
    }
}
