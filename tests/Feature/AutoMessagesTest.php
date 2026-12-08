<?php

use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Jobs\MarkConversationRead;
use App\Jobs\SendMessage;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\Setting;
use App\Models\Tenant;
use App\Services\Conversations\ConversationWorkflow;
use App\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([SendMessage::class, MarkConversationRead::class]);

    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->department = asTenant($this->tenant, fn () => Department::factory()->create());
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->department->id], fn ($f) => $f->connected('5511900000000'));
    $this->agent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    asTenant($this->tenant, fn () => $this->agent->departments()->attach($this->department->id));

    asTenant($this->tenant, fn () => Setting::current()->forceFill([
        'signature_enabled' => true,
        'business_hours' => array_replace_recursive(BusinessHours::defaults(), ['enabled' => true]),
        'greeting_enabled' => true,
        'greeting_message' => 'Olá, {{nome}}! Seu protocolo é {{protocolo}}.',
        'away_enabled' => true,
        'away_message' => 'Estamos fora do horário. Respondemos a partir das 8h.',
        'closing_enabled' => true,
        'closing_message' => 'Atendimento encerrado por {{atendente}}. Obrigado!',
    ])->save());

    // Monday, 7 December 2026.
    $this->openHour = CarbonImmutable::parse('2026-12-07 10:00', 'America/Sao_Paulo');
    $this->closedHour = CarbonImmutable::parse('2026-12-07 21:00', 'America/Sao_Paulo');
});

function customerWrites(object $test, string $id = '3EB0AUTO1', ?int $timestamp = null): void
{
    receive($test->instance, 'messages.upsert.text', [
        'data.key.id' => $id,
        'data.messageTimestamp' => $timestamp ?? now()->timestamp,
    ]);
}

function automatedMessages(Tenant $tenant): array
{
    return asTenant($tenant, fn () => Message::query()->where('automated', true)->orderBy('id')->pluck('body')->all());
}

test('a new conversation inside business hours gets the greeting once', function () {
    $this->travelTo($this->openHour);

    customerWrites($this, '3EB0AUTO1');
    customerWrites($this, '3EB0AUTO2');

    $conversation = asTenant($this->tenant, fn () => Conversation::query()->firstOrFail());
    expect(automatedMessages($this->tenant))->toBe(["Olá, Maria Cliente! Seu protocolo é {$conversation->protocol}."])
        ->and($conversation->greeting_sent_at)->not->toBeNull();

    $greeting = asTenant($this->tenant, fn () => Message::query()->where('automated', true)->first());
    expect($greeting->user_id)->toBeNull()
        ->and($greeting->body)->not->toContain('*Carla:*'); // no signature on automatic messages

    expect($conversation->first_response_at)->toBeNull() // not a human answer
        ->and($conversation->unread_count)->toBe(2);

    Queue::assertPushed(SendMessage::class, 1);
});

test('outside business hours a waiting conversation gets the away message instead, once', function () {
    $this->travelTo($this->closedHour);

    customerWrites($this, '3EB0AUTO1');
    customerWrites($this, '3EB0AUTO2');

    expect(automatedMessages($this->tenant))->toBe(['Estamos fora do horário. Respondemos a partir das 8h.']);
});

test('no away message while an agent is handling the conversation', function () {
    $this->travelTo($this->openHour);
    customerWrites($this, '3EB0AUTO1');

    $conversation = asTenant($this->tenant, fn () => Conversation::query()->firstOrFail());
    asTenant($this->tenant, fn () => $conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());

    $this->travelTo($this->closedHour);
    customerWrites($this, '3EB0AUTO2');

    expect(automatedMessages($this->tenant))->toHaveCount(1); // the greeting only
});

test('old messages catching up get no automatic reply', function () {
    $this->travelTo($this->openHour);

    customerWrites($this, '3EB0OLD', $this->openHour->subHour()->timestamp);

    expect(automatedMessages($this->tenant))->toBe([]);
});

test('disabled or empty automatic messages are not sent', function () {
    asTenant($this->tenant, fn () => Setting::current()->forceFill(['greeting_enabled' => false, 'away_message' => '  '])->save());

    $this->travelTo($this->openHour);
    customerWrites($this, '3EB0AUTO1');
    $this->travelTo($this->closedHour);
    customerWrites($this, '3EB0AUTO2');

    expect(automatedMessages($this->tenant))->toBe([]);
});

test('a suspended company sends no automatic messages', function () {
    $this->tenant->forceFill(['status' => 'suspended'])->save();
    $this->travelTo($this->openHour);

    customerWrites($this);

    expect(automatedMessages($this->tenant))->toBe([]);
});

test('finishing sends the closing message once, even after reopening', function () {
    $this->travelTo($this->openHour);
    asTenant($this->tenant, fn () => Setting::current()->forceFill(['greeting_enabled' => false])->save());
    customerWrites($this);

    $this->actingAs($this->agent);
    $workflow = app(ConversationWorkflow::class);
    $conversation = Conversation::query()->firstOrFail();

    $workflow->assume($conversation, $this->agent);
    $workflow->close($conversation->fresh(), $this->agent);
    $workflow->reopen($conversation->fresh(), $this->agent);
    $workflow->close($conversation->fresh(), $this->agent);

    expect(automatedMessages($this->tenant))->toBe(['Atendimento encerrado por Carla. Obrigado!'])
        ->and($conversation->fresh()->closing_sent_at)->not->toBeNull();
});

test('business hours follow the company timezone and the configured days', function () {
    $hours = BusinessHours::defaults();
    $hours['enabled'] = true;
    $tz = 'America/Sao_Paulo';
    $at = fn (string $local) => CarbonImmutable::parse($local, $tz)->utc();

    expect(BusinessHours::isOpen($hours, $tz, $at('2026-12-07 08:00')))->toBeTrue()   // Monday, opening minute
        ->and(BusinessHours::isOpen($hours, $tz, $at('2026-12-07 07:59')))->toBeFalse()
        ->and(BusinessHours::isOpen($hours, $tz, $at('2026-12-07 17:59')))->toBeTrue()
        ->and(BusinessHours::isOpen($hours, $tz, $at('2026-12-07 18:00')))->toBeFalse() // closing minute
        ->and(BusinessHours::isOpen($hours, $tz, $at('2026-12-12 10:00')))->toBeFalse() // Saturday
        ->and(BusinessHours::isOpen($hours, 'Asia/Tokyo', $at('2026-12-07 10:00')))->toBeFalse() // 22:00 in Tokyo
        ->and(BusinessHours::isOpen(null, $tz, $at('2026-12-12 03:00')))->toBeTrue()  // not configured: always open
        ->and(BusinessHours::isOpen(['enabled' => false], $tz, $at('2026-12-12 03:00')))->toBeTrue();
});
