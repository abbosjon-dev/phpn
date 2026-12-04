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
            $t->boolean('admin')->default(false);
            $t->timestamps();
        });
        Schema::create('profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('city');
        });
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('title');
            $t->text('body');
            $t->boolean('published')->default(false);
            $t->string('status')->default('new');
            $t->timestamps();
        });
        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->string('body');
            $t->morphs('commentable');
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
        foreach (['post_tag', 'tags', 'comments', 'posts', 'profiles', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
