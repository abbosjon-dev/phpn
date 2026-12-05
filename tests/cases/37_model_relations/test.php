<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model relations (hasMany / belongsTo / hasOne) and Migrator::status / rollback on an in-memory database

use App\Models\Brief;
use App\Models\Project;
use App\Models\Task;
use Phpn\Migrator;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:'); // pending migrations run here
foreach (Migrator::status($db) as $m) {
    echo $m['name'], ': batch ', $m['batch'] ?? 'pending', "\n";
}

echo Project::foreignKey(), ' ', Task::table(), "\n";

$web = Project::create(name: 'Website');
$app = Project::create(name: 'App');
$web->tasks()->create(title: 'Design');
$web->tasks()->create(title: 'Deploy', done: true);
$app->tasks()->create(title: 'Release');
Brief::create(owner: $app->id, text: 'Mobile app');

echo 'website tasks: ', $web->tasks()->count(), "\n";
foreach ($web->tasks()->oldest()->get() as $t) {
    echo '  ', $t->title, $t->done ? ' (done)' : '', ' -> ', $t->project()->name, "\n";
}
echo 'open: ', implode(', ', $web->tasks()->where('done', false)->pluck('title')), "\n";
echo 'app tasks: ', implode(', ', $app->tasks()->pluck('title')), "\n";

$brief = $app->brief();
echo 'brief: ', $brief?->text, ' / ', $brief?->project()?->name, "\n";
echo 'no brief: ', var_export($web->brief(), true), "\n";

$orphan = new Task(title: 'Orphan');
echo 'orphan project: ', var_export($orphan->project(), true), "\n";

// relation methods do not leak into toArray / JSON
echo json_encode($web), "\n";
echo json_encode(Task::find(1)), "\n";
$t = Task::hydrate(['id' => 9, 'project_id' => '2', 'title' => 'x', 'done' => 1, 'extra' => 'ignored']);
echo $t->project_id + 1, ' ', $t->project()->name, "\n";

echo 'deleted: ', $web->tasks()->delete(), ', left: ', Task::count(), "\n";

echo 'rolled back: ', implode(', ', Migrator::rollback($db)), "\n";
foreach (Migrator::status($db) as $m) {
    echo $m['name'], ': batch ', $m['batch'] ?? 'pending', "\n";
}
echo 'migrated again: ', implode(', ', Migrator::migrate($db)), "\n";
echo 'projects: ', Project::count(), "\n";
