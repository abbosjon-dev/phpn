<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateAuthorsTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('authors', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('email')->unique();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('authors');
    }
}
