# Collections

`Phpn\Collection` wraps an array with chainable methods. Model queries return one: `Post::all()`,
`->get()`, and relations read as properties (`$user->posts`) are collections of models. `collect([...])` (or
`Collection::make(...)`) wraps any array.

A collection behaves like an array where it matters: `foreach`, `count()`, `$c[0]`, `isset($c[0])`, `json_encode()`
(a list of the items' `toArray()`), and `{foreach}` / `|count` in templates. `->all()` returns the plain array when a
function needs one (`array_map(..., $c->all())`).

```php
$posts = Post::with('user')->latest()->get();

$posts->count();                                  // or count($posts)
$posts->first()?->title;
$posts->pluck('title')->implode(', ');
$posts->where('published', true)->sum('views');
$posts->groupBy(fn (Post $p) => $p->user->name)->map(fn (Collection $g) => $g->count());   // {"Ann": 3, "Bob": 1}
$posts->sortByDesc('views')->take(3)->values();
$posts->keyBy('id')->get(7);
$posts->modelKeys();                              // [12, 9, 7, ...]
$posts->find(7);                                  // by primary key, no query
return $posts;                                    // a controller: JSON list
```

Methods that transform return a **new** collection (the original is unchanged); `push`, `put`, `forget`, `prepend`,
`pop`, `shift`, `pull` and `transform` change it in place. `filter()`, `reject()`, `sortBy()`, `unique()` and
`chunk()` keep the keys (like Laravel) — call `->values()` when you need a list; `where()` / `whereIn()` / ... return
lists.

## Methods

| Group | Methods |
|---|---|
| Create | `collect($items)`, `Collection::make($items)`, `Collection::times($n, fn ($i) => ...)` |
| Read | `all()`, `toArray()`, `toJson()`, `first(fn?, default)`, `last(fn?, default)`, `firstWhere(key, op?, value)`, `get(key, default)`, `has(key)`, `keys()`, `values()`, `search(value)`, `isEmpty()`, `isNotEmpty()` |
| Test | `contains(value \| fn \| key, op?, value)`, `doesntContain(...)`, `every(fn)` |
| Transform | `map`, `mapWithKeys(fn => [key => value])`, `flatMap`, `transform` (in place), `each(fn)` (returning `false` stops), `pipe`, `tap`, `when(cond, fn, otherwise?)` |
| Filter | `filter(fn?)`, `reject(fn)`, `where(key, op?, value)`, `whereIn`, `whereNotIn`, `whereNull`, `whereNotNull`, `only(...keys)`, `except(...keys)`, `unique(key?)` |
| Keys and groups | `pluck(value, key?)`, `keyBy(key \| fn)`, `groupBy(key \| fn)` (a collection of collections), `countBy(key?)`, `partition(fn)` (`[$pass, $fail]`) |
| Order and slice | `sortBy(key \| fn)`, `sortByDesc`, `sort(fn?)`, `sortDesc()`, `sortKeys()`, `reverse()`, `take(n)` (negative: from the end), `skip(n)`, `slice(offset, length?)`, `chunk(size)`, `forPage(page, perPage)` |
| Combine | `merge`, `concat`, `diff`, `intersect`, `flip`, `flatten(depth?)`, `collapse()` |
| Aggregate | `sum(key \| fn?)`, `avg` / `average`, `min`, `max`, `median`, `reduce(fn, initial)`, `implode(glue)` or `implode(key, glue)`, `join(glue, finalGlue)` (`a, b and c`) |
| Change | `push(...values)`, `prepend(value)`, `put(key, value)`, `forget(...keys)`, `pop()`, `shift()`, `pull(key)` |
| Models | `modelKeys()`, `find(id)`, `load(...)`, `loadMissing(...)`, `loadCount(...)`, `makeHidden(...)`, `makeVisible(...)`, `append(...)` |

`key` arguments read array keys, object properties (model columns, loaded relations, accessors) and dot paths
(`'user.name'`); a closure gets the item. `where()` compares loosely by default like Laravel (`'='`, `'=='`, `'==='`,
`'!='`, `'<'`, `'<='`, `'>'`, `'>='`).

## Arrays where an API needs them

Some APIs keep returning plain arrays: `pluck()` on a **query** (`Post::query()->pluck('title')` — a single
column, no models), `chunk()` / `chunkById()` callbacks, factories (`Post::factory()->count(3)->create()`) and the
paginator's `items()`. Paginators are iterable and countable as well, and `->getCollection()` returns their page as a
collection.
