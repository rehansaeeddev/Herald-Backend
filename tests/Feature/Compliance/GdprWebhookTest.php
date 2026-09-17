<?php

namespace Tests\Feature\Compliance;

use App\Models\Checkout;
use App\Models\Contact;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class GdprWebhookTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    private function contactWithHistory(Shop $shop, array $attributes = []): Contact
    {
        $contact = Contact::factory()->create(array_merge([
            'shop_id' => $shop->id, 'wa_id' => '923001234567',
            'email' => 'john@example.com', 'shopify_customer_id' => 'gid://shopify/Customer/191167',
        ], $attributes));

        $conversation = $shop->conversations()->create(['contact_id' => $contact->id, 'last_message_at' => now()]);
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'wa_message_id' => 'wamid.'.uniqid(),
            'direction' => 'inbound', 'type' => 'text', 'body' => 'secret message', 'status' => 'received', 'sent_at' => now(),
        ]);

        return $contact;
    }

    public function test_redact_by_shopify_customer_id_deletes_the_contact_and_cascades(): void
    {
        $shop = $this->installedShop();
        $contact = $this->contactWithHistory($shop);
        $conversationId = $contact->conversations()->value('id');

        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['id' => 191167]])
            ->assertStatus(200);

        $this->assertModelMissing($contact);
        $this->assertDatabaseMissing('conversations', ['id' => $conversationId]);
        $this->assertDatabaseMissing('messages', ['body' => 'secret message']);
    }

    public function test_redact_matches_by_phone_and_by_email(): void
    {
        $shop = $this->installedShop();

        $byPhone = $this->contactWithHistory($shop, ['wa_id' => '923001234567', 'email' => null, 'shopify_customer_id' => null]);
        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['phone' => '+92 300 1234567']])->assertStatus(200);
        $this->assertModelMissing($byPhone);

        $byEmail = $this->contactWithHistory($shop, ['wa_id' => '923009999999', 'email' => 'JOHN@example.com', 'shopify_customer_id' => null]);
        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['email' => 'john@example.com']])->assertStatus(200);
        $this->assertModelMissing($byEmail);   // case-insensitive
    }

    public function test_redact_with_no_usable_fields_deletes_nothing(): void
    {
        $shop = $this->installedShop();
        $contact = $this->contactWithHistory($shop);

        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['id' => null, 'email' => '', 'phone' => '']])
            ->assertStatus(200);

        $this->assertModelExists($contact);
    }

    public function test_redact_is_shop_scoped(): void
    {
        $shop = $this->installedShop();
        $otherShop = Shop::factory()->create();
        $otherContact = $this->contactWithHistory($otherShop, ['wa_id' => '923001234567']);

        // Same customer id, but on a different shop — must not be touched.
        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['id' => 191167]])->assertStatus(200);

        $this->assertModelExists($otherContact);
    }

    public function test_redact_audit_event_contains_ids_only(): void
    {
        $shop = $this->installedShop();
        $contact = $this->contactWithHistory($shop, ['name' => 'John Doe']);

        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['id' => 191167]])->assertStatus(200);

        $event = $shop->activityEvents()->latest('id')->first();
        $this->assertSame('gdpr_redact', $event->meta['type']);
        $this->assertContains($contact->id, $event->meta['contact_ids']);
        // No name, phone or email anywhere in the audit row.
        $haystack = $event->text.' '.json_encode($event->meta);
        $this->assertStringNotContainsString('John Doe', $haystack);
        $this->assertStringNotContainsString('923001234567', $haystack);
        $this->assertStringNotContainsString('john@example.com', $haystack);
    }

    public function test_redact_also_deletes_the_customers_checkouts_and_orders(): void
    {
        $shop = $this->installedShop();
        $this->contactWithHistory($shop);
        $checkout = Checkout::factory()->create(['shop_id' => $shop->id, 'shopify_customer_id' => '191167']);
        $order = Order::factory()->create(['shop_id' => $shop->id, 'shopify_customer_id' => '191167']);
        // Another customer's order must survive.
        $otherOrder = Order::factory()->create(['shop_id' => $shop->id, 'shopify_customer_id' => '999999']);

        $this->postWebhook('/webhooks/customers/redact', ['customer' => ['id' => 191167]])->assertStatus(200);

        $this->assertModelMissing($checkout);
        $this->assertModelMissing($order);
        $this->assertModelExists($otherOrder);

        $event = $shop->activityEvents()->latest('id')->first();
        $this->assertSame(1, $event->meta['checkouts']);
        $this->assertSame(1, $event->meta['orders']);
    }

    public function test_data_request_records_the_matched_contacts_without_deleting(): void
    {
        $shop = $this->installedShop();
        $contact = $this->contactWithHistory($shop);

        $this->postWebhook('/webhooks/customers/data_request', [
            'customer' => ['id' => 191167], 'data_request' => ['id' => 555],
        ])->assertStatus(200);

        $this->assertModelExists($contact);   // never deleted
        $event = $shop->activityEvents()->latest('id')->first();
        $this->assertSame('gdpr_data_request', $event->meta['type']);
        $this->assertContains($contact->id, $event->meta['contact_ids']);
    }

    public function test_shop_redact_deletes_the_shop(): void
    {
        $shop = $this->installedShop();
        $this->contactWithHistory($shop);

        $this->postWebhook('/webhooks/shop/redact', ['shop_domain' => $this->shopDomain])->assertStatus(200);

        $this->assertModelMissing($shop);
        $this->assertDatabaseCount('contacts', 0);   // cascaded
    }
}
