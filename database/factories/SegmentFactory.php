<?php

namespace Database\Factories;

use App\Models\Segment;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Segment>
 */
class SegmentFactory extends Factory
{
    protected $model = Segment::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'criteria' => ['min_orders' => 1],
            'is_system' => false,
            'cached_count' => 0,
        ];
    }
}
