<?php

namespace Database\Factories;

use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Domain> */
class DomainFactory extends Factory
{
    protected $model = Domain::class;

    public function definition(): array
    {
        return [
            'reseller_id' => Reseller::factory(),
            'hostname' => fake()->unique()->domainWord().'.example.com',
            'is_primary' => false,
            'verified_at' => now(),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['verified_at' => null]);
    }
}
