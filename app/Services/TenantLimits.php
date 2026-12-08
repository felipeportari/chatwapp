<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;

class TenantLimits
{
    public function __construct(private readonly TenantContext $context) {}

    public function userCount(Tenant $tenant): int
    {
        return $this->context->run($tenant->id, fn () => User::query()->count());
    }

    public function canAddUser(Tenant $tenant): bool
    {
        return $this->userCount($tenant) < $tenant->max_users;
    }
}
