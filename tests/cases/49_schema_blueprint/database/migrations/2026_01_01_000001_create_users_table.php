<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateUsersTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('email')->unique();
            $t->enum('role', ['admin', 'editor', 'reader'])->default('reader');
            $t->timestamps();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('users');
    }
}
