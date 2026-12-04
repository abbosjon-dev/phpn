<?php

namespace Database\Seeders;

use App\Models\User;
use Phpn\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin@example.com']);
        User::factory()->count(2)->create();
    }
}
