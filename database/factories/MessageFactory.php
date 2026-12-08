<?php

namespace Database\Factories;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context.
 *
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => fn () => Conversation::factory()->create()->id,
            'contact_id' => fn (array $a) => Conversation::query()->find($a['conversation_id'])->contact_id,
            'instance_id' => fn (array $a) => Conversation::query()->find($a['conversation_id'])->instance_id,
            'direction' => MessageDirection::In,
            'type' => MessageType::Text,
            'body' => fake()->sentence(),
            'wa_message_id' => fn () => '3EB0'.Str::upper(Str::random(16)),
            'status' => MessageStatus::Delivered,
            'sent_at' => now(),
        ];
    }

    public function outbound(?int $userId = null): static
    {
        return $this->state(['direction' => MessageDirection::Out, 'user_id' => $userId, 'status' => MessageStatus::Sent]);
    }

    public function withMedia(string $path, string $mime = 'image/jpeg'): static
    {
        return $this->state([
            'type' => MessageType::Image,
            'media_status' => Message::MEDIA_READY,
            'media_path' => $path,
            'media_mime' => $mime,
            'media_name' => basename($path),
        ]);
    }
}
