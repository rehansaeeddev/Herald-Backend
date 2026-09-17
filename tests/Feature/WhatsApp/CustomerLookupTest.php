<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\EnrichContact;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\CustomerLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class CustomerLookupTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    public function test_search_returns_only_customers_with_a_phone(): void
    {
        $this->installedShop();
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['customers' => ['edges' => [
            ['node' => ['id' => 'gid://shopify/Customer/1', 'firstName' => 'Ali', 'lastName' => 'Khan', 'phone' => '+923001234567', 'numberOfOrders' => '3']],
            ['node' => ['id' => 'gid://shopify/Customer/2', 'firstName' => 'No', 'lastName' => 'Phone', 'phone' => null, 'numberOfOrders' => '0']],
        ]]]])]);

        $this->withToken($this->sessionToken())
            ->getJson('/api/herald/customers/search?q=ali')
            ->assertOk()
            ->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.name', 'Ali Khan')
            ->assertJsonPath('customers.0.phone', '+923001234567')
            ->assertJsonPath('customers.0.orders_count', 3);
    }

    public function test_search_degrades_gracefully_without_protected_data(): void
    {
        $this->installedShop();
        Http::fake([$this->graphqlUrl() => Http::response(['errors' => [
            ['message' => 'This app is not approved to access the Customer object.'],
        ]])]);

        $response = $this->withToken($this->sessionToken())
            ->getJson('/api/herald/customers/search?q=ali')
            ->assertOk();

        $this->assertSame([], $response->json('customers'));
        $this->assertStringContainsString('Protected Customer Data', $response->json('error'));
    }

    public function test_enrich_contact_fills_details_from_shopify(): void
    {
        $shop = $this->installedShop();
        $contact = Contact::factory()->create([
            'shop_id' => $shop->id, 'wa_id' => '923001234567', 'name' => null, 'orders_count' => 0,
        ]);
        Http::fake([$this->graphqlUrl() => Http::response(['data' => ['customers' => ['edges' => [
            ['node' => ['id' => 'gid://shopify/Customer/5', 'firstName' => 'Ali', 'lastName' => 'Khan', 'numberOfOrders' => '4']],
        ]]]])]);

        (new EnrichContact($contact->id))->handle(app(CustomerLookup::class));

        $contact->refresh();
        $this->assertSame('Ali Khan', $contact->name);
        $this->assertSame('gid://shopify/Customer/5', $contact->shopify_customer_id);
        $this->assertSame(4, $contact->orders_count);
    }

    public function test_a_new_inbound_contact_dispatches_enrichment(): void
    {
        Queue::fake();
        $shop = Shop::factory()->create();
        WhatsappConnection::factory()->create(['shop_id' => $shop->id, 'status' => 'connected', 'phone_number_id' => 'PN']);

        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'PN'],
            'contacts' => [['profile' => ['name' => 'Ali'], 'wa_id' => '923001234567']],
            'messages' => [['from' => '923001234567', 'id' => 'wamid.NEW', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'hi']]],
        ]]]]]];

        (new ProcessWhatsAppWebhook($payload))->handle();

        Queue::assertPushed(EnrichContact::class);
    }
}
