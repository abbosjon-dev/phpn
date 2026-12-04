<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->timestamps();
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->softDeletes();
        });
        // default pivot table of Post + Tag: post_tag (alphabetical, singular)
        Schema::create('post_tag', function (Blueprint $t) {
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
            $t->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $t->string('note')->nullable();
            $t->timestamps();
            $t->primary(['post_id', 'tag_id']);
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        // custom pivot table and keys
        Schema::create('memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('group_id')->constrained('roles')->cascadeOnDelete();
            $t->integer('level')->default(1);
            $t->unique(['member_id', 'group_id']);
        });
    }

    public function down(Db $db): void
    {
        foreach (['memberships', 'roles', 'users', 'post_tag', 'tags', 'posts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
