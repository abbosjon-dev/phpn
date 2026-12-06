# Database

## db()

A compact API over SQLite (in apps and on the server), PostgreSQL and MySQL / MariaDB (on the server — see
[Connections](#connections)). The schema is declared with `table()` and created
automatically — columns added later are applied with an automatic `ALTER TABLE` — or, for real projects, with the
Laravel-style [schema builder](#schema-builder) (`Schema::create('tasks', function (Blueprint $t) { ... })`) in
[migrations](#migrations).

```php
db()->table('tasks', id: 'pk', title: 'text', done: 'bool = false', created: 'now', priority: "text = 'normal'", due: "text = ''");

$t = db()->tasks->create(title: 'Buy bread');
db()->tasks->update($t['id'], done: true);
db()->tasks->where('done', false)->latest()->page(2)->all();
db()->tasks->delete($id);
```

| Column type | SQLite | PostgreSQL | MySQL |
|---|---|---|---|
| `pk` | `INTEGER PRIMARY KEY AUTOINCREMENT` | `BIGSERIAL PRIMARY KEY` | `BIGINT AUTO_INCREMENT PRIMARY KEY` |
| `int` | `INTEGER` | `BIGINT` | `BIGINT` |
| `bool` | `BOOLEAN` (comes back as `true/false` in PHP) | `BOOLEAN` | `TINYINT(1)` |
| `float` | `REAL` | `DOUBLE PRECISION` | `DOUBLE` |
| `json` | `JSON TEXT` (arrays are encoded automatically) | `JSONB` | `JSON` |
| `?text` | nullable | | |
| `text` | `TEXT` | `TEXT` | `TEXT` |
| `now` | `TIMESTAMP`: creation time (unix seconds) | `BIGINT` | `BIGINT` |
| `?now` | nullable `TIMESTAMP` the code fills (model `created_at` / `updated_at` / `deleted_at`) | `BIGINT NULL` | `BIGINT NULL` |
| `type = value` | default value | | |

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
| `insert([...])`, `insert([[...], [...]])` | insert rows as they are (no read back — e.g. a table without `id`) |
| `join('users', 'users.id', '=', 'posts.user_id')`, `leftJoin(...)`, `select('posts.*', 'users.name as author')` | joins; after a join, plain column names in `where` / `orderBy` mean the main table's (`'users.name'` for others) |

The full list — nested conditions, joins with closures, subqueries, `groupBy` / `having`, unions, `Db::raw()`,
aggregates, `chunk()` / `lazy()`, cursor pagination, `upsert()`, `increment()`, JSON paths (`meta->lang`) and
locks — is in [Query builder](query-builder.md).

Raw SQL: `db()->sql('SELECT … WHERE id = ?', [$id])`. Transactions: `Db::transaction(fn () => …)` — see
[Transactions](#transactions).
`db()->queryCount` counts the statements run through `sql()` and the query builder (handy in tests).
Database: `new Server(db: 'x.db')` on the server, otherwise `PHPN_DB`, `DATABASE_URL` / `DB_*` or `app.db` in the
current directory (see [Connections](#connections)).
Column types are kept in the declared SQL type, so values are cast correctly even when the table was created by an
earlier run or a migration.

## Connections

```php
Db::connect('app.db');                                              // SQLite file (also 'sqlite::memory:')
Db::connect('pgsql:host=127.0.0.1;dbname=shop', 'app', 'secret');   // a PDO DSN
Db::connect('postgres://app:secret@db.internal:5432/shop?sslmode=require');
Db::connect('mysql://app:secret@127.0.0.1:3306/shop');              // also mariadb://
Db::connect($dsn, read: 'pgsql:host=replica;dbname=shop');          // a read replica
new Server(db: 'pgsql://app:secret@127.0.0.1/shop');
```

`Db::connect()` opens the default connection (`db()`, models, `Schema`) and runs the pending
[migrations](#migrations). Without an explicit database, `new Server()` and `db()` use, in order: `PHPN_DB`,
`DATABASE_URL` (or `DB_URL`), `DB_CONNECTION` (`sqlite`, `pgsql`, `mysql`) with `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
`DB_USERNAME`, `DB_PASSWORD`, then the `db:` argument / `app.db`. `Db::parseDsn($url)` and `Db::envDsn()` show the
resulting PDO DSN.

| Behaviour | Details |
|---|---|
| One connection per worker | each process opens one connection and keeps it for every request; a worker forked by `new Server(workers: 4)` opens its own (the parent's socket is never shared or closed) |
| Reconnect | a lost connection (server restart, idle timeout, `server has gone away`) is reopened and the statement run again — once, and only outside a transaction (inside one the error is thrown). `Db::beginTransaction()` also reconnects. `$db->reconnects` counts them; `$db->ping()` checks |
| End of request | the server rolls back a transaction a request left open (`$db->afterRequest()`) |
| Read replica | `DB_READ_HOST=10.0.0.2` (the same DSN with another host) or `read:`: query-builder `SELECT`s and `Db::select()` go to the replica, except inside a transaction; writes and `db()->sql()` always use the primary |
| Statement cache | PostgreSQL / MySQL: prepared statements are kept per connection (64 by default, `$db->statementCache`; `0` turns it off) and reused for the same SQL; schema changes clear it |
| Session settings | SQLite: `PRAGMA foreign_keys = ON`; MySQL: `ANSI_QUOTES` (so `"identifiers"` work everywhere) |

`Db::select($sql, $bindings)`, `Db::statement($sql, $bindings)` and `Db::scalar($sql, $bindings)` run raw SQL on the
default connection.

The PostgreSQL and MySQL client libraries are linked when the source contains a DSN literal (`'pgsql:...'`,
`'mysql://...'`). When the DSN only comes from the environment, list the drivers in `phpn.json`
(`"pdo": ["pgsql"]`) or set `PHPN_PDO=pgsql,mysql` for the build.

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
$all  = Task::all();                                    // Collection of Task (collections.md)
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
A model is `JsonSerializable`: a controller can return `Task`, `?Task` or a `Collection` of them (or an
[API resource](resources.md)) and the response is JSON (`POST` → 201).

`get()`, `all()` and relations read as properties return a [`Phpn\Collection`](collections.md): iterable, countable,
indexable (`$tasks[0]`) and JSON-serializable, with `map`, `filter`, `pluck`, `groupBy`, `sum` ... (`->all()` gives
the plain array).

`make:model Name` creates `app/Models/Name.php`; `-m`, `-f`, `-s`, `-c`, `-r` add a migration, factory, seeder,
controller or a JSON API controller with an [API resource](resources.md) (`-a`: all of them).

More: [relations and eager loading](relations.md) (constraints, `withCount`, `whereHas`),
[scopes, soft deletes and serialization](model-features.md), [pagination](pagination.md).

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
$project->tasks()->get();                               // Collection of Task
$project->tasks()->where('done', false)->latest()->count();
$project->tasks()->create(title: 'Deploy');             // project_id is filled in
$task->project()?->name;                                // null when project_id is 0 or the row is gone
```

| Method | Returns | Keys (defaults) |
|---|---|---|
| `hasMany(Class, foreignKey, localKey)` | `ModelQuery` (chain `where`, `latest`, `count`, `create` …) | `foreignKey` = `<this model>_id`, `localKey` = `id` |
| `hasOne(Class, foreignKey, localKey)` | `?Class` (first match) | as `hasMany` |
| `belongsTo(Class, foreignKey, ownerKey)` | `?Class` | `foreignKey` = `<related model>_id`, `ownerKey` = `id` |
| `belongsToMany(...)` | `ModelQuery` | see [many-to-many](#many-to-many) |
| `hasManyThrough(...)`, `hasOneThrough(...)` | `ModelQuery`, `?Class` | see [has-many-through](#has-many-through) |
| `morphMany`, `morphOne`, `morphTo`, `morphToMany`, `morphedByMany` | | see [polymorphic relations](#polymorphic-relations) |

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
| `Model::with('a', 'b.c')`, `->with(...)` on a query | load relations in `get()`, `first()`, `find()`, `paginate()`; `with(['a' => fn ($q) => ...])` constrains them ([more](relations.md#constraints)) |
| `$model->tasks` | the relation: a `Collection` (hasMany) or `?Model` (hasOne / belongsTo); loaded on first access if `with()` did not, then cached |
| `$model->relation('tasks')` | the same as a method call |
| `$model->load('tasks', 'brief')` | (re)load relations for one model, returns the model; `loadMissing()`, `loadCount()`; also on a `Collection` |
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

### Many-to-many

`belongsToMany()` links two models through a pivot table. By default the pivot table is both model names in
snake_case singular, in alphabetical order (`Post` + `Tag` → `post_tag`, `AudioTrack` + `Tag` → `audio_track_tag`)
with the columns `post_id` and `tag_id`:

```php
class Post extends Model
{
    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->withPivot('note')->withTimestamps()->orderBy('name');
    }
}

class Tag extends Model
{
    public function posts(): ModelQuery
    {
        return $this->belongsToMany(Post::class);          // the same post_tag table
    }
}

// custom table and keys: belongsToMany(Class, table, foreignPivotKey, relatedPivotKey, parentKey, relatedKey)
public function roles(): ModelQuery
{
    return $this->belongsToMany(Role::class, 'memberships', 'member_id', 'group_id')->withPivot('level');
}
```

```php
Schema::create('post_tag', function (Blueprint $t) {
    $t->foreignId('post_id')->constrained()->cascadeOnDelete();
    $t->foreignId('tag_id')->constrained()->cascadeOnDelete();
    $t->string('note')->nullable();
    $t->timestamps();                                     // for withTimestamps()
    $t->primary(['post_id', 'tag_id']);
});
```

```php
$post->tags;                                             // Collection of Tag (loaded once, cached)
$post->tags()->where('name', 'like', 'p%')->count();     // a ModelQuery: where, orderBy, find, paginate ...
$post->tags[0]->pivot->note;                             // the pivot row: post_id, tag_id + withPivot / timestamps
Post::with('tags')->get();                               // eager loading: one joined query for all posts
Tag::with('posts.tags')->get();                          // nested

$post->tags()->attach($tagId);                           // also: [1, 2], $tag, [1 => ['note' => 'x'], 2]
$post->tags()->attach([1, 2], ['note' => 'bulk']);       // attributes for every new row
$post->tags()->detach(3);                                // [3, 4], $tag; detach() — all; returns rows removed
$post->tags()->sync([1, 2, 3]);                          // exactly these: ['attached' => [...], 'detached' => [...], 'updated' => [...]]
$post->tags()->sync([1 => ['note' => 'x'], 2]);          // with pivot attributes (an existing link is updated)
$post->tags()->syncWithoutDetaching([4]);
$post->tags()->toggle([1, 5]);                           // ['attached' => [5], 'detached' => [1]]
$post->tags()->updateExistingPivot(1, ['note' => 'y']);
$post->tags()->create(name: 'new');                      // inserts the tag and links it
$post->tags()->wherePivot('note', 'x')->get();           // a condition on the pivot table
```

| API | Meaning |
|---|---|
| `->withPivot('a', 'b')` | extra pivot columns in `->pivot` (the two keys are always there) |
| `->withTimestamps()` | `attach()` / `sync()` fill the pivot's `created_at` / `updated_at` (unix seconds), `updateExistingPivot()` updates `updated_at`; both appear in `->pivot` |
| `->wherePivot('col', ...)` | condition on a pivot column (same arguments as `where`) |
| `->pivotRelation()` | the pivot table definition (`table`, `foreignPivotKey`, `relatedPivotKey` ...) |

The related rows are read with one `INNER JOIN` of the pivot table; the pivot columns come back as
`pivot_<column>` and are moved into `$model->pivot` (a `Phpn\Pivot`; `$tag->pivot` is `null` for a model not loaded
through a many-to-many relation). `->pivot` is part of `toArray()` / JSON, like Laravel. Soft-deleted related models
are skipped (`->withTrashed()` includes them) — their pivot rows stay. `attach` / `detach` / `sync` / `toggle` only
change the pivot table.

### Has-many-through

`hasManyThrough()` reaches rows through an intermediate model; `hasOneThrough()` returns the first one:

```php
class Country extends Model
{
    // countries -> users.country_id -> posts.user_id
    public function posts(): ModelQuery
    {
        return $this->hasManyThrough(Post::class, User::class);
    }
}

class Mechanic extends Model
{
    // mechanics -> cars.mechanic_id -> owners.car_id
    public function carOwner(): ?Owner
    {
        return $this->hasOneThrough(Owner::class, Car::class);
    }
}

// all keys: hasManyThrough(Related, Through, firstKey, secondKey, localKey, secondLocalKey)
//   firstKey: the column of the intermediate table that points here (country_id)
//   secondKey: the column of the related table that points at the intermediate one (user_id)
return $this->hasManyThrough(Post::class, User::class, 'country_id', 'user_id', 'id', 'id')->latest();
```

```php
$country->posts;                                    // Collection of Post
$country->posts()->where('title', 'like', '%a%')->count();
Country::with('posts', 'carOwner')->get();          // eager loading: one joined query per relation
```

The related rows are read with one `INNER JOIN` of the intermediate table. When the intermediate model uses soft
deletes, rows reached through a trashed one are skipped (`->withTrashed()` applies to the related model's own
`deleted_at`).

### Polymorphic relations

A model can belong to more than one kind of owner: a comment of a post or of a video. The `*_type` column holds
which model, the `*_id` column its key. `$t->morphs('commentable')` creates both (plus an index);
`$t->nullableMorphs('imageable')` makes them nullable, `$t->dropMorphs('commentable')` removes them:

```php
Schema::create('comments', function (Blueprint $t) {
    $t->id();
    $t->string('body');
    $t->morphs('commentable');            // commentable_type VARCHAR, commentable_id BIGINT, index
});
```

```php
class Post extends Model
{
    public function comments(): ModelQuery
    {
        return $this->morphMany(Comment::class, 'commentable');      // commentable_type = Post, commentable_id = id
    }

    public function image(): ?Image
    {
        return $this->morphOne(Image::class, 'imageable');
    }

    public function tags(): ModelQuery
    {
        return $this->morphToMany(Tag::class, 'taggable');            // pivot: taggables (tag_id, taggable_id, taggable_type)
    }
}

class Comment extends Model
{
    public string $commentable_type = '';
    public int $commentable_id = 0;

    public function commentable(): ?Model
    {
        return $this->morphTo();            // the columns come from the method name; or morphTo('commentable', 'type_col', 'id_col')
    }
}

class Tag extends Model
{
    public function posts(): ModelQuery
    {
        return $this->morphedByMany(Post::class, 'taggable');
    }

    public function videos(): ModelQuery
    {
        return $this->morphedByMany(Video::class, 'taggable');
    }
}
```

```php
$post->comments()->create(body: 'Nice');            // sets commentable_type and commentable_id
$comment->commentable;                              // Post or Video (null when the type / id is empty)
Comment::with('commentable')->get();                // one query for the comments + one per owner type
Comment::with('commentable.comments')->get();       // nested: loaded per owner class
$post->tags()->attach([1, 2]);                      // attach / detach / sync / toggle / withPivot as belongsToMany
Tag::with('posts', 'videos')->get();
```

By default `*_type` stores the class name (`App\Models\Post`). A morph map stores short names instead — keep the
map stable once rows are written:

```php
Model::morphMap(['post' => Post::class, 'video' => Video::class]);   // e.g. in the bootstrap code of server.php
Post::morphClass();                       // 'post'  ($post->getMorphClass() too)
Model::getMorphedModel('video');          // 'App\Models\Video' (class names are accepted as well)
```

| Relation | Returns | Default columns |
|---|---|---|
| `morphMany(Related, 'name', type, id, localKey)` | `ModelQuery` | `name_type`, `name_id` on the related table |
| `morphOne(Related, 'name', ...)` | `?Model` | the same |
| `morphTo(name = method, type, id, ownerKey)` | `?Model` | `name_type`, `name_id` on this table |
| `morphToMany(Related, 'name', table, foreignPivotKey, relatedPivotKey, parentKey, relatedKey)` | `ModelQuery` | pivot `names` (plural): `name_id`, `name_type`, `related_id` |
| `morphedByMany(Related, 'name', ...)` | `ModelQuery` | the same pivot, from the other side |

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

`->withLinks()` (the current request's path and query string) or `->withPath('/api/tasks', $query)` adds `from`, `to`
and `links` (`first`, `last`, `prev`, `next` URLs); `$p->url(3)` is the URL of page 3. Without a page
(`paginate(perPage: 20)`) the page comes from the request's `?page=` and the links are added. `simplePaginate()`
skips the count; for long or fast-changing lists, `cursorPaginate(perPage, $cursor)` pages by key instead of offset.
`{$posts->links() nofilter}` renders a pager in a template — see [Pagination](pagination.md).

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

### Timestamps

A model that declares `created_at` / `updated_at` properties gets them filled automatically (unix seconds, like the
`now` column type):

```php
class Post extends Model
{
    public string $title = '';
    public ?int $created_at = null;     // set on insert (unless already given)
    public ?int $updated_at = null;     // set on insert and on every update
}
```

| Write | Sets |
|---|---|
| `Post::create(...)`, `save()` of a new model | `created_at` (if still `null`) and `updated_at` |
| `save()`, `$post->update(...)` | `updated_at` |
| `Post::where(...)->update(...)` | `updated_at` (unless the update sets it itself) |

`const TIMESTAMPS = true` is the default, but only the columns the model **declares as properties** are written —
so models whose tables have no such columns keep working unchanged. `const TIMESTAMPS = false` turns it off even
when the properties exist. The column names are `const CREATED_AT` / `const UPDATED_AT`. In tests, set
`Model::$now = 1700000000;` to freeze the clock (`0` — the real `time()`).

The columns: `$t->timestamps()` in a [schema builder](#schema-builder) migration, or `$db->timestamps('posts')`
(after `$db->table('posts', ...)`), which adds nullable `created_at` / `updated_at` if missing; or declare them
yourself with the `?now` type.

### Soft deletes

With `const SOFT_DELETES = true`, `delete()` only sets `deleted_at` (and `updated_at`); the row stays in the table
but every model query skips it:

```php
class Post extends Model
{
    const SOFT_DELETES = true;

    public string $title = '';
    public ?int $deleted_at = null;
}
```

```php
$post->delete();                        // UPDATE posts SET deleted_at = <now>
$post->trashed();                       // true
Post::all();  Post::find($id);          // trashed rows are not returned (find → null)
Post::withTrashed()->find($id);         // include trashed rows
Post::onlyTrashed()->get();             // only trashed rows
$post->restore();                       // deleted_at = null
$post->forceDelete();                   // DELETE — really removes the row
Post::where('views', 0)->delete();      // soft-deletes the matching rows
Post::onlyTrashed()->where(...)->restore();
Post::onlyTrashed()->forceDelete();     // purge the trash
```

| API | Meaning |
|---|---|
| `Model::withTrashed()`, `->withTrashed()` | trashed rows are included |
| `Model::onlyTrashed()`, `->onlyTrashed()` | only trashed rows |
| `$model->delete()` / `->delete()` on a query | set `deleted_at` (a real `DELETE` without `SOFT_DELETES`) |
| `$model->forceDelete()` / `->forceDelete()` | real `DELETE` (a query deletes trashed rows only after `withTrashed()` / `onlyTrashed()`) |
| `$model->restore()` / `->restore()` | clear `deleted_at` (a query restores its matching trashed rows) |
| `$model->trashed()` | `deleted_at` is set |

The condition is added when the query runs (`deleted_at IS NULL`), so `withTrashed()` can come anywhere in the
chain. It applies to `get`, `first`, `find`, `count`, `exists`, `pluck`, `paginate` and query `update` — and to
relations and eager loading: `$author->posts()`, `Author::with('posts')`, `$comment->post()` (belongsTo returns
`null` for a trashed parent). A relation method can opt in: `return $this->hasMany(Post::class)->withTrashed();`.
`refresh()` and the raw `db()->posts` builder see all rows. The column is `const DELETED_AT`; the model should
declare the property (`public ?int $deleted_at = null;`) so `trashed()` and the JSON output show it.
`$t->softDeletes()` ([schema builder](#schema-builder)) or `$db->softDeletes('posts')` adds the nullable column in a
migration.

### Casts

`const CASTS` converts columns when they are read and when they are assigned through `create()` / `fill()` /
`update()`. Declare such properties as `mixed` (or a matching type):

```php
class Order extends Model
{
    const CASTS = [
        'total' => 'decimal:2',      // "12.50" (a string, exact)
        'paid' => 'bool',
        'meta' => 'array',           // JSON in a text column <-> PHP array
        'qty' => 'int',
        'placed_at' => 'datetime',   // "2026-01-01 00:00:00" (UTC) from unix seconds or a date string; datetime:Y/m/d for a format
        'shipped_on' => 'date',      // "2026-01-03"
        'seen' => 'timestamp',       // unix seconds from a date string
    ];
    public mixed $total = '0.00';
    public mixed $meta = null;
    // ...
}
```

Casts: `array` / `json`, `bool`, `int`, `float`, `string`, `decimal:<places>`, `date`, `datetime[:format]`,
`timestamp`. `null` stays `null`. `datetime` / `date` values are strings for now (store them in a string or date
column; the timestamp columns of `timestamps()` hold unix seconds); `Model::castDateTime()` is the hook that will
return `DateTimeImmutable` objects, and a model can override it. `Model::castValue('decimal:1', '2.25')` applies a
cast by hand.

### Accessors and mutators

```php
class Member extends Model
{
    const HIDDEN = ['password'];
    const APPENDS = ['full_name'];            // accessors included in toArray() / JSON

    public function getFullNameAttribute(): string      // $member->full_name
    {
        return "$this->first_name $this->last_name";
    }

    public function setEmailAttribute(string $v): string // create() / fill() / update(): the value to store
    {
        return strtolower(trim($v));
    }
}
```

An accessor `get<Name>Attribute()` is read as `$model->name` (snake_case); `isset($model->name)` works. A mutator
`set<Name>Attribute($value)` returns the value to store; it runs for mass assignment (`create`, `fill`, `forceFill`,
`update`), not for rows read from the database or for direct property writes.

### Model events

```php
class Article extends Model
{
    const OBSERVERS = [ArticleObserver::class];

    protected static function booted(): void          // once, before the model's first query or save
    {
        static::creating(fn (Article $a) => $a->slug = strtolower(str_replace(" ", "-", $a->title)));
        static::saving(fn (Article $a) => $a->title !== '');   // false cancels the save
        static::deleting(function (Article $a) {
            return $a->status !== 'locked';                     // false cancels the delete
        });
    }
}

class ArticleObserver                       // methods named after the events
{
    public function created(Article $a): void { Log::info("article $a->id"); }
    public function deleted(Article $a): void { ... }
}

Article::observe(new AuditObserver());      // or register at runtime
Article::listen('saved', fn (Article $a) => cache_forget('articles'));
Model::withoutEvents(fn () => Article::create(title: 'Imported'));   // e.g. in seeders
```

| Event | When | `false` cancels |
|---|---|---|
| `saving` → `creating` → (INSERT) → `created` → `saved` | `save()` / `create()` of a new model | `saving`, `creating` |
| `saving` → `updating` → (UPDATE) → `updated` → `saved` | `save()` / `update()` of an existing model | `saving`, `updating` |
| `deleting` → `deleted` | `delete()` (soft or real), `forceDelete()` | `deleting` |
| `restoring` → `restored` | `restore()` | `restoring` |

A cancelled `save()` leaves the model unsaved (`id` stays 0 for a new one); a cancelled `delete()` returns `false`.
Changes a `creating` / `saving` listener makes to the model are written. Query-level `update()` / `delete()`
(`Article::where(...)->delete()`) run one statement and fire no events. `Article::flushEventListeners()` removes the
listeners (tests).

### Scopes

```php
class Article extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('visible', fn (ModelQuery $q) => $q->where('hidden', false));   // every query
    }

    public function scopeStatus(ModelQuery $q, string $status): void   // local scope: Article::status('published')
    {
        $q->where('status', $status);                                  // change $q in place, or return a query
    }

    public function scopePopular(ModelQuery $q): ModelQuery
    {
        return $q->where('views', '>=', 10);
    }
}

Article::status('published')->popular()->latest()->get();
Article::query()->when($onlyPopular, fn (ModelQuery $q) => $q->popular());
Article::query()->withoutGlobalScope('visible')->count();
Article::query()->withoutGlobalScopes()->get();
```

A global scope can also be a class implementing `Phpn\Scope`, listed in `const GLOBAL_SCOPES` — see
[Scopes, soft deletes and serialization](model-features.md#global-scopes).

Global scopes and soft deletes are applied when the query runs, around the whole `WHERE` (an `orWhere()` cannot
bypass them), and also to aggregates, `paginate()`, `find()`, `update()` and `delete()` on queries.

## Transactions

```php
use Phpn\Web\Db;

$order = Db::transaction(function () use ($cart) {
    $order = Order::create(total: $cart->total());
    foreach ($cart->items as $item) {
        $order->items()->create(product_id: $item->id, qty: $item->qty);
    }
    return $order;                      // the transaction's return value
});
```

`Db::transaction($fn)` commits when `$fn` returns and rolls back and rethrows when it throws. The callback gets the
connection as an optional argument (`function (Db $db) { ... }`). It runs on the default connection (`db()`); pass
another one as the second argument: `Db::transaction($fn, $otherDb)`. `db()->transaction(...)` works too.

Nested transactions use `SAVEPOINT`s: an inner `Db::transaction()` that fails rolls back only its own changes, and
the outer one can catch the exception and carry on; when the outer one fails, everything — including inner parts
that "committed" — is rolled back.

| API | Meaning |
|---|---|
| `Db::transaction(fn, ?db)` | run in a transaction (nested → savepoint) |
| `Db::beginTransaction()`, `Db::commit()`, `Db::rollBack()` | manual control; nest the same way; `commit` / `rollBack` without an open transaction throw `RuntimeException` |
| `Db::transactionLevel()` | open levels (0 — none) |

Migrations run each `up()` / `down()` in a transaction, so `Db::transaction()` inside a migration is a savepoint.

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

use Phpn\Blueprint;
use Phpn\Migration;
use Phpn\Schema;
use Phpn\Web\Db;

class CreateTasksTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->string('title', 200);
            $t->boolean('done')->default(false);
            $t->string('priority', 10)->default('normal');
            $t->date('due')->nullable();
            $t->timestamps();
        });
    }

    public function down(Db $db): void
    {
        Schema::dropIfExists('tasks');
    }
}
```

`up()` and `down()` run in a transaction (on PostgreSQL and SQLite the schema change is undone with it when they
fail; MySQL commits DDL statements immediately), and `Schema` runs on the migrated connection. `down()` undoes
`up()`: `migrate:rollback`, `migrate:reset` and `migrate:refresh` call it. The [schema builder](#schema-builder)
is described below. The older compact API still works: `$db->table()` (column types above), `$db->drop()` and
`$db->sql()`, plus `$db->timestamps('tasks')` (nullable `created_at`, `updated_at`) and `$db->softDeletes('tasks')`
(nullable `deleted_at`) for [timestamps](#timestamps) and [soft deletes](#soft-deletes) — call them after
`$db->table()`; they add the columns when missing, so they also work on an existing table:

```php
$db->table('posts', id: 'pk', title: 'text');
$db->timestamps('posts');
$db->softDeletes('posts');
// or inline: $db->table('posts', id: 'pk', title: 'text', created_at: '?now', updated_at: '?now', deleted_at: '?now');
```
`make:migration` writes `up()` and `down()` from the name:

| Name | `up()` | `down()` |
|---|---|---|
| `create_<table>_table` | `Schema::create()` (`id`, `name`, `timestamps`) | `Schema::dropIfExists()` |
| `add_<column>_to_<table>_table` | adds a nullable string column | drops it |
| `drop_<column>_from_<table>_table` | `dropColumn()` | adds it back (nullable) |
| any other name with `_<table>_table` / `_to_<table>` / `_in_<table>` (`change_title_in_posts_table`) | an empty `Schema::table()` with `change()` / `renameColumn()` hints | the same, to fill in |

### Schema builder

`Phpn\Schema` and `Phpn\Blueprint` (`lib/Schema.php`) — the Laravel schema builder:

```php
Schema::create('posts', function (Blueprint $t) {
    $t->id();
    $t->foreignId('user_id')->constrained()->cascadeOnDelete();   // users.id; deleting a user deletes the posts
    $t->string('title', 200);
    $t->string('slug')->unique();
    $t->text('body')->nullable();
    $t->integer('views')->default(0);
    $t->boolean('published')->default(false);
    $t->json('meta')->nullable();
    $t->timestamps();
    $t->softDeletes();
    $t->index(['user_id', 'created_at']);
});

Schema::table('posts', function (Blueprint $t) {
    $t->float('rating')->default(0);
    $t->string('category', 50)->nullable()->index();
    $t->renameColumn('body', 'content');
    $t->dropColumn('views');
    $t->dropUnique(['slug']);                 // by columns (default name) or by name
});

Schema::hasTable('posts');  Schema::hasColumn('posts', 'slug');  Schema::hasColumns('posts', ['a', 'b']);
Schema::getColumnListing('posts');  Schema::rename('posts', 'articles');  Schema::drop('x');  Schema::dropIfExists('x');
Schema::getTableListing();  Schema::dropAllTables();
```

| Column | SQLite | PostgreSQL | MySQL | Read back as |
|---|---|---|---|---|
| `id()`, `bigIncrements(c)`, `increments(c)` | `INTEGER PRIMARY KEY AUTOINCREMENT` | `BIGSERIAL` / `SERIAL PRIMARY KEY` | `BIGINT` / `INT UNSIGNED AUTO_INCREMENT` | int |
| `string(c, 255)`, `char(c, 255)` | `VARCHAR(n)`, `CHAR(n)` | same | same | string |
| `text`, `mediumText`, `longText` | `TEXT` | `TEXT` | `TEXT`, `MEDIUMTEXT`, `LONGTEXT` | string |
| `integer`, `bigInteger`, `smallInteger`, `tinyInteger` | `INTEGER` | `INTEGER`, `BIGINT`, `SMALLINT` | `INT`, `BIGINT`, `SMALLINT`, `TINYINT` | int |
| `unsignedInteger`, `unsignedBigInteger`, `foreignId(c)`, `foreignIdFor(User::class)` | `INTEGER` | `INTEGER` / `BIGINT` | `… UNSIGNED` | int |
| `float`, `double`, `decimal(c, 8, 2)` | `REAL`, `DECIMAL(8, 2)` | `REAL`, `DOUBLE PRECISION`, `DECIMAL` | `FLOAT`, `DOUBLE`, `DECIMAL` | float |
| `boolean` | `BOOLEAN` | `BOOLEAN` | `TINYINT(1)` | bool |
| `timestamp`, `dateTime`, `timestamps()`, `softDeletes()` | `TIMESTAMP` | `BIGINT` | `BIGINT` | int (unix seconds) |
| `date`, `time` | `DATE`, `TIME` | same | same | string |
| `json` | `JSON TEXT` | `JSONB` | `JSON` | array |
| `uuid`, `enum(c, ['a', 'b'])` | `CHAR(36)`, `VARCHAR(255) CHECK (...)` | `UUID`, `VARCHAR(255) CHECK (...)` | `CHAR(36)`, `ENUM(...)` | string |

Timestamps are unix seconds, as [`Phpn\Model`](#timestamps) writes them — not SQL dates. Columns are `NOT NULL`
unless `->nullable()` (as in Laravel: give a `->default()` or always set the value).

| Modifier | Meaning |
|---|---|
| `->nullable()`, `->default($value)` | `NULL` allowed; default (`true`/`false`, numbers, strings, arrays → JSON, `null`) |
| `->useCurrent()` | `timestamp()` defaults to the insert time (not in `Schema::table()` on SQLite) |
| `->unique()`, `->index()`, `->primary()` | an index on this column |
| `->unsigned()` | MySQL `UNSIGNED` |
| `->constrained(table = '', column = 'id')` | foreign key; the table comes from the column name (`user_id` → `users`, `category_id` → `categories`) |
| `->references('id')->on('users')` | the same, spelled out |
| `->cascadeOnDelete()`, `->nullOnDelete()`, `->restrictOnDelete()`, `->cascadeOnUpdate()`, `->onDelete('set null')` | foreign key actions |

| Blueprint | Meaning |
|---|---|
| `unique(cols, name)`, `index(cols, name)`, `primary(cols)` | indexes (default names: `posts_slug_unique`, `posts_user_id_created_at_index`) |
| `foreign(cols, name)->references(...)->on(...)` | a foreign key on existing columns |
| `dropColumn('a', 'b')`, `dropTimestamps()`, `dropSoftDeletes()`, `renameColumn(from, to)` | change a table (`Schema::table`) |
| `dropIndex(name or cols)`, `dropUnique(...)`, `dropForeign(...)` | drop an index / a foreign key |
| `morphs('name')`, `nullableMorphs('name')`, `dropMorphs('name')` | `name_type` + `name_id` and their index, for [polymorphic relations](#polymorphic-relations) |

#### Changing columns

```php
Schema::table('books', function (Blueprint $t) {
    $t->renameColumn('pages', 'page_count');
    $t->dropColumn('isbn');                              // its indexes (and, on MySQL, its foreign keys) go too
    $t->string('title', 200)->change();                  // new type / length
    $t->decimal('rating', 4, 1)->default(0)->change();   // the full new definition: type, nullable, default
    $t->dropForeign(['author_id']);
    $t->foreign('editor_id')->references('id')->on('users');
});
```

`->change()` redefines an existing column: PostgreSQL gets `ALTER COLUMN ... TYPE ... USING`, `SET/DROP NOT NULL`
and `SET/DROP DEFAULT`, MySQL `MODIFY`. Give the complete definition (a column that was nullable stays nullable only
with `->nullable()`).

SQLite cannot alter columns in place, so `change()`, `dropForeign()`, a new foreign key on an existing column, a new
primary key and `dropColumn()` of a column with an index or foreign key **rebuild the table**: phpn creates the new
table, copies the rows, drops the old one, renames the new one and recreates the indexes, with foreign key checks off
meanwhile and `PRAGMA foreign_key_check` afterwards (a migration whose data breaks a new foreign key fails and is
rolled back). Renames, new columns and plain drops use `ALTER TABLE`. Foreign keys are enforced (`Db` turns on
`PRAGMA foreign_keys`); a `NOT NULL` column added to a table needs a default; `VARCHAR` lengths are not checked.

The statements are generated for the connection's driver: `sqlite`, `pgsql` or `mysql`
(`Db::connect('pgsql:host=…;dbname=…', 'user', 'secret')`; on MySQL the connection uses `ANSI_QUOTES`, so the query
builder's `"identifiers"` work there too). `Schema::toSql('posts', fn (Blueprint $t) => …, 'pgsql')` returns them
without running anything (`false` as the fourth argument: the `Schema::table()` statements). `Schema::$db` selects
another connection (the default is `db()`; migrations set it to the migrated one).

### Commands

Migrations can also be applied by hand, without starting the app or the server:

```bash
phpn migrate                    # run pending migrations (one batch)
phpn migrate --step             # ... each in its own batch (so rollback --step=1 undoes exactly one)
phpn migrate:status             # every migration: batch number and Ran / Pending
phpn migrate:rollback           # undo the last batch (calls down() in reverse order)
phpn migrate:rollback --step=2  # undo the last 2 migrations, whatever their batches
phpn migrate:reset              # undo every migration (down(), newest first)
phpn migrate:refresh            # reset, then migrate again (--seed: then the seeders)
phpn migrate:fresh              # drop every table and run all migrations again (--seed: then the seeders)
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

Each `phpn migrate` run is one batch (the `batch` column of the `migrations` table); a rollback undoes the newest
batch. `fresh` drops the tables without calling `down()`; `refresh` calls every `down()` first.

From code (each returns the migration names it ran or undid): `Migrator::migrate(db())`, `Migrator::migrate(db(), step: true)`,
`Migrator::rollback(db())`, `Migrator::rollback(db(), 2)`, `Migrator::reset(db())`, `Migrator::refresh(db())`,
`Migrator::fresh(db())`, `Migrator::lastBatch(db())`, and `Migrator::status(db())` (a list of
`['name' => ..., 'batch' => ?int, 'file' => bool]`).

## Factories and seeders

### Factories

A factory builds models with fake attributes — for tests and demo data. One class per model in
`database/factories/` (`phpn make:factory Post`), named after the model (`PostFactory` → `App\Models\Post`;
otherwise set `protected string $model = Post::class;`):

```php
<?php

namespace Database\Factories;

use App\Models\User;
use Phpn\Factory;

class PostFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),                 // a factory: creates a user for every post (unless for() is used)
            'title' => fake()->sentence(3),               // $this->faker->sentence(3) works too
            'body' => fake()->paragraph(),
            'published' => fake()->boolean(70),
            'status' => fn (array $a) => $a['published'] ? 'live' : 'draft',   // computed from the other attributes
        ];
    }

    public function published(): static                 // a named state
    {
        return $this->state(['published' => true]);
    }

    public function configure(): static                  // callbacks for every use
    {
        return $this->afterCreating(fn (Post $p) => $p->tags()->attach(1));
    }
}
```

```php
$post = Post::factory()->create();                                   // saved
$posts = Post::factory()->count(3)->make();                          // list of unsaved models
Post::factory(3)->create(['user_id' => $user->id]);                  // attributes override everything
Post::factory()->published()->create();
Post::factory()->state(fn (array $a) => ['title' => strtoupper($a['title'])])->make();
User::factory()->count(4)->sequence(['admin' => true], ['admin' => false])->create();   // alternates
User::factory()->count(3)->sequence(fn (Sequence $s) => ['name' => "User {$s->index}"])->create();

User::factory()->has(Post::factory()->count(3))->create();          // children (hasMany, hasOne, morphMany, belongsToMany)
User::factory()->hasPosts(3)->hasProfile(['city' => 'Tashkent'])->create();   // the same, by relation name
Post::factory()->count(5)->for($user)->create();                     // belongsTo parent (a model, or a factory created once)
Post::factory()->forUser(['name' => 'Ann'])->create();
Comment::factory()->for($post, 'commentable')->create();             // morphTo: sets commentable_type / _id
Post::factory()->hasAttached(Tag::factory()->count(2), ['note' => 'x'])->create();   // many-to-many with pivot data

Post::factory()->raw();             // the attributes only
Post::factory()->createMany([['title' => 'a'], ['title' => 'b']]);
PostFactory::new()->makeOne();      // PostFactory::times(3)->create()
```

`make()` / `create()` return one model, or a list when `count()` was given (even `count(1)`). Every method returns a
new factory, so a configured one can be reused. `create()` inserts the attributes the factory set (columns it did not
set keep their database defaults), checks the model's `RULES`, then creates the `has()` children, attaches the
`hasAttached()` models and runs `afterCreating()` callbacks (`afterMaking()` runs for `make()` and `create()`).
A model whose factory does not follow the naming convention overrides
`protected static function newFactory(): ?Factory { return LabelFactory::new(); }`.

### Fake data

`fake()` returns a shared `Phpn\Faker` — a small built-in generator (English data, no external library).
`fake()->seed(42)` makes every following value repeatable, also between the native, Android, Windows and web builds
and real PHP:

| Group | Methods |
|---|---|
| people | `name()`, `firstName()`, `lastName()`, `userName()`, `email()` / `safeEmail()` (example.com/.org/.net), `phoneNumber()`, `jobTitle()`, `company()` |
| places | `city()`, `country()`, `streetAddress()`, `postcode()`, `address()` |
| text | `word()`, `words(3, asText: false)`, `sentence(6)`, `sentences(3)`, `paragraph(3)`, `paragraphs(3)`, `text(200)`, `slug(6)` |
| numbers | `numberBetween(min, max)`, `randomDigit()`, `randomDigitNotNull()`, `randomNumber(digits, strict)`, `randomFloat(decimals, min, max)`, `boolean(chanceOfTrue = 50)` |
| choices | `randomElement($items)`, `randomElements($items, n)`, `randomKey($items)`, `shuffleArray($items)`, `shuffleString($s)` |
| patterns | `numerify('###')`, `lexify('????')`, `bothify('##-??')` |
| dates (UTC strings) | `dateTime(max = 'now')` (`Y-m-d H:i:s`), `dateTimeBetween(start, end)`, `date('Y-m-d', max)`, `time('H:i:s', max)`, `iso8601()`, `year()`, `unixTime(max)` — `max` / `start` / `end`: unix seconds or a `strtotime()` string |
| other | `uuid()` (v4), `hexColor()`, `colorName()`, `password(8, 16)`, `url()`, `domainName()` |
| modifiers | `unique()->email()` (never the same value twice; `unique(true)` resets), `optional(0.7)->word()` (null 30% of the time) |

Unlike Laravel's Faker, `dateTime()` and friends return strings (the models store dates as strings or unix seconds).
`new Phpn\Faker(7)` is a separate generator with its own seed.

### Seeders

Seeders fill the database: classes in `database/seeders/` (`phpn make:seeder UserSeeder`) with a `run()` method.
`DatabaseSeeder` is the one that runs by default and usually calls the others:

```php
<?php

namespace Database\Seeders;

use App\Models\User;
use Phpn\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([UserSeeder::class, TagSeeder::class]);   // or $this->call('UserSeeder'), callSilent(...)
        User::factory()->count(10)->hasPosts(3)->create();
    }
}
```

```bash
phpn db:seed                       # DatabaseSeeder
phpn db:seed --class=UserSeeder    # one seeder (short or full class name)
phpn migrate --seed                # pending migrations, then DatabaseSeeder (--seeder=X for another one)
phpn migrate:fresh --seed          # drop every table, run all migrations, seed
```

The commands take the same `[dir]` and `--db` arguments as `phpn migrate` and run the seeding in one transaction.
From code (e.g. a test): `Phpn\Seeder::seed()` or `Phpn\Seeder::seed(UserSeeder::class)`;
`Phpn\Migrator::fresh(db())` drops all tables (`Schema::dropAllTables()`) and migrates again.

Factories and seeders are compiled in like migrations: the bootstrap includes `database/factories/*.php` and
`database/seeders/*.php` (one subdirectory level too) and registers the classes by name, so no runtime autoloader is
needed.

## PDO

Full `PDO` / `PDOStatement`: prepare, bind (including `bindParam`), fetch modes, transactions, `ERRMODE`, SQLSTATE.

| DSN | Library | Platform |
|---|---|---|
| `sqlite:file.db` | libsqlite3 | all |
| `pgsql:host=…;dbname=…` | libpq (real prepared statements, `$1`) | native |
| `mysql:host=…;dbname=…` | libmariadb (utf8mb4) | native |

The driver is chosen from the DSN prefix, and only the required library is linked (a DSN that only comes from the
environment: `"pdo": ["pgsql", "mysql"]` in `phpn.json` or `PHPN_PDO=pgsql` at build time). Results are compared against real PHP
(on PostgreSQL 16 and MariaDB servers).
