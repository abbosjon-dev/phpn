<?php
// API resources: classes that turn models into the JSON clients see — the shape is decided here, not by the table.
//
//   class PostResource extends JsonResource
//   {
//       public function toArray(Request $request): array
//       {
//           return [
//               'id' => $this->id,                                                  // $this->x reads the model
//               'title' => $this->title,
//               'author' => UserResource::make($this->whenLoaded('author')),        // only when with('author') loaded it
//               'comments' => CommentResource::collection($this->whenLoaded('comments')),
//               'commentsCount' => $this->whenCounted('comments'),                  // withCount('comments')
//               'secret' => $this->when($request->query('admin') === '1', $this->secret),
//               $this->mergeWhen($this->published, ['publishedAt' => $this->published_at]),
//           ];
//       }
//   }
//
//   return PostResource::make($post);                     // {"data": {...}}
//   return PostResource::collection(Post::with('author')->paginate(perPage: 20));   // {"data": [...], "links": {...}, "meta": {...}}
//   return PostResource::make($post)->additional(['meta' => ['version' => 2]]);
//
// Keys whose value is "missing" (when() false, whenLoaded() of a relation that is not loaded ...) are left out.

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Http\Response;

/** the value of a when...() whose condition failed: the key is left out of the resource's array */
final class MissingValue
{
}

/** mergeWhen() / merge(): keys added to the resource's array in place */
final class MergeValue
{
    public function __construct(public array $data)
    {
    }
}

/** one model (or array) as JSON: extend it and override toArray() — see the top of lib/Resource.php */
class JsonResource implements \JsonSerializable
{
    /** the key the top-level response wraps the data in ('' — no wrapping): JsonResource::withoutWrapping() */
    public static string $wrap = 'data';

    /** extra top-level keys of the response: ->additional(['meta' => [...]]) */
    public array $additional = [];

    /** @param mixed $resource the model (or array, or null) */
    public function __construct(public mixed $resource)
    {
    }

    /**
     * a resource for $resource; null and missing values stay missing (a whenLoaded() relation that is not loaded):
     * UserResource::make($this->whenLoaded('author'))
     */
    public static function make(mixed $resource): mixed
    {
        if ($resource instanceof MissingValue) {
            return $resource;
        }
        return new static($resource);
    }

    /**
     * a list of resources: PostResource::collection($posts) — a Collection, array, or a paginator
     * (the response then also has "links" and "meta"); a missing value (whenLoaded()) stays missing
     */
    public static function collection(mixed $resource): mixed
    {
        if ($resource instanceof MissingValue) {
            return $resource;
        }
        return new AnonymousResourceCollection($resource, static::class);
    }

    /** responses are not wrapped in {"data": ...} */
    public static function withoutWrapping(): void
    {
        static::$wrap = '';
    }

    /** wraps responses in {"<key>": ...} (default 'data') */
    public static function wrap(string $key): void
    {
        static::$wrap = $key;
    }

    /** the request the resource is built for: the current one on the server, an empty GET / otherwise */
    public static function request(): Request
    {
        return RequestContext::$request ?? new Request('GET', '/');
    }

    /** override: the JSON shape of one model; the default is the model's toArray() (array resources: the array) */
    public function toArray(Request $request): array
    {
        $r = $this->resource;
        if ($r === null) {
            return [];
        }
        if (is_array($r)) {
            return $r;
        }
        if (is_object($r) && method_exists($r, 'toArray')) {
            return $r->toArray();
        }
        return (array)$r;
    }

    /** override: top-level keys added to the response (not to nested resources) */
    public function with(Request $request): array
    {
        return [];
    }

    /** extra top-level keys of the response */
    public function additional(array $data): static
    {
        $this->additional = $data + $this->additional;
        return $this;
    }

    /** toArray() with the missing values left out, the merges applied and nested resources resolved (null for a null resource) */
    public function resolve(?Request $request = null): mixed
    {
        if ($this->resource === null) {
            return null;
        }
        return self::filter($this->toArray($request ?? static::request()), $request ?? static::request());
    }

