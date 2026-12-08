<?php

namespace Database\Seeders;

use App\Models\PlatformAdmin;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Platform admin + two demo companies. All passwords: "password".
     */
    public function run(): void
    {
        PlatformAdmin::query()->updateOrCreate(
            ['email' => 'admin@chatwapp.local'],
            ['name' => 'Admin da Plataforma', 'password' => 'password'],
        );

        $this->call(DemoTenantsSeeder::class);
    }
}
