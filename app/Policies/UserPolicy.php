<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;
use App\Services\TenantLimits;

class UserPolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, User $model): bool
    {
        return $this->sameTenant($user, $model) && $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() && app(TenantLimits::class)->canAddUser($user->tenant);
    }

    public function update(User $user, User $model): bool
    {
        return $this->sameTenant($user, $model) && $user->isAdmin();
    }

    public function delete(User $user, User $model): bool
    {
        return $this->sameTenant($user, $model) && $user->isAdmin() && $user->isNot($model);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
