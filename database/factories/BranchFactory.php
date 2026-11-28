<?php

namespace Database\Factories;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Branch> */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => 'Filial '.fake()->city(),
            'code' => fake()->unique()->bothify('F-####'),
            'is_headquarters' => false,
            'status' => 'active',
        ];
    }
}
