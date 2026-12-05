<?php

namespace Database\Seeders;

use App\Models\Product;
use Phpn\Seeder;

/** demo data: phpn migrate --seed  |  phpn migrate:fresh --seed */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        fake()->seed(5);
        Product::factory()->count(28)->create();
    }
}
