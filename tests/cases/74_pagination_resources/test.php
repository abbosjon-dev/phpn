<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// pagination (paginate / simplePaginate / cursorPaginate: the request's page, links, HTML pager, foreach, through)
// and API resources (JsonResource, conditional attributes, collections, paginated collections, responses)

use App\Http\Resources\ArticleCollection;
use App\Http\Resources\ArticleResource;
use App\Http\Resources\AuthorResource;
use App\Models\Article;
use App\Models\Author;
use App\Models\Label;
use Phpn\Http\Request;
use Phpn\JsonResource;
use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\RequestContext;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');

$ann = Author::create(name: 'Ann', email: 'ann@example.com');
$bob = Author::create(name: 'Bob', email: 'bob@example.com');
for ($i = 1; $i <= 7; $i++) {
    $a = ($i % 2 ? $ann : $bob)->articles()->create(title: "Article $i", published: $i !== 3, secret: "s$i");
    if ($i <= 2) {
        $a->notes()->create(text: "note $i a");
        $a->notes()->create(text: "note $i b");
    }
}
$hot = Label::create(name: 'hot');
$old = Label::create(name: 'old');
Article::find(1)->labels()->attach([$hot->id => ['role' => 'main'], $old->id => ['role' => 'extra']]);

$titles = fn (iterable $items): string => implode(', ', array_map(fn (Article $a) => $a->id, is_array($items) ? $items : iterator_to_array($items))) ?: '-';

echo "-- paginate\n";
$p = Article::query()->orderBy('id')->paginate(page: 2, perPage: 3);
echo json_encode($p), "\n";
echo 'foreach: ';
foreach ($p as $a) {
    echo $a->title, '; ';
}
echo 'count: ', count($p), ' items: ', count($p->items()), ' collection: ', $p->getCollection()->pluck('id')->implode(','), ' pages: ', var_export($p->hasPages(), true), ' ', var_export($p->onFirstPage(), true), ' ', var_export($p->onLastPage(), true), "\n";
echo 'links: ', $p->withPath('/articles', ['sort' => 'id', 'page' => 9])->links(), "\n";
echo 'no links: ', var_export(Article::query()->paginate(1, 50)->links(), true), ' prev / next: ', var_export($p->previousPageUrl(), true), ' ', var_export($p->nextPageUrl(), true), "\n";
$many = Article::query()->orderBy('id')->paginate(page: 4, perPage: 1)->withPath('/a');
echo 'window: ', $many->links('«', '»', 1), "\n";
echo 'through: ', json_encode(Article::query()->orderBy('id')->paginate(1, 2)->through(fn (Article $a) => $a->slug())->items()), "\n";

// paginate() without a page: the current request's ?page= and links with its query string
RequestContext::$request = new Request('GET', '/api/articles', ['page' => '3', 'q' => 'x']);
$auto = Article::query()->orderBy('id')->paginate(perPage: 2);
echo 'request page: ', json_encode($auto), "\n";
echo 'simplePaginate: ', json_encode(Article::query()->orderBy('id')->simplePaginate(perPage: 3)), "\n";
RequestContext::$request = new Request('GET', '/api/articles', ['page' => 'oops']);
echo 'bad page: ', Article::paginate(perPage: 5)->page, ' ', Article::query()->paginate(page: -3)->page, "\n";
RequestContext::$request = null;
echo 'outside a request: ', Article::paginate(perPage: 5)->page, "\n";

echo "\n-- simplePaginate\n";
$n = $db->queryCount;
$s = Article::query()->orderBy('id')->simplePaginate(page: 2, perPage: 3);
echo 'queries: ', $db->queryCount - $n, ' ', json_encode($s), ' ', $titles($s), "\n";
echo 'last: ', json_encode(Article::query()->orderBy('id')->simplePaginate(3, 3)->withPath('/x')), "\n";
echo 'html: ', $s->withPath('/articles')->links(), "\n";
echo 'rows: ', json_encode(db()->from('articles')->select('id')->orderBy('id')->simplePaginate(3, 2)), "\n";

echo "\n-- cursorPaginate\n";
$c = Article::cursorPaginate(3);
echo $titles($c), ' | ', $titles(Article::cursorPaginate(3, $c->nextCursor)), ' | foreach count: ', count($c), ' next url: ', var_export($c->withPath('/c')->nextPageUrl() !== null, true), "\n";

echo "\n-- resources\n";
$a = Article::with('author', 'labels')->withCount('notes')->find(1);
echo 'resolve: ', json_encode(ArticleResource::make($a)->resolve()), "\n";
echo 'json_encode: ', json_encode(ArticleResource::make(Article::find(3))), "\n";
echo 'response: ', json_encode(ArticleResource::make(Article::with('notes')->find(2))->toResponseArray()), "\n";
RequestContext::$request = new Request('GET', '/x', ['admin' => '1']);
echo 'request-dependent: ', json_encode(ArticleResource::make(Article::find(4))->resolve()), "\n";
RequestContext::$request = null;
echo 'additional: ', json_encode(AuthorResource::make($ann)->additional(['meta' => ['v' => 1]])->toResponseArray()), "\n";
echo 'null / missing: ', json_encode(AuthorResource::make(null)->resolve()), ' ', json_encode(ArticleResource::make(new Article(title: 'Unsaved'))->resolve()), "\n";

$n = $db->queryCount;
$list = ArticleResource::collection(Article::with('author')->withCount('notes')->where('id', '<=', 3)->orderBy('id')->get());
$out = $list->toResponseArray();
echo 'collection: ', $db->queryCount - $n, ' queries ', json_encode($out), "\n";
$page = ArticleResource::collection(Article::query()->orderBy('id')->paginate(page: 2, perPage: 2)->withPath('/api/articles'));
echo 'paginated: ', json_encode($page->toResponseArray()), "\n";
echo 'simple: ', json_encode(AuthorResource::collection(Author::query()->orderBy('id')->simplePaginate(1, 1))->toResponseArray()), "\n";
echo 'custom collection: ', json_encode((new ArticleCollection(Article::query()->where('id', 7)->get()))->toResponseArray()), "\n";
echo 'default resource: ', json_encode(JsonResource::make($bob)), ' ', json_encode(JsonResource::collection([['x' => 1], ['x' => 2]])), "\n";

// the server turns a returned resource into a response: {"data": ...}; POST -> 201
$res = \Phpn\Web\respond(new Request('POST', '/api/authors'), AuthorResource::make($bob));
echo 'POST: ', $res->status, ' ', trim($res->body), "\n";
$res = \Phpn\Web\respond(new Request('GET', '/api/authors'), AuthorResource::collection(Author::all()));
echo 'GET list: ', $res->status, ' ', trim($res->body), "\n";
echo 'status: ', AuthorResource::make($ann)->response(202)->status, "\n";
JsonResource::withoutWrapping();
echo 'without wrapping: ', json_encode(AuthorResource::make($ann)->toResponseArray()), "\n";
JsonResource::wrap('data');
