<?php

namespace Database\Factories;

use App\Models\Post;
use Phpn\Factory;

/** Post::factory()->count(3)->create();  Post::factory()->draft()->create(); */
class PostFactory extends Factory
{
    public function definition(): array
    {
        $title = rtrim(fake()->sentence(fake()->numberBetween(3, 6)), '.');
        $paragraphs = [];
        foreach (fake()->paragraphs(3) as $p) {
            $paragraphs[] = $p;
        }
        return [
            'title' => $title,
            'slug' => fn (array $a) => Post::uniqueSlug($a['title']),
            'body' => $paragraphs[0] . "\n\n## " . rtrim(fake()->sentence(3), '.') . "\n\n" . $paragraphs[1]
                . "\n\n- **" . fake()->word() . '** ' . fake()->sentence(5) . "\n- " . fake()->sentence(6) . "\n\n" . $paragraphs[2],
            'published' => true,
            'published_at' => fake()->numberBetween(time() - 90 * 86400, time()),
        ];
    }

    public function draft(): static
    {
        return $this->state(['published' => false, 'published_at' => null]);
    }
}