    /** removes MissingValue entries, splices MergeValue entries, resolves resources, collections and models */
    public static function filter(array $data, Request $request): array
    {
        $out = [];
        $list = array_is_list($data);
        foreach ($data as $k => $v) {
            if ($v instanceof MissingValue) {
                continue;
            }
            if ($v instanceof MergeValue) {
                foreach (self::filter($v->data, $request) as $mk => $mv) {
                    if (is_int($mk)) {
                        $out[] = $mv;
                    } else {
                        $out[$mk] = $mv;
                    }
                }
                continue;
            }
            $v = self::value($v, $request);
            if ($list) {
                $out[] = $v;
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** a nested value as plain data */
    private static function value(mixed $v, Request $request): mixed
    {
        if ($v instanceof JsonResource) {
            return $v->resolve($request);
        }
        if ($v instanceof Collection) {
            $out = [];
            foreach ($v->all() as $k => $x) {
                $out[$k] = self::value($x, $request);
            }
            return $out;
        }
        if ($v instanceof Model || $v instanceof BasePaginator) {
            return $v->toArray();
        }
        if (is_array($v)) {
            return self::filter($v, $request);
        }
        return $v;
    }

    /** the full response body: {"data": ..., ...with(), ...additional} */
    public function toResponseArray(?Request $request = null): array
    {
        $request = $request ?? static::request();
        $data = $this->resolve($request);
        $body = static::$wrap !== '' ? [static::$wrap => $data] : (is_array($data) ? $data : ['data' => $data]);
        return array_merge($body, self::filter($this->with($request), $request), self::filter($this->additional, $request));
    }

    /** a JSON Response (status: ->response(201) for a created model) */
    public function response(int $status = 200): Response
    {
        return Response::json($this->toResponseArray(), $status);
    }

    /** what the server sends when a controller returns the resource (a POST route that returns one resource: 201) */
    public function toResponse(): Response
    {
        return $this->response();
    }

    /** json_encode($resource): the resolved array (nested resources are not wrapped) */
    public function jsonSerialize(): mixed
    {
        return $this->resolve();
    }

    // ---- conditional attributes ----

    /** $value when $condition is truthy, otherwise $default (missing: the key is left out); $value may be a Closure */
    protected function when(mixed $condition, mixed $value, mixed $default = "\0phpn:missing"): mixed
    {
        if ($condition) {
            return $value instanceof \Closure ? $value() : $value;
        }
        return $default === "\0phpn:missing" ? new MissingValue() : ($default instanceof \Closure ? $default() : $default);
    }

    protected function unless(mixed $condition, mixed $value, mixed $default = "\0phpn:missing"): mixed
    {
        return $this->when(!$condition, $value, $default);
    }

    /** $value unless it is null */
    protected function whenNotNull(mixed $value, mixed $default = "\0phpn:missing"): mixed
    {
        return $this->when($value !== null, $value, $default);
    }

    /** the model's attribute $attr when it is set (not null), or $value */
    protected function whenHas(string $attr, mixed $value = "\0phpn:none", mixed $default = "\0phpn:missing"): mixed
    {
        $has = is_array($this->resource) ? array_key_exists($attr, $this->resource) && $this->resource[$attr] !== null
            : (is_object($this->resource) && isset($this->resource->$attr));
        if (!$has) {
            return $default === "\0phpn:missing" ? new MissingValue() : $default;
        }
        if ($value === "\0phpn:none") {
            return is_array($this->resource) ? $this->resource[$attr] : $this->resource->$attr;
        }
        return $value instanceof \Closure ? $value() : $value;
    }

    /**
     * the relation when it was loaded (with() / load()), otherwise missing — reading it never runs a query:
     *   'author' => UserResource::make($this->whenLoaded('author'))
     */
    protected function whenLoaded(string $relation, mixed $value = "\0phpn:none", mixed $default = "\0phpn:missing"): mixed
    {
        $m = $this->resource;
        if (!$m instanceof Model || !$m->relationLoaded($relation)) {
            return $default === "\0phpn:missing" ? new MissingValue() : $default;
        }
        if ($value === "\0phpn:none") {
            return $m->relation($relation);
        }
        return $value instanceof \Closure ? $value($m->relation($relation)) : $value;
    }

    /** <relation>_count when withCount() / loadCount() added it, otherwise missing */
    protected function whenCounted(string $relation, mixed $value = "\0phpn:none", mixed $default = "\0phpn:missing"): mixed
    {
        $snake = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $relation));
        return $this->whenAggregated("{$snake}_count", $value, $default);
    }

    /** an aggregate column withSum() / withExists() ... added: whenAggregated('orders_sum_total') */
    protected function whenAggregated(string $alias, mixed $value = "\0phpn:none", mixed $default = "\0phpn:missing"): mixed
    {
        $m = $this->resource;
        if (!$m instanceof Model || !$m->relationLoaded($alias)) {
            return $default === "\0phpn:missing" ? new MissingValue() : $default;
        }
        if ($value === "\0phpn:none") {
            return $m->relation($alias);
        }
        return $value instanceof \Closure ? $value($m->relation($alias)) : $value;
    }

    /** a pivot column of a model loaded through belongsToMany: whenPivotLoaded('role') */
    protected function whenPivotLoaded(string $column, mixed $value = "\0phpn:none", mixed $default = "\0phpn:missing"): mixed
    {
        $m = $this->resource;
        if (!$m instanceof Model || !$m->relationLoaded('pivot')) {
            return $default === "\0phpn:missing" ? new MissingValue() : $default;
        }
        $pivot = $m->relation('pivot');
        if ($value === "\0phpn:none") {
            return $pivot->$column;
        }
        return $value instanceof \Closure ? $value($pivot) : $value;
    }

    /** keys merged into the array in place: $this->merge(['a' => 1]) */
    protected function merge(array $values): MergeValue
    {
        return new MergeValue($values);
    }

    /** keys merged in only when $condition is truthy */
    protected function mergeWhen(mixed $condition, array|\Closure $values): mixed
    {
        if (!$condition) {
            return new MissingValue();
        }
        return new MergeValue($values instanceof \Closure ? $values() : $values);
    }

    protected function mergeUnless(mixed $condition, array|\Closure $values): mixed
    {
        return $this->mergeWhen(!$condition, $values);
    }

    // ---- the model underneath ----

    /** $this->title reads the model's attribute / accessor / loaded relation (an array resource: the key) */
    public function __get(string $name): mixed
    {
        $r = $this->resource;
        if (is_array($r)) {
            return $r[$name] ?? null;
        }
        return is_object($r) ? $r->$name : null;
    }

    public function __isset(string $name): bool
    {
        $r = $this->resource;
        if (is_array($r)) {
            return isset($r[$name]);
        }
        return is_object($r) && isset($r->$name);
    }

    /** $this->overdue() calls the model's method */
    public function __call(string $name, array $args): mixed
    {
        return $this->resource->$name(...$args);
    }
}

/**
 * a list of resources with its own JSON shape: extend it, name the item resource in $collects and override toArray():
 *   class PostCollection extends ResourceCollection
 *   {
 *       public string $collects = PostResource::class;
 *       public function toArray(Request $request): array { return ['items' => $this->collection, 'count' => $this->count()]; }
 *   }
 *   return new PostCollection(Post::paginate(perPage: 20));     // + "links" / "meta" for a paginator
 */
class ResourceCollection extends JsonResource implements \IteratorAggregate, \Countable
{
    /** the resource class of the items ('' — JsonResource: the model's toArray()) */
    public string $collects = '';

