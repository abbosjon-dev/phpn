<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class AlterBooksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->renameColumn('pages', 'page_count');
            $t->dropColumn('isbn'); // has an index: dropped with it
            $t->string('title', 200)->change(); // longer
            $t->decimal('rating', 4, 1)->default(0)->change(); // integer -> decimal
            $t->string('lang', 5)->default('en');
        });
    }

    public function down(Db $db): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->renameColumn('page_count', 'pages');
            $t->dropColumn('lang');
            $t->string('title', 50)->change();
            $t->integer('rating')->default(0)->change();
            $t->string('isbn', 20)->nullable()->index();
        });
    }
}
