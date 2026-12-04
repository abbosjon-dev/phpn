<?php

namespace Database\Seeders;

use App\Models\Tag;
use Phpn\Seeder;

class TagSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['News', 'Tips'] as $name) {
            Tag::create(name: $name);
        }
    }
}
