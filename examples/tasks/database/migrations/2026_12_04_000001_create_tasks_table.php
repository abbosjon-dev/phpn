<?php

use Phpn\Migration;
use Phpn\Web\Db;

/** runs once, when the database is first opened (app or server) */
class CreateTasksTable extends Migration
{
    public function up(Db $db): void
    {
        $db->table('tasks', id: 'pk', title: 'text', done: 'bool = false', created: 'now',
            priority: "text = 'normal'", due: "text = ''");
    }

    public function down(Db $db): void
    {
        $db->drop('tasks');
    }
}
