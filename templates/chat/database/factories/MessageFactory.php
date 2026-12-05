<?php

namespace Database\Factories;

use Phpn\Factory;

/** Message::factory()->count(5)->create(['room_id' => $room->id]) */
class MessageFactory extends Factory
{
    public function definition(): array
    {
        return ['author' => fake()->firstName(), 'text' => fake()->sentence(fake()->numberBetween(3, 12))];
    }
}
