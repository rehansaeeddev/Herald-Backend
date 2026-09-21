<?php

namespace Tests\Feature\Commerce;

use App\Enums\TemplateStatus;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ScheduledSend;
use App\Models\Shop;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    /** An automation_send that already produced an outbound message of a given status. */
    private function automationSend(Shop $shop, Automation $automation, string $status): void
    {
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $conversation = Conversation::factory()->create(['shop_id' => $shop->id, 'contact_id' => $contact->id]);
        $message = Message::factory()->create([
            'shop_id' => $shop->id, 'conversation_id' => $conversation->id,
            'direction' => 'outbound', 'status' => $status,
        ]);
        $shop->scheduledSends()->create([
            'kind' => 'automation_send', 'is_marketing' => false,
            'automation_id' => $automation->id, 'contact_id' => $contact->id,
            'message_id' => $message->id, 'wa_id' => $contact->wa_id,
            'template_name' => 'order_thanks', 'language' => 'en_US', 'variables' => [],
            'run_at' => now()->subDay(), 'status' => 'sent',
            'dedupe_key' => "auto:{$automation->id}:{$contact->id}",
        ]);
    }

    /** A queued automation_send row (no message), at a given status/run time. */
    private function queuedAutomationSend(Shop $shop, Automation $automation, string $status, Carbon $runAt): ScheduledSend
    {
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);

        return $shop->scheduledSends()->create([
            'kind' => 'automation_send', 'is_marketing' => false,
            'automation_id' => $automation->id, 'contact_id' => $contact->id,
            'wa_id' => $contact->wa_id, 'template_name' => 'order_thanks',
            'language' => 'en_US', 'variables' => [],
            'run_at' => $runAt, 'status' => $status,
            'dedupe_key' => 'auto:'.$automation->id.':'.uniqid(),
        ]);
    }

    public function test_lists_automations_with_real_metrics(): void
    {
        $shop = $this->installedShop();
        $active = Automation::factory()->active()->create(['shop_id' => $shop->id]);
        Automation::factory()->create(['shop_id' => $shop->id]); // draft

        // Three real sends: one read, one delivered, one only sent.
        $this->automationSend($shop, $active, 'read');
        $this->automationSend($shop, $active, 'delivered');
        $this->automationSend($shop, $active, 'sent');

        $this->req('get', 'automations')
            ->assertOk()
            ->assertJsonPath('metrics.total_count', 2)
            ->assertJsonPath('metrics.active_count', 1)
            ->assertJsonPath('metrics.messages_sent', 3)   // sent + delivered + read
            ->assertJsonPath('metrics.read_rate', 50)      // read 1 / delivered 2
            ->assertJsonMissingPath('metrics.revenue_cents'); // no fake revenue
    }

    public function test_per_row_funnel_counters_are_computed(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->active()->create(['shop_id' => $shop->id]);
        $this->automationSend($shop, $automation, 'read');
        $this->automationSend($shop, $automation, 'delivered');

        $this->req('get', "automations/{$automation->id}")
            ->assertOk()
            ->assertJsonPath('sent_count', 2)
            ->assertJsonPath('delivered_count', 2)
            ->assertJsonPath('read_count', 1)
            ->assertJsonMissingPath('revenue_cents');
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

    public function test_trigger_can_be_switched_to_a_supported_one_but_not_an_unsupported_one(): void
    {
        $shop = $this->installedShop();
        // An automation stuck on an unsupported trigger must be fixable in the builder.
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'trigger' => 'back_in_stock']);

        $this->req('patch', "automations/{$automation->id}", ['trigger' => 'order_fulfilled'])
            ->assertOk()
            ->assertJsonPath('trigger', 'order_fulfilled')
            ->assertJsonPath('trigger_supported', true);

        // But it can never be re-pointed at another unsupported trigger.
        $this->req('patch', "automations/{$automation->id}", ['trigger' => 'tagged_vip'])
            ->assertStatus(422);
    }

    public function test_trigger_cannot_be_changed_while_active(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->active()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);

        // A live automation must be paused before its trigger changes — otherwise
        // sends already queued under the old trigger would still go out.
        $this->req('patch', "automations/{$automation->id}", ['trigger' => 'order_fulfilled'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'automation_active_trigger');
        $this->assertSame('order_placed', $automation->fresh()->trigger);

        // The same trigger (no change) is fine, and steps CAN be edited while live.
        $this->req('patch', "automations/{$automation->id}", [
            'trigger' => 'order_placed',
            'steps' => [['template_name' => 'order_thanks', 'delay_minutes' => 30]],
        ])->assertOk();
        $this->assertSame(1, $automation->steps()->count());
    }

    public function test_pausing_cancels_the_automations_pending_sends(): void
    {
        $shop = $this->installedShop();
        $this->approvedTemplate($shop, 'order_thanks');
        $automation = Automation::factory()->active()->create(['shop_id' => $shop->id, 'trigger' => 'order_placed']);
        $automation->steps()->create(['position' => 1, 'template_name' => 'order_thanks', 'delay_minutes' => 0]);

        // A delayed step already queued, plus one already sent (must be untouched).
        $pending = $this->queuedAutomationSend($shop, $automation, 'pending', now()->addDay());
        $sent = $this->queuedAutomationSend($shop, $automation, 'sent', now()->subDay());

        $this->req('post', "automations/{$automation->id}/pause")
            ->assertOk()
            ->assertJsonPath('status', 'paused');

        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('automation_paused', $pending->fresh()->last_error);
        // The send outcome resolves to a merchant-facing "Cancelled" label.
        $this->assertSame('Cancelled', __('errors.send.automation_paused.label'));
        $this->assertSame('sent', $sent->fresh()->status); // already-sent one untouched

        // Turning it back on does NOT revive the cancelled send.
        $this->req('post', "automations/{$automation->id}/activate")->assertOk();
        $this->assertSame('cancelled', $pending->fresh()->status);
    }

    public function test_store_rejects_an_unsupported_trigger(): void
    {
        $this->installedShop();

        // Known trigger, but one the backend can't fire — the API won't create it.
        $this->req('post', 'automations', ['name' => 'Restock ping', 'trigger' => 'back_in_stock'])
            ->assertStatus(422);
    }

    public function test_resource_flags_an_unsupported_trigger(): void
    {
        $shop = $this->installedShop();
        $automation = Automation::factory()->create(['shop_id' => $shop->id, 'trigger' => 'tagged_vip']);

        $this->req('get', "automations/{$automation->id}")
            ->assertOk()
            ->assertJsonPath('trigger_supported', false);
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
