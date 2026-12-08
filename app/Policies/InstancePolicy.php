<?php

namespace App\Policies;

use App\Models\Instance;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;
use App\Services\Instances\InstanceManager;

class InstancePolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isSupervisor();
    }

    public function view(User $user, Instance $instance): bool
    {
        return $this->sameTenant($user, $instance) && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() && $user->tenant->isActive() && app(InstanceManager::class)->canCreate($user->tenant);
    }

    /** Connect, restart, disconnect, edit label/department. */
    public function update(User $user, Instance $instance): bool
    {
        return $this->sameTenant($user, $instance) && $user->isAdmin();
    }

    public function delete(User $user, Instance $instance): bool
    {
        return $this->update($user, $instance);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
