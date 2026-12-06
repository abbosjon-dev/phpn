<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id');
            $t->string('title');
            $t->boolean('done')->default(false);
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('users');
    }
}
