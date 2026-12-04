<?php

namespace Database\Factories;

use App\Models\Post;
use Phpn\Factory;

class CommentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'body' => fake()->words(3, true),
            'commentable_type' => Post::class,
            'commentable_id' => 0,
        ];
    }
}
