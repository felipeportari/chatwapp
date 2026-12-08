<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;

class DepartmentPolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isSupervisor();
    }

    public function view(User $user, Department $department): bool
    {
        return $this->sameTenant($user, $department) && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Department $department): bool
    {
        return $this->sameTenant($user, $department) && $user->isAdmin();
    }

    public function delete(User $user, Department $department): bool
    {
        return $this->update($user, $department);
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
