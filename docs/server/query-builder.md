# Query builder

`db()->posts` (or `db()->from('posts')`) returns a `Phpn\Web\Query`; every model query (`Post::where(...)`,
`$user->posts()`) is a `Phpn\ModelQuery` that wraps one and accepts the same methods. Each method returns a new query,
so a base query can be reused:

```php
$users = db()->users->orderBy('id');
$vip = $users->where('vip', true)->all();      // $users itself is unchanged
$all = $users->all();
```

The SQL is generated for the connection's driver (SQLite, PostgreSQL, MySQL / MariaDB) and every value is a bound
parameter. `toSql()` and `getBindings()` show what would run.

## Conditions

```php
db()->users->where('vip', true)->where('score', '>', 70)->all();
db()->users->where([['score', '>', 10], ['vip', false]]);                       // a list of conditions
db()->users->where(['country' => 'uz', 'vip' => true]);                         // column => value
db()->users->where('vip', true)->where(fn (Query $q) => $q->where('country', 'uz')->orWhere('score', '>', 70));
db()->users->where(function (Query $q) {                                         // the same, changing $q in place
    $q->where('country', 'de')->orWhereNull('country');
});
db()->users->whereNot(fn (Query $q) => $q->where('vip', true)->orWhere('score', '<', 20));
```

| Method | SQL |
|---|---|
| `where(col, value)`, `where(col, op, value)`, `orWhere(...)` | `=`, `<>`, `<`, `>=`, `LIKE`, `ILIKE` (emulated on SQLite / MySQL) … |
| `where(fn)`, `orWhere(fn)`, `whereNot(fn)` | a group in parentheses |
| `whereIn(col, [..])`, `whereNotIn`, `orWhereIn` | `IN (...)`; an empty list matches nothing; also a subquery (below) |
| `whereNull(col)`, `whereNotNull`, `orWhereNull`, `orWhereNotNull` | `IS NULL` / `IS NOT NULL` |
| `whereBetween(col, [a, b])`, `whereNotBetween` | `BETWEEN` |
| `whereColumn('created_at', '>', 'updated_at')` | compares two columns |
| `whereRaw('score * 2 > ?', [100])`, `orWhereRaw` | raw SQL with bindings |
| `whereExists(q)`, `whereNotExists(q)` | `EXISTS (subquery)` |
| `search(col, 'text')` | case-insensitive `LIKE '%text%'` (`ILIKE` on PostgreSQL); empty text adds nothing |
| `when($value, fn ($q, $value) => ..., $else = null)`, `unless(...)` | applies the callback only when `$value` is truthy |

An `OR` condition never escapes its query: soft deletes, global scopes and relation conditions (`$user->posts()`)
are combined with the whole `WHERE` in parentheses.

## Joins

```php
db()->posts->join('users', 'users.id', '=', 'posts.user_id')->select('posts.title', 'users.name as author')->all();
db()->users->leftJoin('posts', function (Query $j) {
    $j->on('posts.user_id', '=', 'users.id')->where('posts.published', true);   // ON ... AND published = ?
})->select('users.name')->selectRaw('COUNT(posts.id) AS n')->groupBy('users.id', 'users.name')->all();
db()->posts->rightJoin('users', 'users.id', '=', 'posts.user_id');
db()->users->crossJoin('colors');
db()->users->joinSub(db()->posts->select('user_id')->selectRaw('MAX(views) AS best')->groupBy('user_id'), 'b', 'b.user_id', '=', 'users.id');
```

`join`, `leftJoin`, `rightJoin` (SQLite 3.39+), `crossJoin`, `joinSub`, `leftJoinSub`; in a join closure `on()`,
`orOn()` and the `where...()` methods. After a join, plain column names in `where` / `orderBy` mean the main table's
(`'users.name'` for the others). `update()` and `delete()` work on joined queries too (MySQL gets a derived table so
it accepts them).

## Subqueries

A `Query` or a closure can stand where a value list or a table is expected:

