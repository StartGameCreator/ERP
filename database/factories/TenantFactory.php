<?php

namespace Database\Factories;

use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Tenant> */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'reseller_id' => Reseller::factory(),
            'legal_name' => fake()->company().' LTDA',
            'trade_name' => fake()->company(),
            'tax_id' => fake()->unique()->numerify('##############'),
            'status' => 'active',
            'timezone' => 'America/Sao_Paulo',
        ];
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => 'suspended']);
    }
}
