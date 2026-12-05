<?php

namespace Database\Seeders;

use App\Models\Room;
use Phpn\Seeder;

/** phpn migrate --seed: a few rooms with a welcome message */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['general', 'random', 'help'] as $name) {
            $room = Room::create(['name' => $name]);
            $room->messages()->create(['author' => 'bot', 'text' => "Welcome to #$name!"]);
        }
    }
}
