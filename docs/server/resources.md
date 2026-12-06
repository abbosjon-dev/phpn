# API resources

An API resource decides the JSON shape of a model, separately from the table: columns can be renamed, hidden or
computed without breaking clients. `Phpn\JsonResource` is one model, `Phpn\ResourceCollection` a list or a page.
`phpn make:resource PostResource` (or `phpn make:model Post -r`) creates one in `app/Http/Resources/`.

```php
namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

class PostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,                                   // the model's columns, methods and accessors
            'title' => $this->title,
            'slug' => $this->slug(),
            'author' => UserResource::make($this->whenLoaded('user')),
            'comments' => CommentResource::collection($this->whenLoaded('comments')),
            'commentCount' => $this->whenCounted('comments'),
            'secret' => $this->when($request->user()?->admin ?? false, fn () => $this->secret),
            $this->mergeWhen($this->published, ['publishedAt' => $this->published_at]),
        ];
    }
}
```

```php
// controllers: return the resource; the server sends {"data": ...}
public function show(Post $post): JsonResource
{
    return PostResource::make($post->load('user')->loadCount('comments'));
}

public function index(): JsonResource
{
    return PostResource::collection(Post::with('user')->withCount('comments')->latest()->paginate());
}

public function store(Request $r): JsonResource          // POST: 201
{
    return PostResource::make(Post::create($r->all()));
}
```

```json
{"data": {"id": 3, "title": "Hello", "slug": "hello", "author": {"id": 1, "name": "Ann"}, "commentCount": 2}}
```

Inside `toArray()`, `$this->column`, `$this->method()` and `isset($this->column)` reach the model (`$this->resource`).
Nested resources, collections, models and paginators in the array are turned into plain data.

## Conditional attributes

Each helper returns the value, or a "missing" marker that removes the key from the output:

| Helper | Key present when |
|---|---|
| `when(cond, value, default?)` | `cond` is truthy (a closure value runs only then); `default` instead of removing |
| `unless(cond, value, default?)` | `cond` is falsy |
| `whenNotNull(value)` | the value is not null |
| `whenHas('column')` | the model has the attribute set (not null) |
| `whenLoaded('relation', value?, default?)` | the relation was eager loaded (`with()` / `load()`); never runs a query |
| `whenCounted('relation')` | `withCount()` / `loadCount()` added `<relation>_count` |
| `whenAggregated('alias')` | `withSum()` / `withExists()` / an aliased count added that attribute |
| `whenPivotLoaded('column')` | the model came through a `belongsToMany` relation (its `->pivot`) |
| `merge([...])`, `mergeWhen(cond, [...])`, `mergeUnless(cond, [...])` | splice several keys at once (as an item of the list) |

`whenLoaded()` with a closure transforms the loaded relation:
`'tags' => $this->whenLoaded('tags', fn (Collection $tags) => $tags->pluck('name'))`. `default:` makes a value always
present (`$this->whenCounted('comments', default: 0)`).

`Resource::make()` and `Resource::collection()` pass a missing value through, so
`UserResource::make($this->whenLoaded('user'))` drops the key when the relation is not loaded. A `null` model makes
`"author": null`.

## Collections and pages

`PostResource::collection($posts)` takes a `Collection`, an array or a paginator:

```json
{"data": [{"id": 1, …}, {"id": 2, …}]}
```

For a paginator the response also has `links` and `meta`:

```json
{
  "data": [{"id": 3, …}, {"id": 4, …}],
  "links": {"first": "/api/posts?page=1", "last": "/api/posts?page=4", "prev": "/api/posts?page=1", "next": "/api/posts?page=3"},
  "meta": {"page": 2, "perPage": 2, "total": 7, "lastPage": 4, "from": 3, "to": 4}
}
```

(`simplePaginate()`: `meta` has `page`, `perPage`, `hasMore`; `links` has `prev` and `next`.) A custom collection
class sets `$collects` and may reshape the list:

```php
class PostCollection extends ResourceCollection
{
    public string $collects = PostResource::class;

    public function toArray(Request $request): array
    {
        return ['items' => $this->collection, 'count' => $this->count()];
    }
}
// return new PostCollection(Post::all());
```

## Responses

| API | Meaning |
|---|---|
| return a resource from a controller | `200` with `{"data": ...}`; `POST` → `201` for a single resource |
| `->response(201)` | a `Phpn\Http\Response` — add headers: `->response(201)->header('Location', "/api/posts/$id")` |
| `->resolve()` | the resource's array (no wrapping) |
| `->toResponseArray()` | the whole body: wrapping, `with()`, `additional()` |
| `json_encode($resource)` | the same as `resolve()` |
| `public function with(Request $r): array` | top-level keys added next to `data` (e.g. `['version' => 2]`) |
| `->additional(['meta' => [...]])` | top-level keys for one response |
| `JsonResource::withoutWrapping()`, `JsonResource::wrap('item')` | no `data` key / another key, for every resource |

`JsonResource::make($model)` without a subclass uses the model's `toArray()` (its `HIDDEN` / `APPENDS` rules
apply). To avoid N+1 queries, load what the resource shows in the controller (`with()`, `withCount()`) and use
`whenLoaded()` / `whenCounted()` in the resource — see [Relations and eager loading](relations.md).
