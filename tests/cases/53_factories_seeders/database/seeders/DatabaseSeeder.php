<?php

namespace Database\Seeders;

use App\Models\Post;
use Phpn\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([UserSeeder::class, 'TagSeeder']);
        $this->callSilent(PostSeeder::class);
        echo 'posts after seeding: ', Post::count(), "\n";
    }
}
