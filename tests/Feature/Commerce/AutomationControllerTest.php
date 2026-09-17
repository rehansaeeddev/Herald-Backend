<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Models\Automation;
use App\Models\Shop;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class AutomationControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function req(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withToken($this->sessionToken())->json($method, "/api/herald/{$uri}", $body);
    }

    private function approvedTemplate(Shop $shop, string $name = 'order_thanks'): void
    {
        Template::factory()->create([
            'shop_id' => $shop->id, 'name' => $name, 'language' => 'en_US',
            'category' => 'utility', 'status' => TemplateStatus::Approved,
        ]);
    }

    public function test_lists_automations_with_metrics(): void
    {
        $shop = $this->installedShop();
        Automation::factory()->active()->create(['shop_id' => $shop->id, 'sends_count' => 5, 'revenue_cents' => 1000]);
        Automation::factory()->create(['shop_id' => $shop->id]); // draft

        $this->req('get', 'automations')
            ->assertOk()
            ->assertJsonPath('metrics.total_count', 2)
            ->assertJsonPath('metrics.active_count', 1)
            ->assertJsonPath('metrics.messages_sent', 5)
            ->assertJsonPath('metrics.revenue_cents', 1000);
    }

    public function test_creates_a_draft_with_steps(): void
    {
        $shop = $this->installedShop();

        $this->req('post', 'automations', [
            'name' => 'Thank you',
            'trigger' => 'order_placed',
            'category' => 'transactional',
            'steps' => [
                ['template_name' => 'order_thanks', 'delay_minutes' => 0],
                ['template_name' => 'review_request', 'delay_minutes' => 1440],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('steps.0.position', 1)
            ->assertJsonPath('steps.1.position', 2);

        $this->assertDatabaseHas('automations', ['shop_id' => $shop->id, 'name' => 'Thank you', 'status' => 'draft']);
        $this->assertSame(2, Automation::first()->steps()->count());
    }

    public function test_rejects_an_unknown_trigger(): void
    {
        $this->installedShop();

        $this->req('post', 'automations', ['name' => 'x', 'trigger' => 'nonsense'])
            ->assertStatus(422);
    }

    public function test_updates_fields_and_replaces_steps(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);
        $automation->steps()->create(['position' => 1, 'template_name' => 'old', 'delay_minutes' => 0]);

        $this->req('patch', "automations/{$automation->id}", [
            'name' => 'Renamed',
            'steps' => [['template_name' => 'new_a', 'delay_minutes' => 10]],
        ])
            ->assertOk()
            ->assertJsonPath('name', 'Renamed')
            ->assertJsonPath('steps.0.template_name', 'new_a');

        $this->assertSame(1, $automation->steps()->count());
        $this->assertDatabaseMissing('automation_steps', ['automation_id' => $automation->id, 'template_name' => 'old']);
    }

    public function test_trigger_cannot_be_changed_on_update(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);

        $this->req('patch', "automations/{$automation->id}", ['trigger' => 'order_fulfilled'])
            ->assertStatus(422);
    }

    public function test_activate_rejects_an_unconfigured_automation(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed', 'config' => []]);

        $this->req('post', "automations/{$automation->id}/activate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_configured');
    }

    public function test_activate_rejects_an_unsupported_trigger(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create([
            'shop_id' => $shop->id, 'trigger' => 'back_in_stock',
            'config' => ['templateName' => 'order_thanks', 'language' => 'en_US'],
        ]);

        $this->req('post', "automations/{$automation->id}/activate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'trigger_not_supported');
    }

    public function test_activate_requires_an_approved_template(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create([
            'shop_id' => $shop->id, 'trigger' => 'order_placed',
            'config' => ['templateName' => 'order_thanks', 'language' => 'en_US'],
        ]);
        // No approved template row for order_thanks.

        $this->req('post', "automations/{$automation->id}/activate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'template_not_approved');
    }

    public function test_activate_succeeds_with_an_approved_template(): void
    {
        $shop = $this->installedShop();
        $this->approvedTemplate($shop, 'order_thanks');
        $automation = Automation::factory()->create([
            'shop_id' => $shop->id, 'trigger' => 'order_placed',
            'config' => ['templateName' => 'order_thanks', 'language' => 'en_US'],
        ]);

        $this->req('post', "automations/{$automation->id}/activate")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->assertSame('active', $automation->fresh()->status);
    }

    public function test_pause_turns_it_off(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->active()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);

        $this->req('post', "automations/{$automation->id}/pause")
            ->assertOk()
            ->assertJsonPath('status', 'paused');
    }

    public function test_delete_removes_the_automation_and_its_steps(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create(['shop_id' => $shop->id]);
        $automation->steps()->create(['position' => 1, 'template_name' => 'x', 'delay_minutes' => 0]);

        $this->req('delete', "automations/{$automation->id}")->assertNoContent();

        $this->assertDatabaseMissing('automations', ['id' => $automation->id]);
        $this->assertDatabaseMissing('automation_steps', ['automation_id' => $automation->id]);
    }

    public function test_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersAutomation = Automation::factory()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->req('get', "automations/{$othersAutomation->id}")->assertNotFound();
    }
}
