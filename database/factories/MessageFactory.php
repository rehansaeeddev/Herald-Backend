<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    protected $model = Message::class;

    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'direction' => fake()->randomElement(['inbound', 'outbound']),
            'type' => 'text',
            'body' => fake()->sentence(),
            'status' => 'sent',
            'sent_at' => now(),
        ];
    }

    /** Keep shop_id consistent with the conversation's shop unless set explicitly. */
    public function configure(): static
    {
        return $this->afterMaking(function (Message $message) {
            $message->shop_id ??= $message->conversation?->shop_id;
        });
    }
}
