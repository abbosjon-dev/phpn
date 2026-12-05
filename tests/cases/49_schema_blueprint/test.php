<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Schema::create / Schema::table with Blueprint (sqlite), Schema::toSql for pgsql / mysql, introspection, the old $db->table() API

use App\Models\Post;
use App\Models\User;
use Phpn\Blueprint;
use Phpn\Migrator;
use Phpn\Model;
use Phpn\Schema;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1000;

echo 'migrations: ', implode(', ', array_map(fn (array $m) => $m['name'] . '#' . $m['batch'], Migrator::status($db))), "\n";
echo 'hasTable: ', json_encode([Schema::hasTable('posts'), Schema::hasTable('users'), Schema::hasTable('nope')]), "\n";
echo 'hasColumn: ', json_encode([Schema::hasColumn('posts', 'slug'), Schema::hasColumn('posts', 'SLUG'), Schema::hasColumn('posts', 'nope'), Schema::hasColumn('nope', 'id')]), "\n";
echo 'hasColumns: ', json_encode([Schema::hasColumns('posts', ['title', 'rating']), Schema::hasColumns('posts', ['title', 'x'])]), "\n";
echo 'columns: ', implode(' ', Schema::getColumnListing('posts')), "\n";

echo "\n-- {$db->driver} schema\n";
if ($db->driver === 'sqlite') {
    foreach ($db->sql("SELECT type, name, sql FROM sqlite_master WHERE tbl_name IN ('users', 'posts') AND sql IS NOT NULL ORDER BY tbl_name DESC, type DESC, name") as $r) {
        echo "{$r['type']} {$r['name']}: {$r['sql']}\n";
    }
    foreach ($db->sql('PRAGMA table_info("posts")') as $c) {
        echo "  {$c['name']} {$c['type']} notnull={$c['notnull']} default=", var_export($c['dflt_value'], true), "\n";
    }
} else {
    // PostgreSQL / MySQL: information_schema (the same for both, column types differ)
    foreach ($db->sql($db->driver === 'pgsql'
        ? "SELECT column_name AS c, data_type AS t, is_nullable AS n, column_default AS d FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'posts' ORDER BY ordinal_position"
        : "SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t, IS_NULLABLE AS n, COLUMN_DEFAULT AS d FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'posts' ORDER BY ordinal_position") as $c) {
        echo "  {$c['c']} {$c['t']} null={$c['n']} default=", var_export($c['d'], true), "\n";
    }
    echo '  indexes: ', implode(' ', array_column($db->sql($db->driver === 'pgsql'
        ? "SELECT indexname AS i FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'posts' ORDER BY indexname"
        : "SELECT DISTINCT INDEX_NAME AS i FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'posts' ORDER BY INDEX_NAME"), 'i')), "\n";
}
echo 'types: ', json_encode($db->typesOf('posts')), "\n";

echo "\n-- defaults and casts\n";
$ann = User::create(name: 'Ann', email: 'ann@example.com');
echo 'user: ', json_encode($ann), "\n";
$p = Post::create(user_id: $ann->id, title: 'Hello', slug: 'hello', meta: ['tags' => ['a', 'b']], price: 9.5);
echo 'post: ', json_encode($p), "\n";
echo 'row: ', json_encode(db()->from('posts')->find($p->id)), "\n";

echo "\n-- constraints\n";
function attempt(string $what, Closure $fn): void
{
    try {
        $fn();
        echo "$what: ok\n";
    } catch (PDOException $e) {
        echo "$what: blocked\n";
    }
}
attempt('duplicate slug', fn () => Post::create(user_id: $ann->id, title: 'Again', slug: 'hello'));
attempt('duplicate email', fn () => User::create(name: 'Ann 2', email: 'ann@example.com'));
attempt('unknown user_id', fn () => Post::create(user_id: 999, title: 'Orphan', slug: 'orphan'));
attempt('enum value', fn () => User::create(name: 'Bob', email: 'bob@example.com', role: 'owner'));
attempt('missing title', fn () => db()->from('posts')->create(['user_id' => $ann->id, 'slug' => 'x']));
attempt('null body', fn () => db()->from('posts')->create(['user_id' => $ann->id, 'title' => 'T', 'slug' => 'null-body', 'body' => null]));

$bob = User::create(name: 'Bob', email: 'bob@example.com', role: 'editor');
Post::create(user_id: $bob->id, title: 'By Bob', slug: 'by-bob', editor_id: $ann->id);
Post::create(user_id: $bob->id, title: 'Also Bob', slug: 'also-bob');
echo 'posts: ', db()->from('posts')->count(), ' editor: ', json_encode(db()->from('posts')->pluck('editor_id')), "\n";
$ann->delete();
echo 'after deleting Ann (cascade / set null): ', db()->from('posts')->count(), ' editor: ', json_encode(db()->from('posts')->pluck('editor_id')), "\n";