```php
db()->users->whereIn('id', db()->posts->select('user_id')->where('views', '>', 100));
db()->users->whereIn('id', fn (Query $q) => $q->from('posts')->select('user_id')->where('published', false));
db()->users->whereExists(fn (Query $q) => $q->from('posts')->whereColumn('posts.user_id', 'users.id'));
db()->posts->where('views', '=', db()->posts->selectRaw('MAX(views)'));
db()->users->select('name')->selectSub(db()->posts->selectRaw('COUNT(*)')->whereColumn('posts.user_id', 'users.id'), 'posts');
db()->from(db()->posts->select('user_id')->selectRaw('SUM(views) AS total')->groupBy('user_id'), 't')->where('total', '>', 50);
```

## Columns, grouping, ordering

| Method | Meaning |
|---|---|
| `select('a', 'b as c')`, `addSelect(...)`, `selectRaw('COUNT(*) AS n', [..])`, `distinct()` | the columns |
| `groupBy('a', 'b')`, `groupByRaw(sql)`, `having(col, op, value)`, `havingRaw('COUNT(*) > ?', [1])` | grouping (on PostgreSQL use the expression in `having`, not an alias) |
| `orderBy(col, 'desc')`, `orderByDesc(col)`, `orderByRaw(sql)`, `latest(col = 'id')`, `oldest(col = 'id')`, `inRandomOrder()` | ordering; calls add up |
| `reorder()`, `reorder(col, dir)` | drop the ordering (and set a new one) |
| `limit(n, offset)`, `offset(n)`, `take(n)`, `skip(n)`, `page(n, per)`, `forPage(n, per)` | paging |
| `union($q)`, `unionAll($q)` | combine queries (`orderBy` / `limit` after it apply to the whole) |
| `lockForUpdate()`, `sharedLock()` | `FOR UPDATE` / `FOR SHARE` (`LOCK IN SHARE MODE` on MySQL); nothing on SQLite, which locks the whole database |

`Db::raw('score * 2 AS double_score')` is an SQL expression wherever a column is expected: `select()`, `orderBy()`,
`groupBy()`, `having()`, and as a value in `update()` / `upsert()` (`['views' => Db::raw('views + ?', [1])]`).

## Reading

| Method | Returns |
|---|---|
| `all()` / `get()` | rows (arrays; values cast by column type: int, float, bool, JSON → array) |
| `first()`, `firstOrFail()`, `find($id)`, `findOrFail($id)` | one row or `null` (`...OrFail` → 404) |
| `value('email')` | the first row's column |
| `pluck('name')`, `pluck('name', 'id')` | a list, or `id => name` |
| `count(col = '*')`, `sum(col)`, `avg(col)`, `min(col)`, `max(col)` | aggregates (`sum` is `0` for no rows, `avg` `null`; ints stay ints) |
| `exists()`, `doesntExist()` | bool |

Aggregates on grouped, distinct, union or limited queries count the rows of the query (`groupBy('user_id')->count()`
is the number of groups).

### Large results

```php
db()->posts->chunk(500, function (array $rows, int $page) { ... });          // pages ordered by id; return false to stop
db()->posts->where('sent', false)->chunkById(500, function (array $rows) {   // safe when the callback changes the filtered column
    foreach ($rows as $r) { db()->posts->update($r['id'], sent: true); }
});
foreach (db()->posts->lazy(1000) as $row) { ... }                              // a generator, one page in memory at a time
foreach (db()->posts->lazyById(1000) as $row) { ... }
db()->posts->each(fn (array $row) => ..., 1000);                               // return false to stop
```

## Pagination

