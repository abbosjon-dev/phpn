<?php

namespace Database\Seeders;

use App\Models\Post;
use App\Models\User;
use Phpn\Seeder;

class PostSeeder extends Seeder
{
    public function run(): void
    {
        foreach (User::all() as $user) {
            Post::factory()->count(2)->for($user)->create();
        }
    }
}
