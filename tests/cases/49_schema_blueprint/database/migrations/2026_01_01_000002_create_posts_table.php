<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreatePostsTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title', 200);
            $t->string('slug');
            $t->text('body')->nullable();
            $t->integer('views')->default(0);
            $t->boolean('published')->default(false);
            $t->decimal('price', 8, 2)->default(0);
            $t->json('meta')->nullable();
            $t->date('due')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique('slug');
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('posts');
    }
}
