# Pagination

Three paginators, all on model queries (`Post::latest()->paginate()`), as static model calls (`Post::paginate()`) and
on the row builder (`db()->from('posts')->paginate()`):

| Call | Queries | JSON |
|---|---|---|
| `paginate(page, perPage)` → `Phpn\Paginator` | `COUNT(*)` + the page | `data`, `page`, `perPage`, `total`, `lastPage` (+ `from`, `to`, `links`) |
| `simplePaginate(page, perPage)` → `Phpn\SimplePaginator` | one (`perPage + 1` rows, no count) | `data`, `page`, `perPage`, `hasMore` (+ `from`, `to`, `links`) |
| `cursorPaginate(perPage, cursor)` → `Phpn\CursorPaginator` | one (keyset: `WHERE id < ?`, no offset) | `data`, `perPage`, `nextCursor`, `prevCursor`, `hasMore` (+ `links`) |

`with()` relations and `withCount()` / `withSum()` ... columns are loaded for the page only.

## The page from the request

Without a `page` argument (or with `page: 0`), `paginate()` and `simplePaginate()` read `?page=` from the current
request (1 when it is missing or not a number) and add links built from the request's path and query string —
so a controller needs no `$page` parameter and the links keep the other parameters (`?q=…&sort=…`):

```php
// GET /api/posts?q=php&page=2
public function index(string $q = ''): Paginator
{
    return Post::query()->search('title', $q)->with('user')->withCount('comments')->latest()->paginate(perPage: 20);
}
```

```json
{
  "data": [{"id": 25, "title": "…", "user": {"id": 1, "name": "Ann"}, "comments_count": 3}, …],
  "page": 2, "perPage": 20, "total": 45, "lastPage": 3, "from": 21, "to": 40,
  "links": {"first": "/api/posts?q=php&page=1", "last": "/api/posts?q=php&page=3",
            "prev": "/api/posts?q=php&page=1", "next": "/api/posts?q=php&page=3"}
}
```

A page passed explicitly (`paginate(page: $page, perPage: 20)`) adds no links; `->withLinks()` adds them from the
current request, `->withPath('/posts', ['sort' => 'new'])` from a given path and query, and
`->appends(['sort' => 'new'])` adds parameters. Outside a request (a CLI command, a test without a request), the
page is 1.

## In templates

A paginator is iterable and countable, and `links()` renders the pager HTML:

```html
{foreach $posts as $post}
  <article><h2>{$post->title}</h2> {$post->comments_count|plural:'comment':'comments'}</article>
{foreachelse}
  <p>No posts yet.</p>
{/foreach}

{$posts->links() nofilter}                       {* ‹ Previous 1 … 4 5 [6] 7 8 … 20 Next › *}
{$posts->links('← Newer', 'Older →') nofilter}   {* custom labels *}
<span>Page {$posts->page} of {$posts->lastPage}</span>
```

The HTML is `<nav class="pagination" aria-label="Pagination">` with `<a rel="prev">`, `<a rel="next">`, page links,
`<span aria-current="page">` for the current page, `<span class="gap">…</span>` for gaps and
`<span class="disabled">` for an unavailable previous / next. `links(prev, next, onEachSide)` sets how many page
numbers are shown around the current one (default 2). `SimplePaginator::links()` and `CursorPaginator::links()` render
only previous / next. With a single page, `links()` is an empty string.

## Paginator API

| Member | Meaning |
|---|---|
| `foreach ($p as $item)`, `count($p)` | the items of this page |
| `items()`, `getCollection()` | the page as an array / a [`Collection`](collections.md) |
| `through(fn ($item) => ...)` | replaces every item (e.g. by a summary array); returns the paginator |
| `isEmpty()`, `isNotEmpty()` | |
| `page`, `perPage`, `total`, `lastPage` | (`Paginator`) |
| `hasMorePages()` / `hasMore()`, `hasPages()`, `onFirstPage()`, `onLastPage()` | (`Paginator`; `SimplePaginator` has `hasMore()`) |
| `url(n)`, `previousPageUrl()`, `nextPageUrl()` | links (null when there is no such page) |
| `from()`, `to()` | the numbers of the first and last item on the page |
| `withLinks()`, `withPath(path, query)`, `appends(query)` | links in the JSON and in `links()` |
| `toArray()`, `json_encode($p)` | the JSON shape above |

A page after the last one has empty `data`; an empty result is page 1 of 1. A controller can return a paginator
directly, or wrap it in an [API resource collection](resources.md) (`PostResource::collection($page)`), which moves
the page numbers to `meta` and the URLs to `links`.

## Cursor pagination

```php
// GET /api/feed?cursor=eyJ2IjpbNDJdfQ
public function feed(string $cursor = ''): CursorPaginator
{
    return Post::latest()->cursorPaginate(20, $cursor !== '' ? $cursor : null)->withLinks();
}
```

No `COUNT` and no `OFFSET`: fast on big tables and stable while rows are added. The order comes from the query's
`orderBy()` columns (default `id`); the last one should be unique. See also
[Query builder → Pagination](query-builder.md#pagination).
