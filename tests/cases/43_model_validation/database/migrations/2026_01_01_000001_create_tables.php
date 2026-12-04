<?php

use Phpn\Migration;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        $db->table('projects', id: 'pk', name: 'text', owner: 'text');
        $db->table('tasks', id: 'pk', project_id: 'int', title: 'text', priority: "text = 'normal'", due: '?text', done: 'bool = false', created: 'now');
    }
}
