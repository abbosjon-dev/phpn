<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateProjectsAndTasks extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->text('description')->default('');
            $t->boolean('archived')->default(false);
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->string('title', 200);
            $t->string('priority', 10)->default('normal');
            $t->boolean('done')->default(false);
            $t->date('due')->nullable();
            $t->timestamps();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('projects');
    }
}
