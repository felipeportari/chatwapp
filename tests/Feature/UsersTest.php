<?php

use App\Enums\UserRole;
use App\Filament\App\Resources\Users\Pages\ManageUsers;
use App\Models\Department;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->tenant = Tenant::factory()->create(['max_users' => 2]);
    $this->admin = makeUser($this->tenant, UserRole::Admin);
});

test('admin creates a user with departments and the user gets an invitation', function () {
    Notification::fake();
    $dept = asTenant($this->tenant, fn () => Department::factory()->create());

    $this->actingAs($this->admin);

    Livewire::test(ManageUsers::class)
        ->callAction('create', ['name' => 'João', 'email' => 'joao@x.test', 'role' => UserRole::Agent->value, 'departments' => [$dept->id]])
        ->assertHasNoActionErrors();

    $user = User::where('email', 'joao@x.test')->sole();
    expect($user->tenant_id)->toBe($this->tenant->id)
        ->and($user->departmentIds())->toBe([$dept->id]);

    Notification::assertSentTo($user, SetPasswordNotification::class);
});

test('max_users is respected', function () {
    makeUser($this->tenant);
    $this->actingAs($this->admin);

    expect($this->admin->can('create', User::class))->toBeFalse();
    Livewire::test(ManageUsers::class)->assertActionHidden('create');
});

test('users log in by e-mail before any tenant exists', function () {
    $user = makeUser($this->tenant, attributes: ['email' => 'login@x.test']);

    Livewire::test(Login::class)
        ->fillForm(['email' => 'login@x.test', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(auth('web')->id())->toBe($user->id);
});

test('users of a suspended company cannot log in', function () {
    makeUser($this->tenant, attributes: ['email' => 'sus@x.test']);
    $this->tenant->update(['status' => 'suspended']);

    Livewire::test(Login::class)
        ->fillForm(['email' => 'sus@x.test', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);
});
