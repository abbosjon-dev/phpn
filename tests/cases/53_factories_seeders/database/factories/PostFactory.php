<?php

namespace Database\Factories;

use App\Models\Post;
use App\Models\User;
use Phpn\Factory;

class PostFactory extends Factory
{
    protected string $model = Post::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => $this->faker->sentence(3),
            'body' => fake()->paragraph(2),
            'published' => fake()->boolean(70),
            'status' => fn (array $a) => $a['published'] ? 'live' : 'draft',
        ];
    }

    public function published(): static
    {
        return $this->state(['published' => true]);
    }

    public function draft(): static
    {
        return $this->state(fn (array $a) => ['published' => false, 'title' => 'Draft: ' . $a['title']]);
    }
}
