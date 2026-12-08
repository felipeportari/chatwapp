<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

class DemoTenantsSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        foreach ($this->companies() as $company) {
            $tenant = Tenant::query()->firstOrCreate(['name' => $company['name']], [
                'max_users' => 10,
                'max_instances' => 2,
            ]);

            $context->run($tenant->id, function () use ($company) {
                $departments = collect($company['departments'])
                    ->mapWithKeys(fn (string $name) => [$name => Department::query()->firstOrCreate(['name' => $name])]);

                foreach ($company['users'] as [$name, $email, $role, $depts]) {
                    $user = User::query()->firstOrCreate(['email' => $email], [
                        'name' => $name,
                        'role' => $role,
                        'password' => 'password',
                    ]);
                    $user->departments()->sync($departments->only($depts)->pluck('id')->all());
                }
            });
        }
    }

    /**
     * @return list<array{name: string, departments: list<string>, users: list<array{0: string, 1: string, 2: UserRole, 3: list<string>}>}>
     */
    private function companies(): array
    {
        return [
            [
                'name' => 'Acme Materiais de Construção',
                'departments' => ['Comercial', 'Suporte', 'Financeiro'],
                'users' => [
                    ['Ana Admin', 'ana@acme.test', UserRole::Admin, ['Comercial', 'Suporte', 'Financeiro']],
                    ['Sérgio Supervisor', 'sergio@acme.test', UserRole::Supervisor, ['Comercial', 'Suporte']],
                    ['Carla Atendente', 'carla@acme.test', UserRole::Agent, ['Comercial']],
                    ['Diego Atendente', 'diego@acme.test', UserRole::Agent, ['Suporte']],
                ],
            ],
            [
                'name' => 'Bella Clínica Odontológica',
                'departments' => ['Agendamento', 'Pós-atendimento'],
                'users' => [
                    ['Beatriz Admin', 'beatriz@bella.test', UserRole::Admin, ['Agendamento', 'Pós-atendimento']],
                    ['Rafael Atendente', 'rafael@bella.test', UserRole::Agent, ['Agendamento']],
                ],
            ],
        ];
    }
}
