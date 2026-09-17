<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ContactExportTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
    }

    public function test_export_returns_the_contact_with_conversations_and_messages(): void
    {
        $shop = $this->installedShop();
        $contact = Contact::factory()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);
        $conversation = $shop->conversations()->create(['contact_id' => $contact->id, 'last_message_at' => now()]);
        $shop->messages()->create([
            'conversation_id' => $conversation->id, 'wa_message_id' => 'wamid.exp',
            'direction' => 'inbound', 'type' => 'text', 'body' => 'hello there', 'status' => 'received', 'sent_at' => now(),
        ]);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/contacts/{$contact->id}/export")
            ->assertOk()
            ->assertJsonPath('contact.wa_id', '923001234567')
            ->assertJsonPath('conversations.0.messages.0.body', 'hello there');
    }

    public function test_export_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersContact = Contact::factory()->create(['shop_id' => Shop::factory()->create()->id]);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/contacts/{$othersContact->id}/export")
            ->assertNotFound();
    }
}
