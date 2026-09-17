<?php

namespace Database\Factories;

use App\Models\ScheduledSend;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledSend>
 */
class ScheduledSendFactory extends Factory
{
    protected $model = ScheduledSend::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'kind' => 'campaign_send',
            'is_marketing' => true,
            'wa_id' => (string) fake()->unique()->numerify('9230#######'),
            'contact_name' => fake()->name(),
            'template_name' => 'seasonal_sale',
            'language' => 'en_US',
            'variables' => ['Olivia'],
            'run_at' => now(),
            'status' => 'pending',
            'attempts' => 0,
            'dedupe_key' => 'send:'.fake()->unique()->uuid(),
        ];
    }

    public function marketing(bool $marketing = true): static
    {
        return $this->state(fn (): array => ['is_marketing' => $marketing]);
    }
}
