<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

/** Phpn\Sync: a uuid every device agrees on, updated_at, and soft deletes (deletions sync as tombstones) */
class AddSyncColumnsToTasksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->uuid()->nullable()->unique();
            $t->timestamp('updated_at')->nullable();
            $t->softDeletes();
        });
    }

    public function down(Db $db): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropUnique(['uuid']);
            $t->dropColumn(['uuid', 'updated_at', 'deleted_at']);
        });
    }
}
