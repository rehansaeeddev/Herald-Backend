<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Models\Checkout;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class CheckoutRecoverTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function connectShop(Shop $shop, bool $requireOptIn = false): void
    {
        // Set the country so Inbox::start doesn't lazily dispatch SyncShopDetails.
        $shop->update(['country_code' => 'PK']);
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN',
            'access_token' => 'TOK', 'require_opt_in' => $requireOptIn, 'allow_utility' => true,
        ]);
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'cart_reminder', 'language' => 'en_US',
            'category' => 'utility', 'status' => TemplateStatus::Approved,
        ]);
    }

    private function recover(int $checkoutId): TestResponse
    {
        return $this->withToken($this->sessionToken())
            ->postJson("/api/herald/checkouts/{$checkoutId}/recover", [
                'template' => 'cart_reminder', 'language' => 'en_US',
            ]);
    }

    public function test_recover_sends_a_template_and_marks_contacted(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.R']]])]);

        $this->recover($checkout->id)->assertCreated();

        $this->assertDatabaseHas('messages', ['shop_id' => $shop->id, 'direction' => 'outbound', 'wa_message_id' => 'wamid.R']);
        $this->assertNotNull($checkout->fresh()->contacted_at);
    }

    public function test_recover_cancels_pending_auto_recovery_for_the_checkout(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'checkout_id' => 'CHK9', 'wa_id' => '923001234567', 'status' => 'open']);
        $pending = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'status' => 'pending', 'dedupe_key' => 'auto:CHK9:3']);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.R']]])]);

        $this->recover($checkout->id)->assertCreated();

        $this->assertSame('cancelled', $pending->fresh()->status);
    }

    public function test_recover_respects_the_consent_gate(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop, requireOptIn: true); // utility now needs opt-in
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567', 'status' => 'open']);
        Http::fake();

        $this->recover($checkout->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_opted_in');

        Http::assertNothingSent();
    }

    public function test_recover_requires_a_phone(): void
    {
        $shop = $this->installedShop();
        $this->connectShop($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'wa_id' => null]);

        $this->recover($checkout->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_phone');
    }

    public function test_recover_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersCheckout = Checkout::factory()->create(['shop_id' => Shop::factory()->create()->id, 'wa_id' => '923001234567']);

        $this->recover($othersCheckout->id)->assertNotFound();
    }
}
