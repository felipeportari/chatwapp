<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Defence in depth: on top of the global scope, every policy check confirms
 * the record's tenant_id matches the acting user's tenant.
 */
abstract class TenantAwarePolicy
{
    protected function sameTenant(User $user, Model $record): bool
    {
        return (int) $record->getAttribute('tenant_id') === (int) $user->tenant_id;
    }
}
