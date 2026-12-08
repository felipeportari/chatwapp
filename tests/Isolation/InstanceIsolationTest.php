<?php

use App\Enums\UserRole;
use App\Filament\App\Resources\Instances\Pages\ManageInstances;
use App\Livewire\InstanceQrCode;
use App\Models\Instance;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Tenancy\CrossTenant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->instanceA = makeInstance($this->tenantA);
    $this->instanceB = makeInstance($this->tenantB);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin);
});

test('company B does not list or act on company A connections', function () {
    fakeEvolution();
    $this->actingAs($this->adminB);

    $page = Livewire::test(ManageInstances::class)
        ->assertCanSeeTableRecords([$this->instanceB])
        ->assertCanNotSeeTableRecords([$this->instanceA]);

    foreach (['disconnect', 'delete', 'restart'] as $action) {
        expect(fn () => $page->callAction(TestAction::make($action)->table($this->instanceA)))->toThrow(Exception::class);
    }

    expect(CrossTenant::run(fn () => Instance::find($this->instanceA->id)))->not->toBeNull();
});

test('company B cannot open company A QR code component', function () {
    fakeEvolution();
    $this->actingAs($this->adminB);

    Livewire::test(InstanceQrCode::class, ['instanceId' => $this->instanceA->id])->assertNotFound();
});

test('a webhook only writes into the tenant of its token', function () {
    $this->postJson('/webhooks/evolution/'.$this->instanceA->webhook_token, evolutionFixture('connection.update.open', $this->instanceA))->assertOk();

    expect(asTenant($this->tenantA, fn () => WebhookEvent::count()))->toBe(1)
        ->and(asTenant($this->tenantB, fn () => WebhookEvent::count()))->toBe(0)
        ->and(asTenant($this->tenantB, fn () => Instance::find($this->instanceB->id))->status->value)->toBe('disconnected');
});

test('gateway secrets are hidden from serialization', function () {
    $array = asTenant($this->tenantA, fn () => Instance::find($this->instanceA->id))->toArray();

    expect($array)->not->toHaveKeys(['token', 'webhook_token', 'webhook_token_hash', 'evolution_name']);
});
