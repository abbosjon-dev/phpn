<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class AddRatingToPostsTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::table('posts', function (Blueprint $t) {
            $t->float('rating')->default(0);
            $t->string('category', 50)->nullable()->index();
            $t->foreignId('editor_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(Db $db): void
    {
        Schema::table('posts', function (Blueprint $t) {
            $t->dropIndex(['category']);
            $t->dropColumn('rating', 'category', 'editor_id');
        });
    }
}
