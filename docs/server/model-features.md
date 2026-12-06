# Scopes, soft deletes and serialization

Model features beyond columns and relations. The basics (casts, validation, events, transactions) are in
[Database](database.md#models).

## Local scopes

A `scope<Name>(ModelQuery $q, ...$args)` method becomes a query method, statically and on any query or relation:

```php
class Post extends Model
{
    public function scopePublished(ModelQuery $q): void
    {
        $q->where('published', true)->latest('published_at');
    }

    public function scopeBy(ModelQuery $q, int $userId): void
    {
        $q->where('user_id', $userId);
    }
}

Post::published()->paginate();
Post::by(3)->published()->count();
$tag->posts()->published()->get();                  // on a relation
Post::query()->when($onlyMine, fn (ModelQuery $q) => $q->by(auth()->id()));
```

## Global scopes

A global scope applies to every query of the model — `get`, `first`, `find`, aggregates, `paginate`, relations, eager
loading, `whereHas` subqueries, query `update()` / `delete()`. Register a closure in `booted()`, or a class
implementing `Phpn\Scope`:

```php
namespace App\Scopes;

use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\Scope;

class ApprovedScope implements Scope
{
    public function apply(ModelQuery $query, Model $model): void
    {
        $query->where('approved', true);
    }
}

class Comment extends Model
{
    const GLOBAL_SCOPES = [ApprovedScope::class];        // registered when the model is first used

    protected static function booted(): void
    {
        static::addGlobalScope('recent', fn (ModelQuery $q) => $q->where('created_at', '>', time() - 86400 * 365));
        // static::addGlobalScope(new ApprovedScope());  — the same as GLOBAL_SCOPES
    }
}

Comment::query()->withoutGlobalScope(ApprovedScope::class)->count();   // a class scope's name is its class
Comment::query()->withoutGlobalScope('recent')->get();
Comment::query()->withoutGlobalScopes()->get();
Comment::hasGlobalScope(ApprovedScope::class);                        // true
```

Scopes wrap the whole `WHERE` (`(scope) AND (your conditions)`), so an `orWhere()` cannot bypass them.

## Soft deletes

`use Phpn\SoftDeletes;` (or `const SOFT_DELETES = true;`) makes `delete()` set `deleted_at` instead of removing the
row; the trait also declares the `?int $deleted_at` property. Migrations add the column with `$t->softDeletes()`.

```php
use Phpn\Model;
use Phpn\SoftDeletes;

class Post extends Model
{
    use SoftDeletes;

    public string $title = '';
}

$post->delete();                     // UPDATE posts SET deleted_at = <now>
$post->trashed();                    // true
Post::count();                       // without trashed rows (relations, eager loading and whereHas too)
Post::withTrashed()->find($id);      // with them
Post::onlyTrashed()->get();          // only them
Post::withTrashed()->withoutTrashed();   // back to the default
$post->restore();
$post->forceDelete();                // a real DELETE
Post::usesSoftDeletes();             // true
```

See [Database → Soft deletes](database.md#soft-deletes) for query-level `delete()` / `restore()` / `forceDelete()`.

## Timestamps

Declared `?int $created_at` / `?int $updated_at` properties are filled with unix seconds by `save()` / `create()` /
`update()` (`const TIMESTAMPS = false` turns it off; `CREATED_AT` / `UPDATED_AT` rename the columns).
`$t->timestamps()` adds both columns in a migration.

| API | Meaning |
|---|---|
| `$model->touch()` | sets `updated_at` to now and saves only that column |
| `Model::$now = 1700000000` | a fixed clock for tests (`0`, the default: the real time) |
| `$model->fresh('user')` | a new instance from the database (null when the row is gone), with relations loaded |
| `$model->refresh()` | reloads this instance |
| `$a->is($b)`, `$a->isNot($b)` | the same row (class and id) |

## Mass assignment

`create($data)`, `fill($data)` and `update($data)` take only `const FILLABLE` columns (or, when it is empty, every
column except `const GUARDED`, default `['id']`), so request data can be passed safely:
`Post::create($r->all())`. `forceFill()` / `createWith(['user_id' => $id], $data)` set guarded columns from code;
named arguments (`Post::create(title: 'x')`) are trusted code. Details: [Database → Mass assignment](database.md#mass-assignment).

## Accessors and mutators

`get<Name>Attribute()` is read as `$model->name` and can be included in JSON with `const APPENDS`;
`set<Name>Attribute($value)` returns the value to store on mass assignment. See
[Database → Accessors and mutators](database.md#accessors-and-mutators).

## Serialization

`toArray()` / `json_encode($model)` include the columns, loaded relations, `withCount()` / aggregate attributes and
appended accessors:

| API | Effect |
|---|---|
| `const HIDDEN = ['password']` | never in the output (columns, relations or appends) |
| `const VISIBLE = ['id', 'name']` | when not empty: only these |
| `const APPENDS = ['full_name']` | accessors added to the output |
| `$model->makeHidden('email')`, `->makeVisible('password')`, `->append('initial')` | for this instance (return it) |
| `$collection->makeHidden(...)` / `makeVisible(...)` / `append(...)` | for every model of a [collection](collections.md) |

```php
return User::with('posts')->get()->makeHidden('email');   // a controller: JSON list without the emails
```

For a JSON shape independent of the table, use [API resources](resources.md).
