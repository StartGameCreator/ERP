<?php

namespace Database\Factories;

use App\Modules\MasterData\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Person> */
class PersonFactory extends Factory
{
    protected $model = Person::class;

    public function definition(): array
    {
        return ['kind' => 'individual', 'name' => fake()->name(), 'roles' => ['customer'], 'active' => true];
    }
}
