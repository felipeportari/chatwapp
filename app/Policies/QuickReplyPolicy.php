<?php

namespace App\Policies;

use App\Models\QuickReply;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;

/**
 * Managed by admins and supervisors; every user of the company uses them.
 */
class QuickReplyPolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isSupervisor();
    }

    public function view(User $user, QuickReply $record): bool
    {
        return $this->sameTenant($user, $record) && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, QuickReply $record): bool
    {
        return $this->view($user, $record);
    }

    public function delete(User $user, QuickReply $record): bool
    {
        return $this->view($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
