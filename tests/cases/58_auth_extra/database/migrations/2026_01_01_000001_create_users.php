<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateUsers extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('email_verified_at')->nullable();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('users');
    }
}
