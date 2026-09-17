<?php

namespace Database\Factories;

use App\Models\Checkout;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Checkout>
 */
class CheckoutFactory extends Factory
{
    protected $model = Checkout::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'checkout_id' => (string) fake()->unique()->numerify('##########'),
            'customer_name' => fake()->name(),
            'phone' => fake()->e164PhoneNumber(),
            'wa_id' => (string) fake()->unique()->numerify('9230#######'),
            'email' => fake()->safeEmail(),
            'line_items' => [['title' => fake()->words(2, true), 'quantity' => fake()->numberBetween(1, 3)]],
            'total_cents' => fake()->numberBetween(1000, 500_000),
            'currency' => 'PKR',
            'abandoned_at' => now()->subHours(2),
            'status' => 'open',
        ];
    }

    public function recovered(): static
    {
        return $this->state(fn (): array => [
            'status' => 'recovered',
            'recovered_at' => now(),
            'recovered_order_id' => (string) fake()->numerify('##########'),
        ]);
    }
}
