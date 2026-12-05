<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('members', function (Blueprint $t) {
            $t->id();
            $t->string('first_name');
            $t->string('last_name');
            $t->string('email')->unique();
            $t->string('password')->default('');
            $t->boolean('active')->default(true);
            $t->integer('logins')->default(0);
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained();
            $t->decimal('total', 10, 2)->default(0);
            $t->boolean('paid')->default(false);
            $t->text('meta')->nullable();
            $t->string('qty')->default('0');
            $t->string('placed_at')->nullable(); // datetime cast: stored as 'Y-m-d H:i:s' text
            $t->string('shipped_on')->nullable();
            $t->bigInteger('seen')->nullable();
        });
        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('slug')->default('');
            $t->boolean('hidden')->default(false);
            $t->string('status')->default('draft');
            $t->integer('views')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('articles');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('members');
    }
}
