<?php

namespace Tests\Feature\Database;

use App\Models\ActivityEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Model behaviour for the Phase 2 (item 15) WhatsApp models: the computed
 * opt_in accessor, the subscribed scope, shop cascade via the relations, and
 * the connection's access_token encryption + hiding.
 */
class WhatsAppModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_opt_in_accessor_reflects_consent_status(): void
    {
        $subscribed = Contact::factory()->create(['consent_status' => 'subscribed']);
        $unsubscribed = Contact::factory()->create(['consent_status' => 'unsubscribed']);
        $none = Contact::factory()->create(['consent_status' => 'none']);

        $this->assertTrue($subscribed->opt_in);
        $this->assertFalse($unsubscribed->opt_in);
        $this->assertFalse($none->opt_in);

        // Derived value is exposed in array/JSON output (via $appends).
        $this->assertArrayHasKey('opt_in', $subscribed->toArray());
        $this->assertTrue($subscribed->toArray()['opt_in']);
        // ...but it is never persisted as a column.
        $this->assertFalse(Schema::hasColumn('contacts', 'opt_in'));
    }

    public function test_subscribed_scope_only_returns_subscribed_contacts(): void
    {
        $shop = Shop::factory()->create();
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'subscribed']);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'unsubscribed']);
        Contact::factory()->create(['shop_id' => $shop->id, 'consent_status' => 'none']);

        $this->assertSame(1, Contact::query()->subscribed()->count());
        // Composes with the shop relation too.
        $this->assertSame(1, $shop->contacts()->subscribed()->count());
    }

    public function test_deleting_a_shop_cascades_to_all_related_records(): void
    {
        $shop = Shop::factory()->create();
        $contact = Contact::factory()->create(['shop_id' => $shop->id]);
        $conversation = Conversation::factory()->create([
            'shop_id' => $shop->id, 'contact_id' => $contact->id,
        ]);
        Message::factory()->create(['shop_id' => $shop->id, 'conversation_id' => $conversation->id]);
        WhatsappConnection::factory()->create(['shop_id' => $shop->id]);
        Template::factory()->create(['shop_id' => $shop->id]);
        ActivityEvent::factory()->create(['shop_id' => $shop->id]);

        $shop->delete();

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('whatsapp_connections', 0);
        $this->assertDatabaseCount('templates', 0);
        $this->assertDatabaseCount('activity_events', 0);
    }

    public function test_connection_access_token_is_encrypted_at_rest_and_hidden(): void
    {
        $secret = 'super-secret-meta-token';
        $connection = WhatsappConnection::factory()->create(['access_token' => $secret]);

        // Transparent decryption in code.
        $this->assertSame($secret, $connection->fresh()->access_token);

        // The raw stored value is ciphertext, not the plaintext.
        $raw = DB::table('whatsapp_connections')->where('id', $connection->id)->value('access_token');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, (string) $raw);

        // Hidden from serialization.
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertStringNotContainsString($secret, $connection->toJson());
    }

    public function test_whatsapp_connection_column_and_index_changes(): void
    {
        // access_token replaced access_token_encrypted; webhook fields removed.
        $this->assertTrue(Schema::hasColumn('whatsapp_connections', 'access_token'));
        $this->assertFalse(Schema::hasColumn('whatsapp_connections', 'access_token_encrypted'));
        $this->assertFalse(Schema::hasColumn('whatsapp_connections', 'webhook_verify_token'));
        $this->assertFalse(Schema::hasColumn('whatsapp_connections', 'signature_verification'));

        // phone_number_id is unique — one WhatsApp number maps to one shop.
        WhatsappConnection::factory()->create(['phone_number_id' => '111222333']);

        $this->expectException(QueryException::class);
        WhatsappConnection::factory()->create(['phone_number_id' => '111222333']);
    }
}
