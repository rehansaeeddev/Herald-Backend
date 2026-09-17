<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'order_id' => (string) fake()->unique()->numerify('##########'),
            'order_number' => '#'.fake()->unique()->numberBetween(1000, 9999),
            'customer_name' => fake()->name(),
            'phone' => fake()->e164PhoneNumber(),
            'wa_id' => (string) fake()->unique()->numerify('9230#######'),
            'email' => fake()->safeEmail(),
            'line_items' => [['title' => fake()->words(2, true), 'quantity' => fake()->numberBetween(1, 3)]],
            'total_cents' => fake()->numberBetween(1000, 500_000),
            'currency' => 'PKR',
            'financial_status' => 'paid',
            'fulfillment_status' => null,
            'is_cod' => false,
            'cod_status' => 'none',
            'processed_at' => now(),
        ];
    }

    public function cod(): static
    {
        return $this->state(fn (): array => [
            'is_cod' => true,
            'cod_status' => 'pending',
            'financial_status' => 'pending',
        ]);
    }
}
