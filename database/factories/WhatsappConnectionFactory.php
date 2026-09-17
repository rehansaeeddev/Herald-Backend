<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WhatsappConnection>
 */
class WhatsappConnectionFactory extends Factory
{
    protected $model = WhatsappConnection::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'status' => 'connected',
            'connected_via' => 'manual',
            'phone_number_id' => (string) fake()->unique()->numerify('###############'),
            'waba_id' => (string) fake()->numerify('###############'),
            'phone_number' => fake()->e164PhoneNumber(),
            'display_name' => fake()->company(),
            'access_token' => 'test-access-token',
            'token_expires_at' => now()->addDays(60),
        ];
    }
}
