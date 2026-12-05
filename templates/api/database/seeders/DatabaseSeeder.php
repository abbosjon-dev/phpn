<?php

namespace Database\Seeders;

use App\Models\Project;
use Phpn\Seeder;

/** phpn migrate --seed */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        fake()->seed(11);
        Project::factory()->count(6)->hasTasks(4)->create();
    }
}
