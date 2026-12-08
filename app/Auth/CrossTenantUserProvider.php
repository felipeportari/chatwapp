<?php

namespace App\Auth;

use App\Tenancy\CrossTenant;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Login, "remember me" and password resets look a user up by e-mail or id
 * before any tenant exists, so these lookups go through the named bypass.
 * E-mails are unique across the platform, so the lookup is unambiguous.
 */
class CrossTenantUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        return CrossTenant::run(fn () => parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        return CrossTenant::run(fn () => parent::retrieveByToken($identifier, $token));
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
        CrossTenant::run(fn () => parent::updateRememberToken($user, $token));
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        return CrossTenant::run(fn () => parent::retrieveByCredentials($credentials));
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        CrossTenant::run(fn () => parent::rehashPasswordIfRequired($user, $credentials, $force));
    }
}
