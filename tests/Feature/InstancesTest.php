<?php

use App\Enums\InstanceStatus;
use App\Enums\UserRole;
use App\Filament\App\Resources\Instances\Pages\ManageInstances;
use App\Jobs\SyncInstanceState;
use App\Livewire\InstanceQrCode;
use App\Models\Department;
use App\Models\Instance;
use App\Models\Tenant;
use App\Tenancy\CrossTenant;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->tenant = Tenant::factory()->create(['max_instances' => 1]);
    $this->admin = makeUser($this->tenant, UserRole::Admin);
    $this->dept = asTenant($this->tenant, fn () => Department::factory()->create());
    $this->actingAs($this->admin);
});

test('admin creates a connection: opaque name, own token, webhook registered with groups ignored', function () {
    fakeEvolution();

    Livewire::test(ManageInstances::class)
        ->callAction('create', ['label' => 'Vendas', 'department_id' => $this->dept->id])
        ->assertHasNoActionErrors();

    $instance = Instance::sole();

    expect($instance->label)->toBe('Vendas')
        ->and($instance->evolution_name)->toMatch('/^cw-[0-9a-z]{26}$/')
        ->and($instance->getRawOriginal('token'))->not->toBe($instance->token) // encrypted at rest
        ->and($instance->webhook_token_hash)->toBe(hash('sha256', $instance->webhook_token));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/instance/create') && $r['instanceName'] === $instance->evolution_name && $r['token'] === $instance->token);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/webhook/set/'.$instance->evolution_name)
        && $r['webhook']['url'] === 'http://app.test/webhooks/evolution/'.$instance->webhook_token);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/settings/set/') && $r['groupsIgnore'] === true);
});

test('max_instances is respected', function () {
    fakeEvolution();
    makeInstance($this->tenant, ['department_id' => $this->dept->id]);

    expect($this->admin->can('create', Instance::class))->toBeFalse();
    Livewire::test(ManageInstances::class)->assertActionHidden('create');
});

test('a gateway failure on creation leaves nothing behind', function () {
    Http::fake([
        'evolution.test/instance/create' => Http::response(['instance' => []]),
        'evolution.test/webhook/set/*' => Http::response('boom', 500),
        'evolution.test/instance/delete/*' => Http::response(['ok' => true]),
    ]);

    Livewire::test(ManageInstances::class)
        ->callAction('create', ['label' => 'Falha', 'department_id' => $this->dept->id]);

    expect(Instance::withTrashed()->count())->toBe(0);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/delete/'));
});

test('the QR modal fetches the QR code and polls until connected', function () {
    fakeEvolution();
    $instance = makeInstance($this->tenant, ['department_id' => $this->dept->id]);

    $component = Livewire::test(InstanceQrCode::class, ['instanceId' => $instance->id])
        ->assertSet('qrCode', 'data:image/png;base64,QR')
        ->assertSet('status', 'connecting');

    $instance->update(['status' => InstanceStatus::Connected]);

    $component->call('refreshQr')->assertSet('status', 'connected')->assertSet('qrCode', null)->assertSee('Conectado');
});

test('disconnect and delete call the gateway; delete keeps history (soft delete)', function () {
    fakeEvolution();
    $instance = makeInstance($this->tenant, ['department_id' => $this->dept->id], fn ($f) => $f->connected());

    Livewire::test(ManageInstances::class)->callTableAction('disconnect', $instance);
    expect($instance->fresh()->status)->toBe(InstanceStatus::Disconnected);
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/instance/logout/'.$instance->evolution_name));

    Livewire::test(ManageInstances::class)->callTableAction('delete', $instance);
    expect(Instance::find($instance->id))->toBeNull()
        ->and(Instance::withTrashed()->find($instance->id))->not->toBeNull();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/delete/'.$instance->evolution_name) && $r->header('apikey') === ['global-test-key']);
});

test('agents cannot manage connections', function () {
    $agent = makeUser($this->tenant, UserRole::Agent);
    $this->actingAs($agent)->get('/app/instances')->assertForbidden();
});

test('reconcile command queues one tenant-scoped sync per live instance across tenants', function () {
    Queue::fake();
    $other = Tenant::factory()->create();
    $a = makeInstance($this->tenant, ['department_id' => $this->dept->id]);
    $b = makeInstance($other);

    $this->artisan('instances:reconcile')->assertSuccessful();

    Queue::assertPushed(SyncInstanceState::class, 2);
    Queue::assertPushed(SyncInstanceState::class, fn ($job) => $job->tenantId === $this->tenant->id && $job->instanceId === $a->id);
    Queue::assertPushed(SyncInstanceState::class, fn ($job) => $job->tenantId === $other->id && $job->instanceId === $b->id);
});

test('sync job maps connectionState to the local status', function () {
    fakeEvolution(['evolution.test/instance/connectionState/*' => Http::response(['instance' => ['state' => 'open']])]);
    $instance = makeInstance($this->tenant, ['department_id' => $this->dept->id]);

    SyncInstanceState::dispatchSync($this->tenant->id, $instance->id);

    expect(CrossTenant::run(fn () => Instance::find($instance->id))->status)->toBe(InstanceStatus::Connected);
});

test('connection pages render for the admin', function () {
    fakeEvolution();
    makeInstance($this->tenant, ['department_id' => $this->dept->id], fn ($f) => $f->connected());

    $this->get('/app')->assertOk()->assertSee('ChatWapp');
    $this->get('/app/instances')->assertOk()->assertSee('Conexões');
    $this->get('/app/departments')->assertOk();
    $this->get('/app/users')->assertOk();
});
