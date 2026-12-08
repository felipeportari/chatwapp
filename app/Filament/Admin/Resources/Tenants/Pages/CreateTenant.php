<?php

namespace App\Filament\Admin\Resources\Tenants\Pages;

use App\Filament\Admin\Resources\Tenants\TenantResource;
use App\Services\TenantProvisioner;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(TenantProvisioner::class)->create(
            [
                'name' => $data['name'],
                'max_users' => (int) $data['max_users'],
                'max_instances' => (int) $data['max_instances'],
                'timezone' => $data['timezone'],
            ],
            ['name' => $data['admin_name'], 'email' => $data['admin_email']],
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
