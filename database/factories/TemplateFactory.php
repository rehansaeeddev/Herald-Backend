<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\Template;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Template>
 */
class TemplateFactory extends Factory
{
    protected $model = Template::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => fake()->unique()->lexify('template_??????'),
            'category' => 'utility',
            'language' => 'en',
            'status' => 'approved',
            'body' => fake()->sentence(),
        ];
    }
}
