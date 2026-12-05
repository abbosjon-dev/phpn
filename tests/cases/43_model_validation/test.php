<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// phpn-test: Model RULES / FILLABLE / GUARDED, Phpn\FormRequest, route model binding (Site::$testing, no network)

use App\Models\Project;
use App\Models\Task;
use Phpn\Http\HttpError;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function req(string $m, string $p, ?array $j = null, array $h = []): void
{
    $r = Site::request($m, $p, $j, $h);
    $body = preg_replace('/,"created":\d+/', '', rtrim($r->body)); // creation time varies
    echo "$m $p -> {$r->status}", $body !== '' ? ' ' . $body : '', "\n";
}

// validate() / errors() without throwing
$t = new Task(title: '', priority: 'urgent', due: 'soon');
echo 'valid: ', json_encode($t->validate()), ' ', json_encode($t->errors()), "\n";
$t->title = 'Fixed';
$t->priority = 'high';
$t->due = null;
echo 'valid: ', json_encode($t->validate()), ' ', json_encode($t->errors()), "\n";

// save() / create() / update() throw the same 422 error the server renders
try {
    (new Task(title: str_repeat('x', 21)))->save();
} catch (HttpError $e) {
    echo 'save: ', $e->getCode(), ' ', $e->getMessage(), ' ', json_encode($e->errors()), "\n";
}
try {
    Task::create(['title' => 'ok', 'due' => '31.12.2026']);
} catch (HttpError $e) {
    echo 'create: ', $e->getCode(), ' ', json_encode($e->data), "\n";
}
echo 'rows after failures: ', Task::count(), "\n";

// FILLABLE: request-like data, unknown and protected keys are dropped
$task = Task::create(['title' => 'Plan', 'done' => true, 'id' => 50, 'created' => 7, 'project_id' => 9, 'hack' => 'x']);
echo 'fillable: id=', $task->id, ' done=', json_encode($task->done), ' project=', $task->project_id, ' created>7=', json_encode($task->created > 7), "\n";
try {
    $task->update(['title' => '']);
} catch (HttpError $e) {
    echo 'update: ', json_encode($e->errors()), ' stored=', Task::find($task->id)->title, "\n";
}
$task->update(['title' => 'Plan B', 'done' => true]);
echo 'updated: ', Task::find($task->id)->title, ' done=', json_encode(Task::find($task->id)->done), "\n";
// named constructor arguments and forceFill() are trusted code
$forced = (new Task())->forceFill(['title' => 'F', 'done' => true]);
echo 'forced: ', json_encode($forced->done), ' fill: ', json_encode((new Task())->fill(['done' => true])->done), "\n";

// GUARDED (no FILLABLE): every column except id / owner
$p = Project::create(['name' => 'Site', 'owner' => 'mallory', 'id' => 99]);
echo 'guarded: id=', $p->id, ' owner="', $p->owner, '"', "\n";
try {
    Project::create(name: 'X');
} catch (HttpError $e) {
    echo 'project: ', json_encode($e->errors()), "\n";
}
// a relation's create() sets the foreign key although FILLABLE does not list it
$sub = $p->tasks()->create(['title' => 'Child', 'project_id' => 777]);
echo 'relation: project_id=', $sub->project_id, "\n";

// FormRequest + route model binding through the server
req('POST', "/projects/{$p->id}/tasks", ['title' => 'Write docs', 'estimate' => '3', 'due' => '', 'note' => 'n', 'done' => true]);
req('POST', "/projects/{$p->id}/tasks", ['priority' => 'urgent', 'estimate' => 0]);
req('POST', "/projects/{$p->id}/tasks", ['title' => 'x'], ['X-Role' => 'guest']);
req('POST', '/projects/404/tasks', ['title' => 'x']);
req('GET', "/tasks/{$task->id}");
req('GET', '/tasks/12345');
req('GET', "/find/{$task->id}");
req('GET', '/find/12345');
req('PUT', "/tasks/{$task->id}", ['title' => 'Renamed', 'id' => 1, 'project_id' => 5]);
req('PUT', "/tasks/{$task->id}", ['priority' => 'asap']);