`paginate(page, perPage)` returns a `Phpn\Paginator` (described in [Database → Pagination](database.md#pagination));
`withPath('/api/posts', $query)` — or `withLinks()`, which takes the path and query string of the current request —
adds `from`, `to` and `links` to the JSON:

```json
{"data": [...], "page": 2, "perPage": 4, "total": 6, "lastPage": 2, "from": 5, "to": 6,
 "links": {"first": "/api/posts?q=x&page=1", "last": "/api/posts?q=x&page=2", "prev": "/api/posts?q=x&page=1", "next": null}}
```

`cursorPaginate(perPage, $cursor)` pages by the ordering columns instead of an offset (no `COUNT(*)`, stable while
rows are inserted): the query's `orderBy` columns plus `id` make the key. It returns a `Phpn\CursorPaginator`:

```php
// GET /api/posts?cursor=...
public function index(?string $cursor = null): CursorPaginator
{
    return Post::query()->latest()->cursorPaginate(20, $cursor)->withLinks();
}
```

```json
{"data": [...], "perPage": 20, "nextCursor": "eyJ...", "prevCursor": null, "hasMore": true,
 "links": {"prev": null, "next": "/api/posts?cursor=eyJ..."}}
```

A cursor is opaque (base64url JSON of the last row's key and the direction); `prevCursor` goes back. An invalid
cursor is a 400 response.

## Writing

```php
db()->users->insert([['name' => 'Ann', ...], ['name' => 'Bob', ...]]);      // one multi-row INSERT (batched); count
$id = db()->users->insertGetId(['name' => 'Dan', ...]);
$row = db()->users->create(name: 'Eve', email: 'eve@example.com');          // the inserted row as stored
db()->users->insertOrIgnore([...]);                                          // skips rows that break a unique key
db()->stats->upsert([['day' => '2026-01-01', 'hits' => 5]], 'day');         // insert or update every other column
db()->stats->upsert($rows, ['day'], ['hits']);                               // update only hits
db()->stats->upsert($rows, 'day', ['hits' => Db::raw('stats.hits + 1')]);    // an expression
db()->stats->updateOrInsert(['day' => '2026-01-04'], ['hits' => 4]);
db()->posts->update($id, title: 'New');                                      // by id
db()->posts->where('user_id', 3)->update(['published' => false]);            // by condition; affected rows
db()->posts->where('id', $id)->increment('views');                           // views = views + 1
db()->posts->where('id', $id)->decrement('stock', 2, ['updated_at' => time()]);
db()->posts->where('views', 0)->delete();
db()->posts->truncate();
```

`upsert` is `ON CONFLICT (...) DO UPDATE` on SQLite and PostgreSQL (the `uniqueBy` columns need a unique index) and
`ON DUPLICATE KEY UPDATE` on MySQL. `insertOrIgnore` is `INSERT OR IGNORE` / `ON CONFLICT DO NOTHING` / `INSERT IGNORE`.

## JSON columns

`column->path` reads inside a JSON column on all three databases:

```php
db()->users->where('meta->lang', 'de');
db()->users->where('meta->age', '>', 30);
db()->users->where('meta->admin', true);
db()->users->orderBy('meta->lang', 'desc');
db()->users->whereJsonContains('meta->tags', 'b');              // the array contains 'b'
db()->posts->whereJsonContains('tags', ['db', 'sql']);          // ... all of them
db()->posts->whereJsonDoesntContain('tags', 'db');
db()->posts->whereJsonLength('tags', '>=', 2);
```

SQLite uses `json_extract` / `json_each`, PostgreSQL `->` / `->>` / `@>` (on `jsonb`), MySQL `JSON_EXTRACT` /
`JSON_CONTAINS`.

## Models

`ModelQuery` has all of the above and returns models: `get()`, `first()`, `find()`, `paginate()`, `cursorPaginate()`,
`chunk()` / `lazy()` (models), `pluck()`, `value()` and the aggregates. Static calls start a query
(`Post::where(...)`, `Post::orderBy(...)`, `Post::published()`). Model-only methods:

| Method | Meaning |
|---|---|
| `has('posts')`, `has('posts', '>=', 3)`, `doesntHave('posts')` | rows with (without) related rows |
| `whereHas('posts', fn ($q) => $q->where('views', '>', 100))`, `whereDoesntHave(...)` | ... matching conditions (the relation's own conditions apply too) |
| `withCount('posts')` | adds `posts_count` (read `$user->posts_count`) |
| `firstWhere(col, value)`, `firstOrNew([...])`, `firstOrCreate([...], [...])`, `updateOrCreate([...], [...])` | find or make |
| `increment(col, n)`, `decrement(...)`, `upsert(...)` | also set `updated_at` |
| `withoutGlobalScope('name')`, `withoutGlobalScopes()` | see [scopes](database.md#scopes) |
| `toBase()` | the underlying `Query` (rows instead of models) |

`Post::where(...)->update([...])` and `->delete()` run one statement: they do not fire [model events](database.md#model-events).
