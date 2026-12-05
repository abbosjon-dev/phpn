<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Migrations: batches, migrate (step), rollback (last batch / --step=N), reset, refresh, status; down();
// Schema::table renameColumn / dropColumn (with its index and foreign key) / change() — SQLite rebuilds the table

use Phpn\Migrator;
use Phpn\Schema;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:'); // runs the pending migrations (batch 1)

function short(string $name): string
{
    return substr($name, 18); // without the 2026_01_01_000001_ prefix
}

function status(Db $db): string
{
    return implode(', ', array_map(fn ($m) => short($m['name']) . ':' . ($m['batch'] ?? '-'), Migrator::status($db)));
}

function names(array $list): string
{
    return implode(', ', array_map('short', $list)) ?: '-';
}

function cols(string $table): string
{
    return Schema::hasTable($table) ? implode(' ', Schema::getColumnListing($table)) : '(no table)';
}

function indexes(Db $db, string $table): string
{
    $rows = match ($db->driver) {
        'pgsql' => $db->sql("SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname NOT LIKE '%_pkey' ORDER BY indexname", [$table]),
        'mysql' => $db->sql("SELECT DISTINCT INDEX_NAME AS name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND INDEX_NAME <> 'PRIMARY' AND INDEX_NAME NOT LIKE '%_foreign' ORDER BY INDEX_NAME", [$table]),
        default => $db->sql("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name", [$table]),
    };
    return implode(' ', array_column($rows, 'name')) ?: '-';
}

function books(): string
{
    return json_encode(db()->from('books')->orderBy('id')->all());
}

echo "-- migrate on connect\n";
echo 'status: ', status($db), "\n";
echo 'books: ', cols('books'), "\n";

echo "\n-- rollback --step=2\n";
echo 'rolled back: ', names(Migrator::rollback($db, 2)), "\n";
echo 'status: ', status($db), "\n";
echo 'books: ', cols('books'), ' | indexes: ', indexes($db, 'books'), "\n";

$ann = db()->authors->insertGetId(['name' => 'Ann', 'email' => 'ann@example.com']);
$bob = db()->authors->insertGetId(['name' => 'Bob', 'email' => 'bob@example.com']);
db()->books->insert([
    ['author_id' => $ann, 'title' => 'Alpha', 'pages' => 120, 'isbn' => '111', 'rating' => 4],
    ['author_id' => $bob, 'title' => 'Beta', 'pages' => 80, 'isbn' => null, 'rating' => 3],
]);

echo "\n-- migrate (step: one batch each)\n";
echo 'ran: ', names(Migrator::migrate($db, true)), "\n";
echo 'status: ', status($db), ' last batch: ', Migrator::lastBatch($db), "\n";
echo 'books: ', cols('books'), ' | indexes: ', indexes($db, 'books'), "\n";
echo 'rows kept: ', books(), "\n";
db()->books->insert(['title' => str_repeat('x', 120), 'page_count' => 10, 'rating' => 4.5]);
echo 'longer title + decimal rating: ', strlen(db()->books->where('page_count', 10)->value('title')), ' ', db()->books->where('page_count', 10)->value('rating'), "\n";
db()->books->where('page_count', 10)->delete();
db()->authors->where('id', $bob)->delete();
echo 'author deleted (no foreign key now): ', db()->books->count(), " books\n";

echo "\n-- rollback (last batch only)\n";
echo 'rolled back: ', names(Migrator::rollback($db)), "\n";
echo 'books: ', cols('books'), "\n";
echo 'rows: ', books(), "\n";
db()->books->where('title', 'Alpha')->update(['author_id' => $ann]);
db()->authors->where('id', $ann)->delete();
echo 'nullOnDelete from down(): ', json_encode(db()->books->where('title', 'Alpha')->value('author_id')), "\n";
echo 'rolled back: ', names(Migrator::rollback($db)), "\n";
echo 'books: ', cols('books'), ' | indexes: ', indexes($db, 'books'), "\n";
echo 'rows: ', books(), "\n";
$refused = false;
try {
    db()->books->insert(['title' => str_repeat('y', 60), 'pages' => 1]);
} catch (PDOException $e) {
    $refused = true;
}
echo 'title is VARCHAR(50) again: ', $refused || $db->driver === 'sqlite' ? 'yes' : 'no', "\n"; // SQLite does not check lengths
echo 'status: ', status($db), "\n";

echo "\n-- reset / refresh\n";
echo 'reset: ', names(Migrator::reset($db)), "\n";
echo 'tables after reset: ', json_encode([Schema::hasTable('authors'), Schema::hasTable('books'), Schema::hasTable('migrations')]), ' status: ', status($db), "\n";
echo 'migrate: ', names(Migrator::migrate($db)), ' batch: ', Migrator::lastBatch($db), "\n";
db()->authors->insert(['name' => 'Cid', 'email' => 'cid@example.com']);
echo 'refresh: ', names(Migrator::refresh($db)), ' authors: ', db()->authors->count(), ' status: ', status($db), "\n";
echo 'rollback --step=10: ', names(Migrator::rollback($db, 10)), ' | again: ', names(Migrator::rollback($db)), "\n";
echo 'fresh: ', names(Migrator::fresh($db)), ' status: ', status($db), "\n";
