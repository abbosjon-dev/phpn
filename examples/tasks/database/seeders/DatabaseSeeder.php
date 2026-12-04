<?php

namespace Database\Seeders;

use App\Models\Task;
use Phpn\Seeder;

/** demo data: phpn db:seed  |  phpn migrate:fresh --seed */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Task::factory()->urgent()->create(['title' => 'Ship the release']);
        Task::factory()->count(3)->done()->create();
        Task::factory()->count(8)->create();
    }
}
