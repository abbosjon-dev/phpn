<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('authors', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
        });
        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('author_id');
            $t->string('title');
            $t->boolean('published')->default(false);
            $t->string('secret')->nullable();
        });
        Schema::create('notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('article_id');
            $t->string('text');
        });
        Schema::create('labels', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('article_label', function (Blueprint $t) {
            $t->foreignId('article_id');
            $t->foreignId('label_id');
            $t->string('role')->nullable();
        });
    }

    public function down(Db $db): void
    {
        foreach (['article_label', 'labels', 'notes', 'articles', 'authors'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
