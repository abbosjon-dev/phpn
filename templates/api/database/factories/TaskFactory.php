<?php

namespace Database\Factories;

use App\Models\Project;
use Phpn\Factory;

/** Task::factory()->for($project)->count(3)->create() */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'title' => rtrim(fake()->sentence(4), '.'),
            'priority' => fake()->randomElement(['low', 'normal', 'normal', 'high']),
            'done' => fake()->boolean(30),
            'due' => fake()->optional(0.5)->date('Y-m-d'),
        ];
    }
}
