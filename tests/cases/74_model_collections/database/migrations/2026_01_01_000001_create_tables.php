<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('countries', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('country_id')->nullable();
            $t->string('name');
            $t->string('password')->default('');
            $t->timestamps();
        });
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id');
            $t->string('title');
            $t->integer('views')->default(0);
            $t->boolean('published')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('post_id');
            $t->string('body');
            $t->boolean('approved')->default(true);
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('post_tag', function (Blueprint $t) {
            $t->foreignId('post_id');
            $t->foreignId('tag_id');
            $t->string('note')->nullable();
        });
    }

    public function down(Db $db): void
    {
        foreach (['post_tag', 'tags', 'comments', 'posts', 'users', 'countries'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
