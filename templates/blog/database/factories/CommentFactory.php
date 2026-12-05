<?php

namespace Database\Factories;

use Phpn\Factory;

class CommentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'author' => fake()->firstName(),
            'body' => fake()->sentence(fake()->numberBetween(6, 16)),
        ];
    }
}
