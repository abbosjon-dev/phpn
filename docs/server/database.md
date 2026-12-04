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
| `search('column', 'text')` | `LIKE` (empty text — no condition) |
| `orderBy('column', 'desc')`, `latest()`, `oldest()` | ordering |
| `limit(n, offset)`, `page(n, per: 20)` | pagination |
| `all()`, `first()`, `find($id)`, `findOrFail($id)` | reading (`findOrFail` → 404) |
| `count()`, `exists()`, `pluck('column')` | aggregates |
| `create(...)`, `update($id, ...)`, `delete($id)` | writing |

Raw SQL: `db()->sql('SELECT … WHERE id = ?', [$id])`. Transactions: `db()->transaction(fn () => …)`.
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

Relations are plain queries run when the method is called: there is no eager loading and no caching (in a loop
over many rows each call is one query). Relation methods are ordinary methods, so they are not part of
`toArray()` / JSON output. The return type `ModelQuery` is `Phpn\ModelQuery` (`use Phpn\ModelQuery;`).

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
