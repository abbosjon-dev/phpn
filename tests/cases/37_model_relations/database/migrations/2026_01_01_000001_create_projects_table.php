<?php

use Phpn\Migration;
use Phpn\Web\Db;

class CreateProjectsTable extends Migration
{
    public function up(Db $db): void
    {
        $db->table('projects', id: 'pk', name: 'text');
        $db->table('tasks', id: 'pk', project_id: 'int', title: 'text', done: 'bool = false');
        $db->table('briefs', id: 'pk', owner: 'int', text: 'text');
    }

    public function down(Db $db): void
    {
        $db->drop('briefs');
        $db->drop('tasks');
        $db->drop('projects');
    }
}
