<?php

namespace Database\Factories;

use App\Models\Automation;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Automation>
 */
class AutomationFactory extends Factory
{
    protected $model = Automation::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'category' => 'recovery',
            'trigger' => 'cart_abandoned',
            'status' => 'draft',
            'config' => ['templateName' => 'cart_reminder_1', 'delayMinutes' => 60, 'language' => 'en_US'],
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['status' => 'active']);
    }
}
