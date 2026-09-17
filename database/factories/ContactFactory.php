<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    protected $model = Contact::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'wa_id' => (string) fake()->unique()->numerify('9230#######'),
            'name' => fake()->name(),
            'phone' => fake()->e164PhoneNumber(),
            'email' => fake()->safeEmail(),
            'consent_status' => fake()->randomElement(['subscribed', 'unsubscribed', 'none']),
            'orders_count' => fake()->numberBetween(0, 25),
            'total_spend_cents' => fake()->numberBetween(0, 500_000),
        ];
    }

    public function subscribed(): static
    {
        return $this->state(fn () => ['consent_status' => 'subscribed']);
    }

    public function unsubscribed(): static
    {
        return $this->state(fn () => ['consent_status' => 'unsubscribed']);
    }
}
