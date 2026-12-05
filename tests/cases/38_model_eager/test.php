<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model eager loading (with / load / $model->relation) and pagination (Paginator)

use App\Models\Brief;
use App\Models\Project;
use App\Models\Task;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');

$web = Project::create(name: 'Website');
$app = Project::create(name: 'App');
$empty = Project::create(name: 'Empty');
$web->tasks()->create(title: 'Design');
$web->tasks()->create(title: 'Deploy', done: true);
$app->tasks()->create(title: 'Release');
Brief::create(owner: $app->id, text: 'Mobile app');
Task::create(title: 'Orphan');

// with(): 1 query for the projects + 1 per relation, however many projects
$n = $db->queryCount;
$projects = Project::with('tasks', 'brief')->oldest()->get();
echo 'queries: ', $db->queryCount - $n, "\n";
$n = $db->queryCount;
foreach ($projects as $p) {
    echo $p->name, ': ', implode(', ', array_map(fn (Task $t) => $t->title, $p->tasks)), ' | brief: ', $p->brief?->text ?? '-', "\n";
}
echo 'queries after reading: ', $db->queryCount - $n, "\n";
echo 'loaded: ', var_export($projects[0]->relationLoaded('tasks'), true), ' ', count($projects[2]->relation('tasks')), "\n";

// belongsTo, nested 'project.brief', relation with conditions
$n = $db->queryCount;
$tasks = Task::where('title', '!=', 'Deploy')->with('project.brief')->oldest()->get();
echo 'queries: ', $db->queryCount - $n, "\n";
foreach ($tasks as $t) {
    echo $t->title, ' -> ', $t->project?->name ?? 'none', ' / ', $t->project?->brief?->text ?? '-', "\n";
}
$open = Project::with('openTasks')->find(1);
echo 'open: ', count($open->openTasks), ' ', $open->openTasks[0]->title, "\n";

// JSON includes loaded relations, not the internal field
echo json_encode(Project::with('tasks')->where('name', 'App')->first()), "\n";
echo json_encode(Task::with('project')->where('title', 'Orphan')->first()), "\n";
echo json_encode(Project::find(3)), "\n";

// lazy: $model->relation loads once and caches; load() (re)loads
$p = Project::find(1);
$n = $db->queryCount;
$a = count($p->tasks);
$b = count($p->tasks);
echo "lazy: $a $b queries: ", $db->queryCount - $n, "\n";
$p->tasks()->create(title: 'Test');
echo 'cached: ', count($p->tasks), ' reloaded: ', count($p->load('tasks')->tasks), "\n";
echo 'isset: ', var_export(isset($p->tasks), true), ' ', var_export(isset($p->brief), true), ' ', var_export(isset($p->label), true), "\n";
echo 'coalesce: ', Project::find(2)->brief?->text ?? '-', ' ', Project::find(1)->brief->text ?? 'no brief', ' ', $p->name ?? '', "\n";
$p->name = 'Web';
echo 'save ok: ', $p->save()->name, ' ', Project::count(), "\n";

try {
    Project::with('label')->get();
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
try {
    Project::with('nope')->get();
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
echo 'empty with: ', count(Project::where('id', 99)->with('tasks')->get()), "\n";

// pagination
for ($i = 1; $i <= 7; $i++) {
    Brief::create(owner: 0, text: "note $i");
}
$page = Brief::where('owner', 0)->latest()->paginate(page: 2, perPage: 3);
echo json_encode($page), "\n";
echo 'more: ', var_export($page->hasMore(), true), ' items: ', $page->count(), "\n";
$last = Brief::where('owner', 0)->oldest()->paginate(page: 3, perPage: 3);
echo json_encode($last->toArray()), ' more: ', var_export($last->hasMore(), true), "\n";
echo json_encode(Brief::where('owner', 0)->paginate(page: 9, perPage: 3)), "\n";
echo json_encode(Brief::where('owner', 42)->paginate()), "\n";
echo json_encode(Brief::paginate(page: 0, perPage: 100)->lastPage), "\n";
$pp = Project::with('tasks')->oldest()->paginate(1, 2);
echo json_encode($pp->data[1]), ' total ', $pp->total, "\n";
echo json_encode(db()->from('tasks')->latest()->paginate(2, perPage: 2)), "\n";
echo json_encode(db()->from('tasks')->whereIn('id', [1, 3])->pluck('title')), ' ', count(db()->from('tasks')->whereIn('id', [])->all()), "\n";
