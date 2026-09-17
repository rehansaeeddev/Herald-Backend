<?php

namespace Database\Factories;

use App\Models\ActivityEvent;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityEvent>
 */
class ActivityEventFactory extends Factory
{
    protected $model = ActivityEvent::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'category' => fake()->randomElement(['send', 'reply', 'template', 'webhook', 'system']),
            'tone' => 'info',
            'text' => fake()->sentence(),
        ];
    }
}
