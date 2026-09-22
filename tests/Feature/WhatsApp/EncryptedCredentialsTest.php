<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guards that the two WhatsApp credentials — the Meta access token and the
 * two-step registration PIN — are encrypted at rest and never serialised. If
 * someone drops the `encrypted` cast or removes them from $hidden, this fails.
 */
class EncryptedCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_and_pin_are_encrypted_at_rest(): void
    {
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => Shop::factory()->create()->id,
            'status' => 'connected',
            'access_token' => 'PLAIN_TOKEN_VALUE',
            'registration_pin' => '135790',
        ]);

        // The raw column bytes must not be the plaintext.
        $raw = DB::table('whatsapp_connections')->where('id', $connection->id)->first();
        $this->assertNotSame('PLAIN_TOKEN_VALUE', $raw->access_token);
        $this->assertNotSame('135790', $raw->registration_pin);
        $this->assertStringNotContainsString('PLAIN_TOKEN_VALUE', (string) $raw->access_token);
        $this->assertStringNotContainsString('135790', (string) $raw->registration_pin);

        // The model still decrypts them transparently.
        $fresh = $connection->fresh();
        $this->assertSame('PLAIN_TOKEN_VALUE', $fresh->access_token);
        $this->assertSame('135790', $fresh->registration_pin);
    }

    public function test_serialisation_hides_the_secrets(): void
    {
        $connection = WhatsappConnection::factory()->create([
            'shop_id' => Shop::factory()->create()->id,
            'status' => 'connected',
            'access_token' => 'PLAIN_TOKEN_VALUE',
            'registration_pin' => '135790',
            'registration_pin_number_id' => 'PHONE_1',
        ]);

        $json = $connection->fresh()->toJson();

        $this->assertStringNotContainsString('PLAIN_TOKEN_VALUE', $json);
        $this->assertStringNotContainsString('135790', $json);

        $array = $connection->fresh()->toArray();
        $this->assertArrayNotHasKey('access_token', $array);
        $this->assertArrayNotHasKey('registration_pin', $array);
        $this->assertArrayNotHasKey('registration_pin_number_id', $array);
        // The safe derived flag is still exposed.
        $this->assertTrue($array['has_token']);
    }
}
