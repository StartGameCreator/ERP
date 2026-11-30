<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => 'password', // o cast "hashed" aplica o hash
            'status' => 'active',
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    public function platformAdmin(): static
    {
        return $this->state(fn () => ['is_platform_admin' => true]);
    }

    /** Usuário de uma empresa (herda o revendedor da empresa). */
    public function forTenant(Tenant $tenant): static
    {
        return $this->state(fn () => ['tenant_id' => $tenant->id, 'reseller_id' => $tenant->reseller_id]);
    }

    /** Usuário do revendedor (sem empresa). */
    public function forReseller(Reseller $reseller): static
    {
        return $this->state(fn () => ['tenant_id' => null, 'reseller_id' => $reseller->id]);
    }
}
