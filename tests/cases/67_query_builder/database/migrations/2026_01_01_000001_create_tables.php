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
            $t->string('name', 50);
            $t->string('email')->unique();
            $t->string('country', 2)->nullable();
            $t->boolean('vip')->default(false);
            $t->integer('score')->default(0);
            $t->json('meta')->nullable();
        });
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title', 100);
            $t->integer('views')->default(0);
            $t->boolean('published')->default(false);
            $t->decimal('price', 8, 2)->default(0);
            $t->json('tags')->nullable();
            $t->timestamps();
        });
        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
            $t->string('body');
        });
        Schema::create('stats', function (Blueprint $t) {
            $t->string('day', 10)->primary();
            $t->integer('hits')->default(0);
            $t->string('note')->nullable();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('stats');
        Schema::dropIfExists('comments');
        Schema::dropIfExists('posts');
        Schema::dropIfExists('users');
    }
}
