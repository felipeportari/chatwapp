<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Platform-side creation of a company together with its first admin user.
 */
class TenantProvisioner
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly UserInvitation $invitation,
    ) {}

    /**
     * @param  array{name: string, max_users?: int, max_instances?: int, timezone?: string}  $tenantData
     * @param  array{name: string, email: string}  $adminData
     */
    public function create(array $tenantData, array $adminData): Tenant
    {
        [$tenant, $admin] = DB::transaction(function () use ($tenantData, $adminData) {
            $tenant = Tenant::create($tenantData);

            $admin = $this->context->run($tenant->id, fn () => User::create([
                'name' => $adminData['name'],
                'email' => Str::lower($adminData['email']),
                'role' => UserRole::Admin,
                'password' => Str::password(40),
            ]));

            return [$tenant, $admin];
        });

        $this->context->run($tenant->id, fn () => $this->invitation->send($admin));

        return $tenant;
    }
}
