<?php

use App\Enums\TenantStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Tenants\Pages\CreateTenant;
use App\Filament\Admin\Resources\Tenants\Pages\ListTenants;
use App\Jobs\Platform\PurgeTenant;
use App\Models\Department;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Tenancy\CrossTenant;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->platform = PlatformAdmin::factory()->create();
    $this->actingAs($this->platform, 'platform');
    Filament::setCurrentPanel('admin');
});

test('the platform admin lists companies', function () {
    $tenants = Tenant::factory()->count(2)->create();

    $this->get('/admin/tenants')->assertOk();

    CrossTenant::run(fn () => Livewire::test(ListTenants::class)->assertCanSeeTableRecords($tenants));
});

test('creating a company creates its first admin and e-mails a set-password link', function () {
    Notification::fake();

    CrossTenant::run(fn () => Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Padaria Pão Quente',
            'max_users' => 3,
            'max_instances' => 1,
            'timezone' => 'America/Manaus',
            'admin_name' => 'Maria',
            'admin_email' => 'Maria@Padaria.test',
        ])
        ->call('create')
        ->assertHasNoFormErrors());

    $tenant = Tenant::where('name', 'Padaria Pão Quente')->sole();
    $admin = asTenant($tenant, fn () => User::sole());

    expect($admin->email)->toBe('maria@padaria.test')
        ->and($admin->role)->toBe(UserRole::Admin)
        ->and($tenant->timezone)->toBe('America/Manaus');

    Notification::assertSentTo($admin, SetPasswordNotification::class);
});

test('e-mail must be unique across the platform', function () {
    $other = Tenant::factory()->create();
    makeUser($other, attributes: ['email' => 'dup@x.test']);

    CrossTenant::run(fn () => Livewire::test(CreateTenant::class)
        ->fillForm(['name' => 'X', 'max_users' => 1, 'max_instances' => 1, 'timezone' => 'UTC', 'admin_name' => 'A', 'admin_email' => 'dup@x.test'])
        ->call('create')
        ->assertHasFormErrors(['admin_email' => 'unique']));
});

test('suspend and reactivate', function () {
    $tenant = Tenant::factory()->create();

    CrossTenant::run(fn () => Livewire::test(ListTenants::class)->callTableAction('suspend', $tenant));
    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);

    CrossTenant::run(fn () => Livewire::test(ListTenants::class)->callTableAction('reactivate', $tenant));
    expect($tenant->fresh()->status)->toBe(TenantStatus::Active);
});

test('deleting a company suspends it and queues the purge', function () {
    Queue::fake();
    $tenant = Tenant::factory()->create(['name' => 'Apagar']);

    CrossTenant::run(fn () => Livewire::test(ListTenants::class)
        ->callTableAction('purge', $tenant, ['confirmation' => 'Apagar'])
        ->assertHasNoTableActionErrors());

    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);
    Queue::assertPushed(PurgeTenant::class, fn ($job) => $job->tenantId === $tenant->id);
});

test('the purge job removes all data and media of the company only', function () {
    Storage::fake('local');
    $keep = Tenant::factory()->create();
    $gone = Tenant::factory()->create();
    makeUser($keep);
    makeUser($gone);
    asTenant($gone, fn () => Department::factory()->create());
    Storage::disk('local')->put("tenants/{$gone->id}/media/a.jpg", 'x');
    Storage::disk('local')->put("tenants/{$keep->id}/media/b.jpg", 'x');

    app()->call([new PurgeTenant($gone->id), 'handle']);

    expect(Tenant::find($gone->id))->toBeNull();
    CrossTenant::run(function () use ($gone, $keep) {
        expect(User::where('tenant_id', $gone->id)->count())->toBe(0);
        expect(Department::where('tenant_id', $gone->id)->count())->toBe(0);
        expect(User::where('tenant_id', $keep->id)->count())->toBe(1);
    });
    Storage::disk('local')->assertMissing("tenants/{$gone->id}/media/a.jpg");
    Storage::disk('local')->assertExists("tenants/{$keep->id}/media/b.jpg");
});
