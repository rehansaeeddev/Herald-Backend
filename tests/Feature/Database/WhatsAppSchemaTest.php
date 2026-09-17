<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifies the Phase 2 (item 15) WhatsApp migrations: tables, the key columns,
 * the consent decision (consent_status kept, opt_in dropped), FK cascade on
 * shop delete, and the idempotency uniques on contacts + messages.
 */
class WhatsAppSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_six_tables_exist(): void
    {
        foreach ([
            'whatsapp_connections',
            'contacts',
            'conversations',
            'messages',
            'templates',
            'activity_events',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_contacts_keeps_consent_status_and_drops_opt_in(): void
    {
        $this->assertTrue(Schema::hasColumn('contacts', 'consent_status'));
        // opt_in was the redundant duplicate — it must NOT be a stored column.
        $this->assertFalse(Schema::hasColumn('contacts', 'opt_in'));
    }

    public function test_messages_have_event_and_row_timestamps(): void
    {
        $this->assertTrue(Schema::hasColumns('messages', [
            'sent_at', 'created_at', 'updated_at', 'wa_message_id', 'direction',
        ]));
    }

    public function test_deleting_a_shop_cascades_to_all_whatsapp_data(): void
    {
        $shopId = DB::table('shops')->insertGetId(['domain' => 'cascade-test.myshopify.com']);
        $contactId = DB::table('contacts')->insertGetId([
            'shop_id' => $shopId, 'wa_id' => '923001234456',
        ]);
        $conversationId = DB::table('conversations')->insertGetId([
            'shop_id' => $shopId, 'contact_id' => $contactId, 'last_message_at' => now(),
        ]);
        DB::table('messages')->insert([
            'shop_id' => $shopId, 'conversation_id' => $conversationId, 'direction' => 'inbound',
        ]);

        DB::table('shops')->where('id', $shopId)->delete();

        $this->assertSame(0, DB::table('contacts')->where('shop_id', $shopId)->count());
        $this->assertSame(0, DB::table('conversations')->where('shop_id', $shopId)->count());
        $this->assertSame(0, DB::table('messages')->where('shop_id', $shopId)->count());
    }

    public function test_duplicate_contact_wa_id_per_shop_is_rejected(): void
    {
        $shopId = DB::table('shops')->insertGetId(['domain' => 'dupe-contact.myshopify.com']);
        DB::table('contacts')->insert(['shop_id' => $shopId, 'wa_id' => '923001234456']);

        $this->expectException(QueryException::class);
        DB::table('contacts')->insert(['shop_id' => $shopId, 'wa_id' => '923001234456']);
    }

    public function test_duplicate_wa_message_id_per_shop_is_rejected(): void
    {
        [$shopId, $conversationId] = $this->seedConversation('dupe-wamid.myshopify.com');

        DB::table('messages')->insert([
            'shop_id' => $shopId, 'conversation_id' => $conversationId,
            'direction' => 'inbound', 'wa_message_id' => 'wamid.ABC',
        ]);

        $this->expectException(QueryException::class);
        DB::table('messages')->insert([
            'shop_id' => $shopId, 'conversation_id' => $conversationId,
            'direction' => 'inbound', 'wa_message_id' => 'wamid.ABC',
        ]);
    }

    public function test_multiple_null_wa_message_ids_are_allowed(): void
    {
        [$shopId, $conversationId] = $this->seedConversation('null-wamid.myshopify.com');

        DB::table('messages')->insert([
            ['shop_id' => $shopId, 'conversation_id' => $conversationId, 'direction' => 'outbound', 'wa_message_id' => null],
            ['shop_id' => $shopId, 'conversation_id' => $conversationId, 'direction' => 'outbound', 'wa_message_id' => null],
        ]);

        $this->assertSame(2, DB::table('messages')->where('shop_id', $shopId)->count());
    }

    /**
     * @return array{0:int,1:int} [shopId, conversationId]
     */
    private function seedConversation(string $domain): array
    {
        $shopId = DB::table('shops')->insertGetId(['domain' => $domain]);
        $contactId = DB::table('contacts')->insertGetId(['shop_id' => $shopId, 'wa_id' => '923001234456']);
        $conversationId = DB::table('conversations')->insertGetId([
            'shop_id' => $shopId, 'contact_id' => $contactId, 'last_message_at' => now(),
        ]);

        return [$shopId, $conversationId];
    }
}
