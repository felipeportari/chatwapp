<?php

use App\Enums\UserRole;
use App\Filament\App\Resources\Departments\Pages\ManageDepartments;
use App\Filament\App\Resources\Users\Pages\ManageUsers;
use App\Models\Department;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CrossTenant;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->adminA = makeUser($this->tenantA, UserRole::Admin);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin);
    $this->agentA = makeUser($this->tenantA, UserRole::Agent);
    $this->deptA = asTenant($this->tenantA, fn () => Department::factory()->create());
    $this->deptB = asTenant($this->tenantB, fn () => Department::factory()->create());

    Filament::setCurrentPanel('app');
});

test('company B does not list company A departments or users', function () {
    $this->actingAs($this->adminB);

    Livewire::test(ManageDepartments::class)
        ->assertCanSeeTableRecords([$this->deptB])
        ->assertCanNotSeeTableRecords([$this->deptA]);

    Livewire::test(ManageUsers::class)
        ->assertCanSeeTableRecords([$this->adminB])
        ->assertCanNotSeeTableRecords([$this->adminA, $this->agentA]);
});

test('company B cannot open, edit or delete company A records through table actions', function () {
    $this->actingAs($this->adminB);

    $component = Livewire::test(ManageDepartments::class);

    expect(fn () => $component->callAction(TestAction::make(EditAction::class)->table($this->deptA), ['name' => 'hacked']))
        ->toThrow(Exception::class);
    expect(fn () => $component->callAction(TestAction::make(DeleteAction::class)->table($this->deptA)))
        ->toThrow(Exception::class);

    $users = Livewire::test(ManageUsers::class);
    expect(fn () => $users->callAction(TestAction::make(DeleteAction::class)->table($this->agentA)))
        ->toThrow(Exception::class);

    CrossTenant::run(function () {
        expect(Department::find($this->deptA->id)->name)->toBe($this->deptA->name);
        expect(User::find($this->agentA->id))->not->toBeNull();
    });
});

test('policies refuse records of another tenant even when loaded directly', function () {
    [$deptA, $agentA] = CrossTenant::run(fn () => [Department::find($this->deptA->id), User::find($this->agentA->id)]);

    foreach (['view', 'update', 'delete'] as $ability) {
        expect($this->adminB->can($ability, $deptA))->toBeFalse();
        expect($this->adminB->can($ability, $agentA))->toBeFalse();
        expect($this->adminA->can($ability, $deptA))->toBeTrue();
    }
});

test('scoped unique validation only considers the current tenant', function () {
    $this->actingAs($this->adminB);

    // Same name as A's department is fine for B.
    Livewire::test(ManageDepartments::class)
        ->callAction('create', ['name' => $this->deptA->name])
        ->assertHasNoActionErrors();

    // Duplicate inside B is refused.
    Livewire::test(ManageDepartments::class)
        ->callAction('create', ['name' => $this->deptB->name])
        ->assertHasActionErrors(['name']);
});

test('agents cannot reach admin resources', function () {
    $this->actingAs($this->agentA);

    $this->get('/app/users')->assertForbidden();
    $this->get('/app/departments')->assertForbidden();
});

test('tenant users cannot enter the platform panel', function () {
    $this->actingAs($this->adminA)->get('/admin')->assertRedirect('/admin/login');
});

test('platform admins cannot enter the tenant panel', function () {
    $platform = PlatformAdmin::factory()->create();
    $this->actingAs($platform, 'platform')->get('/app')->assertRedirect('/app/login');
});

test('a suspended company loses access to the panel', function () {
    $this->actingAs($this->adminA)->get('/app')->assertOk();

    $this->tenantA->update(['status' => 'suspended']);

    $this->actingAs($this->adminA->fresh())->get('/app')->assertForbidden();
    $this->get('/app/departments')->assertForbidden();
});
