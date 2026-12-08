<?php

namespace Database\Factories;

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Instance;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context.
 *
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'contact_id' => fn () => Contact::factory()->create()->id,
            'instance_id' => fn () => Instance::factory()->create()->id,
            'department_id' => fn (array $attributes) => Instance::query()->find($attributes['instance_id'])->department_id,
            'status' => ConversationStatus::Pending,
            'protocol' => fn () => now()->year.Str::padLeft((string) fake()->unique()->numberBetween(1, 999999), 6, '0'),
            'last_message_at' => now(),
            'last_message_preview' => fake()->sentence(),
        ];
    }

    public function open(?int $userId = null): static
    {
        return $this->state(['status' => ConversationStatus::Open, 'user_id' => $userId]);
    }

    public function closed(): static
    {
        return $this->state(['status' => ConversationStatus::Closed, 'closed_at' => now()]);
    }
}
