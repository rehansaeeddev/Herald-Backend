<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Automation;
use App\Models\Campaign;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class TemplateWriteControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function connectedShop(string $waba = 'WABA1', array $testNumbers = []): Shop
    {
        $shop = $this->installedShop();
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected',
            'waba_id' => $waba, 'access_token' => 'TOK', 'test_numbers' => $testNumbers,
        ]);

        return $shop;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'promo', 'category' => 'marketing', 'language' => 'en_US',
            'body' => 'Hi {{first_name}}, welcome to our shop',
        ], $overrides);
    }

    public function test_store_saves_a_draft(): void
    {
        $shop = $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload())
            ->assertCreated()
            ->assertJsonPath('template.status', 'draft')
            ->assertJsonPath('template.is_draft', true);

        $this->assertDatabaseHas('templates', ['shop_id' => $shop->id, 'name' => 'promo', 'status' => 'draft']);
    }

    public function test_store_with_mode_submit_creates_on_meta(): void
    {
        $shop = $this->connectedShop();
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['id' => 'M9'])]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload(['mode' => 'submit']))
            ->assertCreated()
            ->assertJsonPath('template.status', 'in_review')
            ->assertJsonPath('template.meta_template_id', 'M9');
    }

    public function test_store_submit_rolls_back_the_draft_when_meta_rejects(): void
    {
        $this->connectedShop();
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['error' => [
            'message' => 'Invalid parameter', 'code' => 100,
        ]], 400)]);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload(['mode' => 'submit']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'template_write_failed');

        // No orphan draft — the name is free to retry.
        $this->assertDatabaseCount('templates', 0);
    }

    public function test_store_rejects_a_bad_name(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload(['name' => 'Promo Bad']))
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('name');
    }

    public function test_submit_rejects_a_body_that_starts_with_a_variable(): void
    {
        $this->connectedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload([
                'mode' => 'submit', 'body' => '{{first_name}}, welcome',
            ]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_body');
    }

    public function test_store_reports_a_duplicate_name(): void
    {
        $shop = $this->installedShop();
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/templates', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('code', 'name_taken');
    }

    public function test_update_edits_a_draft(): void
    {
        $shop = $this->installedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US']);

        $this->withToken($this->sessionToken())
            ->patchJson("/api/herald/templates/{$draft->id}", $this->payload(['body' => 'Hi {{first_name}}, updated copy']))
            ->assertOk()
            ->assertJsonPath('template.body', 'Hi {{first_name}}, updated copy');
    }

    public function test_update_refuses_a_synced_template(): void
    {
        $shop = $this->installedShop();
        $tpl = Template::factory()->create(['shop_id' => $shop->id, 'status' => TemplateStatus::Approved]);

        $this->withToken($this->sessionToken())
            ->patchJson("/api/herald/templates/{$tpl->id}", $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_a_draft');
    }

    public function test_destroy_deletes_a_draft(): void
    {
        $shop = $this->installedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id]);

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$draft->id}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertModelMissing($draft);
    }

    public function test_destroy_warns_when_another_shop_shares_the_template(): void
    {
        $shop = $this->connectedShop('SHARED');
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $other->id, 'status' => 'connected', 'waba_id' => 'SHARED']);
        $mine = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Template::factory()->create(['shop_id' => $other->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Http::fake();

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$mine->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'template_delete_confirm')
            ->assertJsonPath('warnings.0.code', 'template_shared')
            ->assertJsonPath('warnings.0.shops', [$other->domain]);

        $this->assertModelExists($mine);
    }

    public function test_destroy_with_confirm_deletes_a_shared_template(): void
    {
        $shop = $this->connectedShop('SHARED');
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $other->id, 'status' => 'connected', 'waba_id' => 'SHARED']);
        $mine = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Template::factory()->create(['shop_id' => $other->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['success' => true])]);

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$mine->id}?confirm=1")
            ->assertOk();

        $this->assertModelMissing($mine);
    }

    public function test_used_by_reports_referencing_automations_and_campaigns(): void
    {
        $shop = $this->connectedShop();
        Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Automation::factory()->create([
            'shop_id' => $shop->id, 'name' => 'Cart recovery', 'status' => 'active',
            'config' => ['templateName' => 'promo', 'language' => 'en_US'],
        ]);
        Campaign::factory()->create(['shop_id' => $shop->id, 'name' => 'Spring sale', 'template_name' => 'promo']);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/templates')
            ->assertOk()
            ->assertJsonPath('templates.0.used_by.automations', ['Cart recovery'])
            ->assertJsonPath('templates.0.used_by.campaigns', ['Spring sale']);
    }

    public function test_destroy_warns_when_the_template_is_in_use(): void
    {
        $shop = $this->connectedShop();
        $template = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Automation::factory()->create(['shop_id' => $shop->id, 'name' => 'Cart recovery', 'status' => 'active', 'config' => ['templateName' => 'promo']]);
        Http::fake(); // The guard fires before any Meta call.

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$template->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'template_delete_confirm')
            ->assertJsonPath('warnings.0.code', 'template_in_use')
            ->assertJsonPath('warnings.0.used_by.automations', ['Cart recovery']);

        $this->assertModelExists($template);
        Http::assertNothingSent();
    }

    public function test_destroy_returns_both_warnings_when_in_use_and_shared(): void
    {
        // A template that is BOTH used by this shop's automation AND shared with
        // another shop on the WABA must surface both reasons at once, so one
        // confirm=1 is honest — the merchant saw everything they're agreeing to.
        $shop = $this->connectedShop('SHARED');
        $other = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $other->id, 'status' => 'connected', 'waba_id' => 'SHARED']);
        $template = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Template::factory()->create(['shop_id' => $other->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Automation::factory()->create(['shop_id' => $shop->id, 'name' => 'Cart recovery', 'status' => 'active', 'config' => ['templateName' => 'promo']]);
        Http::fake();

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$template->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'template_delete_confirm')
            ->assertJsonPath('warnings.0.code', 'template_in_use')
            ->assertJsonPath('warnings.0.used_by.automations', ['Cart recovery'])
            ->assertJsonPath('warnings.1.code', 'template_shared')
            ->assertJsonPath('warnings.1.shops', [$other->domain]);

        $this->assertModelExists($template);
        Http::assertNothingSent();
    }

    public function test_confirmed_delete_detaches_references_and_logs(): void
    {
        $shop = $this->connectedShop();
        $template = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'status' => 'active', 'config' => ['templateName' => 'promo']]);
        $send = ScheduledSend::factory()->create(['shop_id' => $shop->id, 'template_name' => 'promo', 'status' => 'pending']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['success' => true])]);

        $this->withToken($this->sessionToken())
            ->deleteJson("/api/herald/templates/{$template->id}?confirm=1")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertModelMissing($template);
        // References detached, not left as a time bomb.
        $this->assertDatabaseHas('automations', ['id' => $automation->id, 'status' => 'paused']);
        $this->assertDatabaseHas('scheduled_sends', ['id' => $send->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('activity_events', ['shop_id' => $shop->id, 'category' => 'template', 'tone' => 'attention']);
    }

    public function test_test_send_delivers_an_approved_template(): void
    {
        $shop = $this->connectedShop('WABA1', ['923001234567']);
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/templates/{$tpl->id}/test-send", ['to' => '+923001234567', 'body' => ['1' => 'Ali']])
            ->assertOk()
            ->assertJsonPath('wamid', 'wamid.SENT');
    }

    public function test_test_send_rejects_a_number_not_saved_as_a_test_number(): void
    {
        $shop = $this->connectedShop('WABA1', ['923009999999']);
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);
        Http::fake();

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/templates/{$tpl->id}/test-send", ['to' => '+923001234567', 'body' => ['1' => 'Ali']])
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_a_test_number');
    }

    public function test_test_numbers_can_be_saved_and_gate_test_sends(): void
    {
        $this->connectedShop();

        // Save a test number (normalised to E.164 digits).
        $this->withToken($this->sessionToken())
            ->putJson('/api/herald/whatsapp/test-numbers', ['numbers' => ['+92 300 1234567']])
            ->assertOk()
            ->assertJsonPath('test_numbers', ['923001234567']);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/whatsapp/test-numbers')
            ->assertOk()
            ->assertJsonPath('test_numbers', ['923001234567']);
    }

    public function test_saving_an_invalid_test_number_is_rejected(): void
    {
        $this->connectedShop();

        $this->withToken($this->sessionToken())
            ->putJson('/api/herald/whatsapp/test-numbers', ['numbers' => ['not-a-number']])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_phone');
    }

    public function test_test_send_refuses_an_unapproved_template(): void
    {
        $shop = $this->connectedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id]);
        Http::fake();

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/templates/{$draft->id}/test-send", ['to' => '+923001234567'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'template_not_approved');
    }

    public function test_test_send_reports_incomplete_params(): void
    {
        $shop = $this->connectedShop();
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);
        Http::fake();

        $this->withToken($this->sessionToken())
            ->postJson("/api/herald/templates/{$tpl->id}/test-send", ['to' => '+923001234567'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'params_incomplete');
    }
}