    /** the items as resources */
    public Collection $collection;

    /** the paginator the items came from (null for a plain list) */
    public ?BasePaginator $paginator = null;

    public function __construct(mixed $resource)
    {
        parent::__construct($resource);
        if ($resource instanceof BasePaginator) {
            $this->paginator = $resource;
            $items = $resource->items();
        } elseif ($resource instanceof Collection) {
            $items = $resource->all();
        } elseif (is_array($resource)) {
            $items = $resource;
        } elseif ($resource instanceof \Traversable) {
            $items = iterator_to_array($resource);
        } else {
            $items = [];
        }
        $cls = $this->collects !== '' ? $this->collects : JsonResource::class;
        $out = [];
        foreach (array_values($items) as $item) {
            $out[] = $item instanceof JsonResource ? $item : new $cls($item);
        }
        $this->collection = new Collection($out);
    }

    public function count(): int
    {
        return $this->collection->count();
    }

    public function getIterator(): \Iterator
    {
        return $this->collection->getIterator();
    }

    /** override for another shape; the default is the list of resolved items */
    public function toArray(Request $request): array
    {
        $out = [];
        foreach ($this->collection->all() as $r) {
            $out[] = $r->resolve($request);
        }
        return $out;
    }

    public function resolve(?Request $request = null): mixed
    {
        $request = $request ?? static::request();
        return self::filter($this->toArray($request), $request);
    }

    /** {"data": [...]} plus, for a paginator, "links" and "meta" */
    public function toResponseArray(?Request $request = null): array
    {
        $out = parent::toResponseArray($request);
        $p = $this->paginator;
        if ($p === null) {
            return $out;
        }
        $page = $p->toArray();
        unset($page['data']);
        $links = $page['links'] ?? ['prev' => $p->previousPageUrl(), 'next' => $p->nextPageUrl()];
        unset($page['links']);
        return array_merge($out, ['links' => $links, 'meta' => $page]);
    }
}

/** what JsonResource::collection() returns: a ResourceCollection of a given resource class */
final class AnonymousResourceCollection extends ResourceCollection
{
    public function __construct(mixed $resource, string $collects)
    {
        $this->collects = $collects;
        parent::__construct($resource);
    }
}
