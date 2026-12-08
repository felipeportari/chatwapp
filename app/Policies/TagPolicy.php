<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;

/**
 * Managed by admins and supervisors; every user of the company uses them.
 */
class TagPolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isSupervisor();
    }

    public function view(User $user, Tag $record): bool
    {
        return $this->sameTenant($user, $record) && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Tag $record): bool
    {
        return $this->view($user, $record);
    }

    public function delete(User $user, Tag $record): bool
    {
        return $this->view($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
