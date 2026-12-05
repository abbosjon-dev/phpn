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
            $t->boolean('is_admin')->default(false);
        });
        Schema::create('notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('text');
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('notes');
        Schema::dropIfExists('users');
    }
}
