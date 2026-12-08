<?php

namespace Database\Seeders;

use App\Models\PlatformAdmin;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Platform admin + two demo companies. All passwords: "password".
     * Never in production: there, create the admin with `php artisan platform:create-admin`.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Os dados de demonstração não são criados em produção. Use php artisan platform:create-admin.');

            return;
        }

        PlatformAdmin::query()->updateOrCreate(
            ['email' => 'admin@chatwapp.local'],
            ['name' => 'Admin da Plataforma', 'password' => 'password'],
        );

        $this->call(DemoTenantsSeeder::class);
    }
}
