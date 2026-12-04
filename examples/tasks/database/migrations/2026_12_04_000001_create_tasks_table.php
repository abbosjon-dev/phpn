<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

/** runs once, when the database is first opened (app or server) */
class CreateTasksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->string('title', 200)->default('');
            $t->boolean('done')->default(false);
            $t->timestamp('created')->useCurrent();
            $t->string('priority', 10)->default('normal');
            $t->string('due', 10)->default('');
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('tasks');
    }
}
