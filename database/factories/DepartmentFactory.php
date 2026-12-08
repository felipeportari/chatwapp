<?php

namespace Database\Factories;

use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Comercial', 'Suporte', 'Financeiro', 'Pós-venda', 'Logística', 'Cobrança', 'RH', 'Marketing']).' '.fake()->unique()->numberBetween(1, 99999),
        ];
    }
}
