<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

/** posts, tags (many-to-many through post_tag) and comments; runs once, when the database is first opened */
class CreateBlogTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->string('title', 200);
            $t->string('slug', 220)->unique();
            $t->text('body');
            $t->boolean('published')->default(false);
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->string('name', 50);
            $t->string('slug', 60)->unique();
        });
        Schema::create('post_tag', function (Blueprint $t) {
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
            $t->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $t->primary(['post_id', 'tag_id']);
        });
        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
            $t->string('author', 80);
            $t->text('body');
            $t->timestamps();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('comments');
        Schema::dropIfExists('post_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('posts');
    }
}
