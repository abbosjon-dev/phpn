<?php

namespace Database\Factories;

use Phpn\Factory;

class ProfileFactory extends Factory
{
    public function definition(): array
    {
        return ['city' => fake()->city()];
    }
}
