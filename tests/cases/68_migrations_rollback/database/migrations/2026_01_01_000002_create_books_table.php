<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateBooksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('books', function (Blueprint $t) {
            $t->id();
            $t->foreignId('author_id')->constrained()->cascadeOnDelete();
            $t->string('title', 50);
            $t->integer('pages')->default(0);
            $t->string('isbn', 20)->nullable()->index();
            $t->integer('rating')->default(0);
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('books');
    }
}
