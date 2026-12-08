<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Isolation', 'Unit');

/**
 * Run a callback as the given tenant (explicit context), like jobs do.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function asTenant(Tenant|int $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant instanceof Tenant ? $tenant->id : $tenant, $callback);
}

function makeUser(Tenant $tenant, UserRole $role = UserRole::Agent, array $attributes = []): User
{
    return asTenant($tenant, fn () => User::factory()->create(['role' => $role, ...$attributes]));
}