echo "\n-- Schema::table\n";
Schema::table('posts', function (Blueprint $t) {
    $t->timestamp('published_at')->nullable();
    $t->string('lang', 5)->nullable()->unique();
    $t->renameColumn('body', 'content');
    $t->dropColumn('due');
});
Schema::table('posts', fn (Blueprint $t) => $t->dropUnique(['lang']));
echo 'columns: ', implode(' ', Schema::getColumnListing('posts')), "\n";
echo 'indexes: ', implode(' ', array_column($db->sql(match ($db->driver) {
    'pgsql' => "SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'posts' AND indexname NOT LIKE '%_pkey' ORDER BY indexname",
    'mysql' => "SELECT DISTINCT INDEX_NAME AS name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'posts' AND INDEX_NAME <> 'PRIMARY' ORDER BY INDEX_NAME",
    default => "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'posts' AND sql IS NOT NULL ORDER BY name",
}), 'name')), "\n";
$row = db()->from('posts')->oldest()->first();
echo 'new row: ', json_encode($row), "\n";
try {
    Schema::table('posts', function (Blueprint $t) {
        $t->foreign('views')->references('id')->on('users');
    });
} catch (RuntimeException $e) {
    echo preg_replace('/`\w+`\./', '', $e->getMessage()), "\n"; // views = 0 is not a user id: every database refuses the constraint (MySQL: without the database name)
}
try {
    Schema::create('broken', function (Blueprint $t) {
        $t->id();
        $t->foreign('user_id');
    });
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}

echo "\n-- rename / drop\n";
Schema::create('drafts', function (Blueprint $t) {
    $t->char('code', 3)->primary();
    $t->uuid();
    $t->timestamp('seen')->useCurrent();
});
db()->from('drafts')->insert(['code' => 'abc', 'uuid' => '0b7c3f2e-5d4a-4c1b-9e8f-7a6b5c4d3e2f']);
$d = db()->from('drafts')->first();
echo 'useCurrent: ', var_export(is_int($d['seen']) && $d['seen'] > 1700000000, true), ' ', $d['code'], "\n";
Schema::rename('drafts', 'old_drafts');
echo json_encode([Schema::hasTable('drafts'), Schema::hasTable('old_drafts')]), ' ', implode(' ', Schema::getColumnListing('old_drafts')), "\n";
Schema::drop('old_drafts');
Schema::dropIfExists('old_drafts');
echo 'dropped: ', json_encode(Schema::hasTable('old_drafts')), "\n";
try {
    Schema::drop('old_drafts');
} catch (PDOException $e) {
    echo "drop missing: error\n";
}

echo "\n-- old API still works\n";
$db->table('legacy', id: 'pk', name: 'text', done: 'bool = false');
$db->timestamps('legacy');
db()->legacy->create(name: 'x');
echo json_encode(db()->legacy->all()), ' ', implode(' ', Schema::getColumnListing('legacy')), "\n";

echo "\n-- SQL for other drivers\n";
$posts = function (Blueprint $t) {
    $t->id();
    $t->foreignId('user_id')->constrained()->cascadeOnDelete();
    $t->string('title', 200);
    $t->text('body')->nullable();
    $t->integer('views')->default(0);
    $t->boolean('published')->default(false);
    $t->decimal('price', 10, 2)->default(1.5);
    $t->json('meta')->nullable();
    $t->enum('status', ['draft', "it's live"])->default('draft');
    $t->unsignedInteger('position')->default(0);
    $t->timestamp('seen_at')->useCurrent();
    $t->timestamps();
    $t->softDeletes();
    $t->unique('slug');
    $t->index(['user_id', 'created_at']);
};
foreach (['sqlite', 'pgsql', 'mysql'] as $driver) {
    echo "[$driver]\n  ", implode(";\n  ", Schema::toSql('posts', $posts, $driver)), "\n";
}
$change = function (Blueprint $t) {
    $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
    $t->foreign('owner_id', 'posts_owner_fk')->references('uid')->on('people')->restrictOnDelete()->cascadeOnUpdate();
    $t->primary(['id', 'user_id']);
    $t->renameColumn('body', 'content');
    $t->dropColumn(['views', 'meta']);
    $t->dropUnique(['slug']);
    $t->dropIndex('posts_user_id_created_at_index');
    $t->dropForeign(['user_id']);
};
foreach (['pgsql', 'mysql'] as $driver) {
    echo "[$driver alter]\n  ", implode(";\n  ", Schema::toSql('posts', $change, $driver, false)), "\n";
}
echo '[sqlite alter] ', implode('; ', Schema::toSql('posts', fn (Blueprint $t) => $t->foreignIdFor(User::class)->nullable()->constrained(), 'sqlite', false)), "\n";
try {
    Schema::toSql('posts', $posts, 'oracle');
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}

echo "\n-- rollback\n";
echo 'rolled back: ', implode(', ', Migrator::rollback($db)), "\n";
echo 'tables left: ', json_encode([Schema::hasTable('users'), Schema::hasTable('posts'), Schema::hasTable('legacy')]), "\n";
