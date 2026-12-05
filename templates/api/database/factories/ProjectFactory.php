<?php

namespace Database\Factories;

use Phpn\Factory;

class ProjectFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => ucfirst(fake()->words(2, true)), 'description' => fake()->sentence(8), 'archived' => fake()->boolean(20)];
    }
}
