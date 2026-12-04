<?php

namespace Database\Factories;

use Phpn\Factory;

/** Task::factory()->count(5)->create();  Task::factory()->done()->make();  (tests and database/seeders) */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        $day = 86400;
        return [
            'title' => rtrim(fake()->sentence(fake()->numberBetween(2, 5)), '.'),
            'priority' => fake()->randomElement(['low', 'normal', 'normal', 'high']),
            'done' => fake()->boolean(30),
            'due' => fake()->boolean(60) ? gmdate('Y-m-d', fake()->numberBetween(time() - 7 * $day, time() + 21 * $day)) : '',
        ];
    }

    public function done(): static
    {
        return $this->state(['done' => true]);
    }

    public function urgent(): static
    {
        return $this->state(['priority' => 'high', 'done' => false, 'due' => gmdate('Y-m-d')]);
    }
}
