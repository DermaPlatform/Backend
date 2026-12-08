<?php

namespace Database\Factories;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantMessage>
 */
class AssistantMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => AssistantConversation::factory(),
            'role' => AssistantMessage::ROLE_USER,
            'content' => fake()->sentence(),
        ];
    }

    public function fromAssistant(): static
    {
        return $this->state(fn (): array => ['role' => AssistantMessage::ROLE_ASSISTANT]);
    }
}
