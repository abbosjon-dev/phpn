# Database

## db()

A compact API over SQLite (in apps and on the server). The schema is declared with `table()` (or in [migrations](#migrations)) and created automatically;
columns added later are applied with an automatic `ALTER TABLE`.

```php
db()->table('tasks', id: 'pk', title: 'text', done: 'bool = false', created: 'now', priority: "text = 'normal'", due: "text = ''");

$t = db()->tasks->create(title: 'Buy bread');
db()->tasks->update($t['id'], done: true);
db()->tasks->where('done', false)->latest()->page(2)->all();
db()->tasks->delete($id);
```

| Column type | SQLite |
|---|---|
| `pk` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `int` | `INTEGER` |
| `bool` | `BOOLEAN` (comes back as `true/false` in PHP) |
| `float` | `REAL` |
| `json` | `JSON TEXT` (arrays are encoded automatically) |
| `?text` | nullable |
| `text` | `TEXT` |
| `now` | `TIMESTAMP`: creation time (unix seconds) |
| `type = value` | default value |

| Query method | Meaning |
|---|---|
| `where('column', value)`, `where('price', '>', 10)`, `where([...])` | condition |
| `whereIn('id', [1, 2, 3])` | `IN (...)` (an empty list matches nothing) |
| `search('column', 'text')` | `LIKE` (empty text — no condition) |
| `orderBy('column', 'desc')`, `latest()`, `oldest()` | ordering |
| `limit(n, offset)`, `page(n, per: 20)` | pagination |
| `paginate(page, perPage: 20)` | one page plus the total: [`Paginator`](#pagination) |
| `all()`, `first()`, `find($id)`, `findOrFail($id)` | reading (`findOrFail` → 404) |
| `count()`, `exists()`, `pluck('column')` | aggregates |
| `create(...)`, `update($id, ...)`, `delete($id)` | writing |

Raw SQL: `db()->sql('SELECT … WHERE id = ?', [$id])`. Transactions: `db()->transaction(fn () => …)`.
`db()->queryCount` counts the statements run through `sql()` and the query builder (handy in tests).
Database file: `new Server(db: 'x.db')` on the server, otherwise `PHPN_DB` or `app.db` in the current directory.
Column types are kept in the declared SQL type, so values are cast correctly even when the table was created by an
earlier run or a migration.

## Models

`Phpn\Model` — Active Record over `db()`. Public properties with defaults are the columns; the table is the class
name in snake_case plural (`Task` → `tasks`, `OrderItem` → `order_items`) or `const TABLE = '...'`.

```php
namespace App\Models;

use Phpn\Model;

class Task extends Model
{
    public string $title = '';
    public bool $done = false;
    public string $priority = 'normal';
    // public int $id = 0;  — inherited
}
```

```php
$all  = Task::all();                                    // list<Task>
$task = Task::find(3);                                  // ?Task   (findOrFail → 404)
$open = Task::where('done', false)->latest()->page(2)->get();
Task::where('done', true)->count();

$task = Task::create(title: 'Buy milk');                // INSERT, returns the saved model
$task->done = true;
$task->save();                                          // UPDATE (INSERT when id = 0)
$task->update(priority: 'high');
$task->delete();

$draft = new Task(title: 'Not saved yet');              // named arguments fill properties
```

Values read from the database are cast to the property types (`bool`, `int`, `float`, `string`, `array` ← JSON).
A model is `JsonSerializable`: a controller can return `Task`, `?Task` or `list<Task>` and the response is JSON
(`POST` → 201).

`make:model Name` creates `app/Models/Name.php`.

### Relations

A relation is a model method that returns `hasMany()`, `hasOne()` or `belongsTo()`. Foreign keys follow the
`<snake_case model>_id` convention (`Project` → `project_id`); pass another column name as the second argument.

```php
class Project extends Model
{
    public string $name = '';

    public function tasks(): ModelQuery                  // tasks.project_id = $this->id
    {
        return $this->hasMany(Task::class);
    }

    public function brief(): ?Brief                      // first briefs row with owner = $this->id
    {
        return $this->hasOne(Brief::class, 'owner');
    }
}

class Task extends Model
{
    public int $project_id = 0;
    public string $title = '';

    public function project(): ?Project                  // projects.id = $this->project_id
    {
        return $this->belongsTo(Project::class);
    }
}
```

```php
$project->tasks()->get();                               // list<Task>
$project->tasks()->where('done', false)->latest()->count();
$project->tasks()->create(title: 'Deploy');             // project_id is filled in
$task->project()?->name;                                // null when project_id is 0 or the row is gone
```

| Method | Returns | Keys (defaults) |
|---|---|---|
| `hasMany(Class, foreignKey, localKey)` | `ModelQuery` (chain `where`, `latest`, `count`, `create` …) | `foreignKey` = `<this model>_id`, `localKey` = `id` |
| `hasOne(Class, foreignKey, localKey)` | `?Class` (first match) | as `hasMany` |
| `belongsTo(Class, foreignKey, ownerKey)` | `?Class` | `foreignKey` = `<related model>_id`, `ownerKey` = `id` |

Calling a relation method (`$project->tasks()`) always runs a fresh query; it is not part of `toArray()` / JSON
output. The return type `ModelQuery` is `Phpn\ModelQuery` (`use Phpn\ModelQuery;`). Reading the relation as a
property (`$project->tasks`) returns the loaded, cached result — see [eager loading](#eager-loading).

### Eager loading

In a loop over many rows, `$task->project()` is one query per row (the N+1 problem). `with()` loads a relation for
all rows at once — one extra query per relation (`WHERE project_id IN (...)`) — and keeps the results in the
models:

```php
$projects = Project::with('tasks', 'brief')->get();       // 3 queries for any number of projects
foreach ($projects as $p) {
    echo $p->name, ': ', count($p->tasks), ' ', $p->brief?->text;   // no queries
}

$tasks = Task::where('done', false)->with('project')->latest()->get();
$tasks[0]->project?->name;                                // belongsTo: ?Project

Task::with('project.brief')->get();                       // nested: the tasks' projects and their briefs
$project = Project::with('tasks')->findOrFail(3);         // also first(), find(), paginate()
```

| API | Meaning |
|---|---|
| `Model::with('a', 'b.c')`, `->with(...)` on a query | load relations in `get()`, `first()`, `find()`, `paginate()` |
| `$model->tasks` | the relation: `list<Task>` (hasMany) or `?Model` (hasOne / belongsTo); loaded on first access if `with()` did not, then cached |
| `$model->relation('tasks')` | the same as a method call |
| `$model->load('tasks', 'brief')` | (re)load relations for one model, returns the model |
| `Model::loadRelations($models, 'tasks')` | load relations for a list you already have |
| `$model->relationLoaded('tasks')`, `$model->relations()` | what is loaded |
| `isset($model->brief)`, `$model->brief ?? …` | loads the relation if needed; `false` for a `null` relation |

Conditions written inside a `hasMany` relation method apply to eager loading too:

```php
public function openTasks(): ModelQuery
{
    return $this->hasMany(Task::class)->where('done', false)->latest();
}
// Project::with('openTasks')->get()  ->  WHERE done = 0 AND project_id IN (...) ORDER BY id DESC
```

To read a relation's keys, eager loading calls the relation method in a mode where `hasMany` / `hasOne` /
`belongsTo` only record their arguments (no query is run), so a relation method should just return the relation.
`$model->name` for a method that is not a relation throws a `RuntimeException`.

Loaded relations are included in `toArray()` and JSON (like Laravel); relations that were not loaded are not:

```php
return Project::with('tasks')->get();
// [{"id":1,"name":"Website","tasks":[{"id":1,"project_id":1,"title":"Design","done":false}]}, ...]
```

`save()` writes only the columns (`$model->attributes()`), never the loaded relations.

### Pagination

`paginate(page, perPage)` on a model query (or `Model::paginate(...)`, or `db()->table->paginate(...)` for rows)
runs a `COUNT(*)` and the page query and returns a `Phpn\Paginator`. It is `JsonSerializable`, so a controller
can return it directly:

```php
// GET /api/tasks?page=2
public function index(int $page = 1, string $q = ''): Paginator      // use Phpn\Paginator;
{
    return Task::query()->search('title', $q)->latest()->paginate(page: $page, perPage: 20);
}
```

```json
{"data": [{"id": 25, "title": "…"}, …], "page": 2, "perPage": 20, "total": 45, "lastPage": 3}
```

| Property / method | Meaning |
|---|---|
| `data` | the models (or rows) of this page; `with()` relations are loaded |
| `page`, `perPage` | the requested page (values below 1 become 1) and size |
| `total`, `lastPage` | rows matching the query; last page number (at least 1) |
| `hasMore()`, `count()` | there is a page after this one; items on this page |
| `toArray()` | the JSON shape as an array |

A page after the last one has empty `data` (and skips the page query); an empty result is
`{"data": [], "page": 1, "perPage": 20, "total": 0, "lastPage": 1}`.

### Validation

`const RULES` lists the rules a model must satisfy, in the same syntax as `$r->validate()`, form requests and
`form()` (one engine: `validate_rules()`). `save()`, `create()` and `update()` check them before writing and throw
`Phpn\Http\HttpError` with status 422 — the server turns it into the usual response:

```php
class Task extends Model
{
    const RULES = ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];

    public string $title = '';
    public string $priority = 'normal';
    public string $due = '';
}
```

```json
422 {"error": "Validation failed", "errors": {"title": "title is required"}}
```

The rules see the model's current values (properties not given keep their defaults). An empty value (`null`, `''`)
is checked only by `required`; `nullable` just documents that. Nothing is written when validation fails.

| Method | Meaning |
|---|---|
| `$task->validate()` | check `RULES` without throwing: `true` / `false` |
| `$task->errors()` | `field => message` from the last `validate()` / `save()` (`[]` when valid) |
| `$e->errors()` | the same map on the thrown `HttpError` (`$e->data['errors']`) |

Outside a server (a desktop app, a script) catch `HttpError` or call `validate()` first.

### Mass assignment

`create($array)`, `fill($array)` and `update($array)` take only the columns a model allows, so request data can be
passed straight in:

```php
const FILLABLE = ['title', 'priority', 'due', 'done'];   // only these columns
const GUARDED = ['id', 'owner_id'];                       // or: every column except these (used when FILLABLE is empty)
```

```php
$task->update($r->all());          // {"title": "x", "id": 1, "created": 0} — id and created are ignored
Task::create($req->validated());   // a form request's cleaned fields
```

- The default is `GUARDED = ['id']`: without `FILLABLE`, every column except `id` is fillable.
- Unknown keys (no such property) are always ignored.
- Trusted code bypasses the filter: named constructor arguments (`new Task(done: true)`), property assignment,
  `forceFill([...])` and the foreign key a relation sets (`$project->tasks()->create([...])`).
- `Task::fillable($data)` returns the part of `$data` that mass assignment would keep.

## Migrations

Schema changes live in `database/migrations/`, one class per file. Files run in name order (the name starts with a
date), each exactly once; applied names are stored in the `migrations` table. **Pending migrations run automatically
when the database is opened** — on the server, in a desktop or Android app, in the browser and in `phpn test` —
so an installed app upgrades its own database.

```bash
phpn make:migration create_tasks_table      # database/migrations/2026_12_04_081500_create_tasks_table.php
phpn make:migration add_due_to_tasks_table
```

```php
<?php

use Phpn\Migration;
use Phpn\Web\Db;

class CreateTasksTable extends Migration
{
    public function up(Db $db): void
    {
        $db->table('tasks', id: 'pk', title: 'text', done: 'bool = false', created: 'now',
            priority: "text = 'normal'", due: "text = ''");
    }

    public function down(Db $db): void
    {
        $db->drop('tasks');
    }
}
```

`up()` runs in a transaction. `$db->table()` (column types above), `$db->drop()` and `$db->sql()` are available.
`make:migration add_<column>_to_<table>_table` creates a migration that adds a text column and drops it in `down()`.

### Commands

Migrations can also be applied by hand, without starting the app or the server:

```bash
phpn migrate                    # run pending migrations (one batch)
phpn migrate:status             # every migration: batch number and Ran / Pending
phpn migrate:rollback           # undo the last batch (calls down() in reverse order)
phpn migrate path/to/project --db /var/lib/tasks.db
```

```
Database: tasks.db
Migration                                  Batch  Status
2026_12_04_000001_create_tasks_table       1      Ran
2026_12_04_080718_add_tags_to_tasks_table         Pending

1 ran, 1 pending.
```

The project is the given directory or the nearest one with `phpn.json`. The database is `--db` (relative to the
current directory; a DSN such as `pgsql:...` works too), otherwise `PHPN_DB`, otherwise the `db: '...'` argument of
`new Server(...)` in `server.php`, otherwise `app.db` — the last three relative to the project directory (the server
and `db()` open their file relative to the directory they are started in, normally the project root). The command
compiles a small program with the project's migrations, so `up()`/`down()` run exactly as in the app. A failed
migration prints its name and the error and exits with code 1; the migrations before it stay applied.

From code: `Phpn\Migrator::migrate(db())`, `Phpn\Migrator::rollback(db())`, `Phpn\Migrator::status(db())`
(list of `['name' => ..., 'batch' => ?int, 'file' => bool]`).

## PDO

Full `PDO` / `PDOStatement`: prepare, bind (including `bindParam`), fetch modes, transactions, `ERRMODE`, SQLSTATE.

| DSN | Library | Platform |
|---|---|---|
| `sqlite:file.db` | libsqlite3 | all |
| `pgsql:host=…;dbname=…` | libpq (real prepared statements, `$1`) | native |
| `mysql:host=…;dbname=…` | libmariadb (utf8mb4) | native |

The driver is chosen from the DSN prefix, and only the required library is linked. Results are compared against real PHP
(on PostgreSQL 16 and MariaDB servers).
