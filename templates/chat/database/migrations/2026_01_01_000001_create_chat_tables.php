<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateChatTables extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('rooms', function (Blueprint $t) {
            $t->id();
            $t->string('name', 40)->unique();
            $t->timestamps();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('room_id')->constrained()->cascadeOnDelete();
            $t->string('author', 40);
            $t->string('text', 1000);
            $t->timestamps();
            $t->index(['room_id', 'id']);
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('rooms');
    }
}
