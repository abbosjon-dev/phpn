<?php

namespace Database\Factories;

use App\Models\Tag;
use Phpn\Factory;
use Phpn\Model;

/** named differently from its model: $model says which one */
class LabelFactory extends Factory
{
    protected string $model = Tag::class;

    public function definition(): array
    {
        return ['name' => fake()->unique()->word()];
    }

    public function configure(): static
    {
        return $this->afterMaking(fn (Model $t) => $t->name = strtolower($t->name))
            ->afterCreating(function (Model $t) {
                echo "  (tag created: {$t->name})\n";
            });
    }
}
