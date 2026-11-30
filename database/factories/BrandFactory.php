<?php

namespace Database\Factories;

use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Reseller;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Brand> */
class BrandFactory extends Factory
{
    protected $model = Brand::class;

    public function definition(): array
    {
        return [
            'reseller_id' => Reseller::factory(),
            'display_name' => fake()->company(),
            'colors' => ['accent' => '#0F6CBD', 'accent_fg' => '#FFFFFF'],
            'default_theme' => 'system',
        ];
    }
}
