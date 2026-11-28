<?php

namespace Database\Factories;

use App\Modules\Billing\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Plan> */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    public function definition(): array
    {
        return [
            'reseller_id' => null,
            'name' => 'Plano '.fake()->word(),
            'status' => 'active',
            'trial_days' => 0,
            'limits' => null,
            'modules' => [],
        ];
    }

    /** Com preço mensal (centavos). */
    public function monthly(int $amountCents = 9900): static
    {
        return $this->afterCreating(fn (Plan $plan) => $plan->prices()->create(['cycle' => 'monthly', 'amount_cents' => $amountCents]));
    }
}
