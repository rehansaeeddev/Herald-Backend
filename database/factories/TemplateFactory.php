<?php

namespace Database\Factories;

use App\Enums\TemplateStatus;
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
        $body = 'Hi {{first_name}}, thanks for shopping with us!';

        return [
            'shop_id' => Shop::factory(),
            'name' => fake()->unique()->lexify('template_??????'),
            'category' => 'utility',
            'language' => 'en_US',
            'status' => TemplateStatus::Approved,
            'body' => $body,
            'components' => [
                ['type' => 'BODY', 'text' => $body, 'example' => ['body_text' => [['Olivia']]]],
            ],
            'meta_template_id' => (string) fake()->unique()->numberBetween(100000, 999999),
        ];
    }

    /** A locally-authored draft: not on Meta yet. */
    public function draft(): static
    {
        return $this->state(fn (): array => [
            'status' => TemplateStatus::Draft,
            'meta_template_id' => null,
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => TemplateStatus::Rejected,
            'rejection_reason' => "Variables can't be at the start or end of the message.",
        ]);
    }
}
