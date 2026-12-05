<?php

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

/**
 * Accounts: users (auth()->attempt(), API tokens) and tasks.user_id — a signed-in user's tasks are private;
 * tasks without a user (NULL) are the shared list guests see, as before accounts existed.
 * The sessions / personal_access_tokens tables are created by the server on first use.
 */
class CreateUsersTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('email', 200)->unique();
            $t->string('password');
            $t->timestamps();
        });
        Schema::table('tasks', function (Blueprint $t) {
            $t->integer('user_id')->nullable()->index();
        });
    }

    public function down(Db $db): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropColumn('user_id');
        });
        Schema::dropIfExists('users');
    }
}
