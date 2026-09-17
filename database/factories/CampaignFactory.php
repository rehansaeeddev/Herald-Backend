<?php

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Campaign>
 */
class CampaignFactory extends Factory
{
    protected $model = Campaign::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'status' => 'draft',
            'template_name' => 'seasonal_sale',
        ];
    }

    public function scheduled(): static
    {
        return $this->state(fn (): array => [
            'status' => 'scheduled',
            'scheduled_at' => now()->addDay(),
        ]);
    }
}
