<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class DropAuthorIdFromBooksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->dropForeign(['author_id']);
            $t->dropColumn('author_id');
        });
    }

    public function down(Db $db): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->foreignId('author_id')->nullable()->constrained()->nullOnDelete();
        });
    }
}
