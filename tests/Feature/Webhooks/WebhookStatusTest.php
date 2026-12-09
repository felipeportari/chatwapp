<?php

use App\Enums\InstanceStatus;
use App\Jobs\ProcessWebhookEvent;
use App\Models\Instance;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Services\Instances\InstanceManager;
use App\Tenancy\CrossTenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->instance = makeInstance($this->tenant);
});

test('unknown token answers 404 and stores nothing', function () {
    Queue::fake();

    postWebhook($this->instance, evolutionFixture('connection.update.open', $this->instance), str_repeat('a', 64))
        ->assertNotFound();

    expect(CrossTenant::run(fn () => WebhookEvent::count()))->toBe(0);
    Queue::assertNothingPushed();
});

test('payload instance name that does not match the token is rejected and nothing is stored', function () {
    Queue::fake();
    $other = makeInstance(Tenant::factory()->create());

    // Valid token of $this->instance, but payload claims to be $other.
    postWebhook($this->instance, evolutionFixture('connection.update.open', $other))->assertStatus(422);

    expect(CrossTenant::run(fn () => WebhookEvent::count()))->toBe(0);
});

test('raw event is stored without the apikey or the webhook token, normalized and queued', function () {
    Queue::fake();

    postWebhook($this->instance, evolutionFixture('connection.update.open', $this->instance, ['event' => 'CONNECTION_UPDATE']))->assertOk();

    $event = asTenant($this->tenant, fn () => WebhookEvent::sole());
    expect($event->event)->toBe('connection.update')
        ->and($event->instance_id)->toBe($this->instance->id)
        ->and($event->payload)->not->toHaveKey('apikey')
        ->and(json_encode($event->payload))->not->toContain('instance-token-must-never-be-stored')
        // Evolution echoes the webhook URL in `destination`, token included (seen on a paired number).
        ->and($event->payload)->not->toHaveKey('destination')
        ->and(json_encode($event->payload))->not->toContain($this->instance->webhook_token);

    Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->tenantId === $this->tenant->id && $job->webhookEventId === $event->id);
});

test('events stored before the fix lose the echoed webhook URL', function () {
    $event = asTenant($this->tenant, fn () => WebhookEvent::create([
        'instance_id' => $this->instance->id,
        'event' => 'connection.update',
        'payload' => ['event' => 'connection.update', 'destination' => 'http://app.test/webhooks/evolution/'.$this->instance->webhook_token],
    ]));

    (require database_path('migrations/2026_12_09_000100_strip_webhook_destination_from_stored_events.php'))->up();

    expect(asTenant($this->tenant, fn () => $event->fresh()->payload))->toBe(['event' => 'connection.update']);
});

test('qrcode.updated caches the QR per tenant and instance', function () {
    postWebhook($this->instance, evolutionFixture('qrcode.updated', $this->instance))->assertOk();

    expect(Cache::get("tenant:{$this->tenant->id}:instance:{$this->instance->id}:qr"))->toStartWith('data:image/png;base64,')
        ->and(CrossTenant::run(fn () => $this->instance->fresh())->status)->toBe(InstanceStatus::Connecting);
});

test('connection.update open marks connected with the paired number, close disconnects', function () {
    postWebhook($this->instance, evolutionFixture('connection.update.open', $this->instance))->assertOk();

    // On the first pairing Evolution does not know the account name yet: no profileName.
    $fresh = asTenant($this->tenant, fn () => Instance::find($this->instance->id));
    expect($fresh->status)->toBe(InstanceStatus::Connected)
        ->and($fresh->phone_number)->toBe('5511987654321')
        ->and($fresh->profile_name)->toBeNull();

    postWebhook($this->instance, evolutionFixture('connection.update.close', $this->instance))->assertOk();
    expect(asTenant($this->tenant, fn () => Instance::find($this->instance->id))->status)->toBe(InstanceStatus::Disconnected);

    // On a reconnection it may come, and is kept.
    $payload = evolutionFixture('connection.update.open', $this->instance);
    $payload['data']['profileName'] = 'Loja Exemplo';
    postWebhook($this->instance, $payload)->assertOk();

    expect(asTenant($this->tenant, fn () => Instance::find($this->instance->id))->profile_name)->toBe('Loja Exemplo');
});

test('a number already connected anywhere on the platform is refused and the new pairing is logged out', function () {
    fakeEvolution();
    $otherTenant = Tenant::factory()->create();
    makeInstance($otherTenant, [], fn ($f) => $f->connected('5511987654321'));

    postWebhook($this->instance, evolutionFixture('connection.update.open', $this->instance))->assertOk();

    $fresh = asTenant($this->tenant, fn () => Instance::find($this->instance->id));
    expect($fresh->status)->toBe(InstanceStatus::Disconnected)
        ->and($fresh->phone_number)->toBeNull()
        ->and($fresh->last_error)->toContain('já está conectado em outra conexão')
        ->and($fresh->last_error)->not->toContain($otherTenant->name);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/logout/'.$this->instance->evolution_name));
});

test('the same event processed twice is idempotent', function () {
    $payload = evolutionFixture('connection.update.open', $this->instance);

    postWebhook($this->instance, $payload)->assertOk();
    postWebhook($this->instance, $payload)->assertOk();

    expect(asTenant($this->tenant, fn () => Instance::find($this->instance->id))->status)->toBe(InstanceStatus::Connected)
        ->and(asTenant($this->tenant, fn () => WebhookEvent::whereNull('processed_at')->count()))->toBe(0);
});

test('jid to phone', function () {
    expect(InstanceManager::phoneFromJid('5511987654321:12@s.whatsapp.net'))->toBe('5511987654321');
});

test('old raw events are pruned after 14 days', function () {
    asTenant($this->tenant, function () {
        $old = WebhookEvent::create(['instance_id' => $this->instance->id, 'event' => 'x', 'payload' => []]);
        $old->forceFill(['created_at' => now()->subDays(15)])->save();
        WebhookEvent::create(['instance_id' => $this->instance->id, 'event' => 'y', 'payload' => []]);
    });

    $this->artisan('webhook-events:prune')->assertSuccessful();

    expect(asTenant($this->tenant, fn () => WebhookEvent::pluck('event')->all()))->toBe(['y']);
});
