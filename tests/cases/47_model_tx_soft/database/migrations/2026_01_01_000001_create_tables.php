<?php

use Phpn\Migration;
use Phpn\Web\Db;

class CreateTables extends Migration
{
    public function up(Db $db): void
    {
        $db->table('authors', id: 'pk', name: 'text');
        $db->table('posts', id: 'pk', author_id: 'int', title: 'text', views: 'int');
        $db->timestamps('posts');
        $db->softDeletes('posts');
        $db->table('comments', id: 'pk', post_id: 'int', body: 'text', created_at: '?now', deleted_at: '?now');
        $db->table('accounts', id: 'pk', name: 'text', balance: 'int');
        $db->timestamps('accounts');
    }

    public function down(Db $db): void
    {
        $db->drop('accounts');
        $db->drop('comments');
        $db->drop('posts');
        $db->drop('authors');
    }
}
