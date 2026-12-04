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
            $t->softDeletes();
        });
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id');
            $t->string('title');
            $t->softDeletes();
        });
        Schema::create('videos', function (Blueprint $t) {
            $t->id();
            $t->string('title');
        });
        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->string('body');
            $t->morphs('commentable');
        });
        Schema::create('images', function (Blueprint $t) {
            $t->id();
            $t->string('url');
            $t->nullableMorphs('imageable');
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('taggables', function (Blueprint $t) {
            $t->foreignId('tag_id');
            $t->morphs('taggable');
            $t->string('note')->nullable();
        });
        Schema::create('mechanics', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('cars', function (Blueprint $t) {
            $t->id();
            $t->foreignId('mechanic_id');
            $t->string('model');
        });
        Schema::create('owners', function (Blueprint $t) {
            $t->id();
            $t->foreignId('car_id');
            $t->string('name');
        });
    }

    public function down(Db $db): void
    {
        foreach (['owners', 'cars', 'mechanics', 'taggables', 'tags', 'images', 'comments', 'videos', 'posts', 'users', 'countries'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
