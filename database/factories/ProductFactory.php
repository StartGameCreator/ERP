<?php

namespace Database\Factories;

use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'type' => 'product',
            'code' => fake()->unique()->bothify('P-####'),
            'name' => fake()->words(2, true),
            'unit_id' => fn (array $attrs) => Unit::withoutGlobalScopes()->where('tenant_id', $attrs['tenant_id'])->where('code', 'UN')->value('id'),
            'price_cents' => 1000,
        ];
    }
}
