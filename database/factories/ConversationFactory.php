<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Models\Conversation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    protected $model = Conversation::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'status' => 'open',
            'unread' => fake()->boolean(20),
            'last_message_preview' => fake()->sentence(),
            'last_message_at' => now(),
        ];
    }

    /** Keep shop_id consistent with the contact's shop unless set explicitly. */
    public function configure(): static
    {
        return $this->afterMaking(function (Conversation $conversation) {
            $conversation->shop_id ??= $conversation->contact?->shop_id;
        });
    }
}
