<?php

namespace Database\Factories;

use App\Enums\InstanceStatus;
use App\Models\Department;
use App\Models\Instance;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context. Use ->withWebhookToken('...') to know the token.
 *
 * @extends Factory<Instance>
 */
class InstanceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'label' => 'WhatsApp '.fake()->word(),
            'status' => InstanceStatus::Disconnected,
            'department_id' => fn () => Department::factory()->create()->id,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Instance $instance) {
            $token = $instance->webhook_token ?? Str::random(64);
            $instance->forceFill([
                'evolution_name' => $instance->evolution_name ?? 'cw-'.Str::lower((string) Str::ulid()),
                'token' => $instance->token ?? Str::random(48),
                'webhook_token' => $token,
                'webhook_token_hash' => Instance::hashWebhookToken($token),
            ]);
        });
    }

    public function withWebhookToken(string $token): static
    {
        return $this->afterMaking(fn (Instance $instance) => $instance->forceFill([
            'webhook_token' => $token,
            'webhook_token_hash' => Instance::hashWebhookToken($token),
        ]));
    }

    public function connected(string $phone = '5511999990001'): static
    {
        return $this->state([
            'status' => InstanceStatus::Connected,
            'phone_number' => $phone,
            'wuid' => $phone.'@s.whatsapp.net',
            'connected_at' => now(),
        ]);
    }
}
