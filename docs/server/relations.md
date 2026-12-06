# Relations and eager loading

Relations are model methods (see [Database → Relations](database.md#relations) for how to declare them). This page is
about *using* them without the N+1 problem: eager loading with constraints, loading later, counting and aggregating
related rows in the same query, and filtering by related rows.

| Kind | Declared with | `$model->name` reads |
|---|---|---|
| one to many | `hasMany(Comment::class)` | `Collection` of `Comment` |
| one to one | `hasOne(Profile::class)` | `?Profile` |
| inverse | `belongsTo(User::class)` | `?User` |
| many to many | `belongsToMany(Tag::class)->withPivot('note')` — `attach()`, `detach()`, `sync()`, `toggle()` | `Collection` of `Tag` (each with `->pivot`) |
| through | `hasManyThrough(Post::class, User::class)`, `hasOneThrough(...)` | `Collection` / `?Model` |
| polymorphic | `morphMany`, `morphOne`, `morphTo`, `morphToMany`, `morphedByMany` | `Collection` / `?Model` |

A relation read as a property (`$user->posts`) is loaded once and cached; a relation called as a method
(`$user->posts()`) is a fresh `ModelQuery` you can chain (`->where(...)->count()`, `->create(...)`).

## Eager loading

```php
// 1 query for the users + 1 for all their posts + 1 for all those posts' comments — however many users
$users = User::with('posts.comments', 'country')->get();
foreach ($users as $u) {
    echo $u->name, ': ', $u->posts->count(), ' posts, ', $u->posts->sum(fn (Post $p) => $p->comments->count()), " comments\n";
}
```

### Constraints

An array maps a relation to a closure that narrows (or orders) the related query:

```php
User::with(['posts' => fn (ModelQuery $q) => $q->where('published', true)->latest()])->get();

// nested: the constraint applies to the last relation of the path; 'posts' itself is loaded unconstrained
User::with('posts', ['posts.comments' => fn (ModelQuery $q) => $q->where('approved', true)])->get();

// a global scope of the related model applies too; a constraint can lift it
Post::with(['comments' => fn (ModelQuery $q) => $q->withoutGlobalScope(ApprovedScope::class)])->find(3);
```

`->without('tags')` removes a relation from the eager loads (e.g. one a scope added); `->getEagerLoads()` lists them.

### Loading later

| Call | Effect |
|---|---|
| `$model->load('posts', ['tags' => fn ($q) => ...])` | (re)loads relations of one model |
| `$models->load(...)` (a `Collection`) | loads relations for all models at once — one query per relation |
| `$model->loadMissing('user.country')`, `$models->loadMissing(...)` | only relations not loaded yet (nested paths too) |
| `$model->loadCount('comments')`, `$models->loadCount(...)` | adds `comments_count` (see below) |
| `$model->relationLoaded('posts')` | whether it is loaded |
| `Model::loadRelations($models, 'posts')` | the static form, for an array or a `Collection` |

```php
$users = User::query()->orderBy('id')->get();
$users->loadMissing('posts.comments', 'country');   // 3 queries
$users->loadMissing('posts.comments', 'country');   // 0 queries: already there
```

### Filtered eager loading: `withWhereHas`

`withWhereHas('posts', fn ($q) => $q->where('views', '>', 20))` keeps only users with such posts **and** loads
exactly those posts.

## Counts and aggregates

`withCount()` adds a correlated subquery per relation, so the counts of a whole page are part of the page query — no
extra query per row:

```php
$users = User::withCount('posts', ['posts as published_count' => fn (ModelQuery $q) => $q->where('published', true)])->get();
$users[0]->posts_count;       // int
$users[0]->published_count;   // int ("relation as alias": the attribute name is the alias)

Post::withSum('comments', 'likes')->withMax('comments', 'likes')->withAvg('comments', 'likes')->withExists('tags')->get();
// comments_sum_likes, comments_max_likes, comments_avg_likes (float), tags_exists (bool); null when there are no rows
```

| Call | Attribute |
|---|---|
| `withCount('posts')`, `withCount(['posts as n' => fn])` | `posts_count` (int), `n` |
| `withSum('posts', 'views')`, `withMin`, `withMax` | `posts_sum_views`, `posts_min_views`, `posts_max_views` |
| `withAvg('posts', 'views')` | `posts_avg_views` (float) |
| `withExists('posts')` | `posts_exists` (bool) |

The values are read like columns (`$u->posts_count`), are included in `toArray()` / JSON, and work on every relation
kind except `morphTo` (`hasMany`, `hasOne`, `belongsTo`, `belongsToMany`, through and polymorphic relations).
Relation names in camelCase become snake_case (`openTasks` → `open_tasks_count`).

## Querying by relations

```php
User::has('posts')->get();                                    // at least one post
User::has('posts.comments', '>=', 2)->get();                  // nested: at least 2 comments on their posts
User::doesntHave('posts')->get();
User::whereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 100))->get();
User::where('name', 'Dee')->orWhereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 100))->get();
User::whereDoesntHave('posts', fn (ModelQuery $q) => $q->where('published', true))->get();
Post::whereRelation('user', 'name', 'Bob')->count();           // whereHas with one condition
Tag::whereHas('posts')->get();                                // pivot and through relations work the same
```

`has`, `orHas`, `doesntHave`, `orDoesntHave` (count comparisons with `op`, `count`), `whereHas`, `orWhereHas`,
`whereDoesntHave`, `orWhereDoesntHave`, `whereRelation`, `orWhereRelation` compile to `EXISTS (...)` (or a `COUNT`
subquery for counts other than "at least one"), inside the same query.

## Testing for N+1

`db()->queryCount` counts the statements run on a connection — assert it around the code under test:

```php
test('the post list runs a fixed number of queries', function () {
    Post::factory()->count(30)->hasComments(3)->create();
    $n = db()->queryCount;
    get('/api/posts');
    expect(db()->queryCount - $n)->toBe(2);   // the page + its total; the comment counts are subqueries
});
```

See also [Collections](collections.md), [Pagination](pagination.md), [API resources](resources.md) and
[Scopes, soft deletes and serialization](model-features.md).
