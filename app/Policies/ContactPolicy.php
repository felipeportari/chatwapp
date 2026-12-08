<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;

/**
 * Contacts are a company-wide address book: every user of the company can view
 * and edit them; only admins delete.
 */
class ContactPolicy extends TenantAwarePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Contact $contact): bool
    {
        return $this->sameTenant($user, $contact);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Contact $contact): bool
    {
        return $this->sameTenant($user, $contact);
    }

    public function delete(User $user, Contact $contact): bool
    {
        return $this->sameTenant($user, $contact) && $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
