<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Query builder: nested where, joins with closures, subqueries, groupBy / having, unions, Db::raw, aggregates,
// chunk / lazy, paginate links, cursorPaginate, upsert / insertOrIgnore / increment, JSON conditions; the same on ModelQuery

use App\Models\Post;
use App\Models\User;
use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\Web\Db;
use Phpn\Web\Query;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1000;

function names(iterable $rows, string $col = 'name'): string
{
    return implode(', ', array_map(fn ($r) => is_array($r) ? (string)$r[$col] : (string)$r->$col, is_array($rows) ? $rows : $rows->all())) ?: '-';
}

// ---- inserts ----
echo 'insert: ', db()->users->insert([
    ['name' => 'Ann', 'email' => 'ann@example.com', 'country' => 'uz', 'vip' => true, 'score' => 50, 'meta' => ['lang' => 'en', 'age' => 31, 'admin' => true, 'tags' => ['a', 'b']]],
    ['name' => 'Bob', 'email' => 'bob@example.com', 'country' => 'de', 'vip' => false, 'score' => 20, 'meta' => ['lang' => 'de', 'age' => 25, 'admin' => false, 'tags' => ['b']]],
    ['name' => 'Cid', 'email' => 'cid@example.com', 'country' => null, 'vip' => false, 'score' => 35, 'meta' => null],
]), "\n";
$dan = db()->users->insertGetId(['name' => 'Dan', 'email' => 'dan@example.com', 'country' => 'uz', 'vip' => true, 'score' => 80, 'meta' => ['lang' => 'uz', 'age' => 40, 'admin' => false, 'tags' => []]]);
echo 'insertGetId: ', $dan, "\n";
$eve = db()->users->create(name: 'Eve', email: 'eve@example.com', country: 'fr', score: 10);
echo 'create: ', json_encode($eve), "\n";
$posts = [];
foreach ([[1, 'Intro', 120, true, 9.5, ['php', 'db']], [1, 'Joins', 40, true, 0, ['db']], [1, 'Draft', 0, false, 0, null],
    [2, 'Hello', 75, true, 12.25, ['php']], [4, 'Unions', 300, true, 5, ['db', 'sql']], [4, 'Locks', 10, false, 0, []]] as [$u, $t, $v, $p, $pr, $tags]) {
    $posts[] = ['user_id' => $u, 'title' => $t, 'views' => $v, 'published' => $p, 'price' => $pr, 'tags' => $tags, 'created_at' => 1000 + count($posts), 'updated_at' => 1000];
}
db()->posts->insert($posts);
db()->comments->insert([['post_id' => 1, 'body' => 'Nice'], ['post_id' => 1, 'body' => 'More'], ['post_id' => 4, 'body' => 'Hi'], ['post_id' => 5, 'body' => 'Wow']]);

// ---- where ----
echo "\n-- where\n";
$u = db()->users->orderBy('id');
echo 'nested (fn returns): ', names($u->where('vip', true)->where(fn (Query $q) => $q->where('country', 'uz')->orWhere('score', '>', 70))->all()), "\n";
echo 'nested (in place): ', names($u->where(function (Query $q) {
    $q->where('country', 'de')->orWhereNull('country');
})->all()), "\n";
echo 'orWhere: ', names($u->where('name', 'Ann')->orWhere('name', 'Eve')->all()), "\n";
echo 'whereNull / NotNull: ', names($u->whereNull('meta')->all()), ' | ', $u->whereNotNull('country')->count(), "\n";
echo 'between / notIn: ', names($u->whereBetween('score', [20, 50])->all()), ' | ', names($u->whereNotIn('name', ['Ann', 'Bob'])->all()), "\n";
echo 'whereColumn: ', names(db()->posts->whereColumn('created_at', '>', 'updated_at')->where('views', '<', 50)->orderBy('id')->all(), 'title'), "\n";
echo 'whereRaw: ', names($u->whereRaw('score * 2 > ?', [100])->all()), "\n";
echo 'whereNot: ', names($u->whereNot(fn (Query $q) => $q->where('vip', true)->orWhere('score', '<', 20))->all()), "\n";
echo 'array of conditions: ', names($u->where([['score', '>', 10], ['vip', false]])->all()), "\n";
echo 'search (any case): ', names($u->search('name', 'AN')->all()), "\n";
echo 'when: ', names($u->when('uz', fn (Query $q, string $c) => $q->where('country', $c))->all()), ' / ', names($u->when('', fn (Query $q) => $q->where('id', 0))->limit(2)->all()), "\n";

// ---- joins ----
echo "\n-- joins\n";
$rows = db()->posts->join('users', 'users.id', '=', 'posts.user_id')->select('posts.title', 'users.name as author')
    ->where('published', true)->orderBy('title')->all();
echo 'join: ', implode(', ', array_map(fn ($r) => "{$r['title']}/{$r['author']}", $rows)), "\n";
$rows = db()->users->leftJoin('posts', function (Query $j) {
    $j->on('posts.user_id', '=', 'users.id')->where('posts.published', true);
})->select('users.name')->selectRaw('COUNT(posts.id) AS n')->groupBy('users.id', 'users.name')->orderBy('users.id')->all();
echo 'leftJoin + closure: ', implode(', ', array_map(fn ($r) => "{$r['name']}:{$r['n']}", $rows)), "\n";
$rows = db()->posts->rightJoin('users', 'users.id', '=', 'posts.user_id')->whereNull('posts.id')->select('users.name')->orderBy('users.name')->all();
echo 'rightJoin (users without posts): ', names($rows), "\n";
echo 'join + count: ', db()->posts->join('users', 'users.id', '=', 'posts.user_id')->where('users.vip', true)->count(), "\n";

// ---- subqueries ----
echo "\n-- subqueries\n";
echo 'whereIn (builder): ', names($u->whereIn('id', db()->posts->select('user_id')->where('views', '>', 100))->all()), "\n";
echo 'whereIn (closure): ', names($u->whereIn('id', fn (Query $q) => $q->from('posts')->select('user_id')->where('published', false))->all()), "\n";
echo 'whereExists: ', names($u->whereExists(fn (Query $q) => $q->from('posts')->whereColumn('posts.user_id', 'users.id')->where('views', '>=', 75))->all()), "\n";
echo 'whereNotExists: ', names($u->whereNotExists(db()->posts->whereColumn('posts.user_id', 'users.id'))->all()), "\n";
$rows = db()->users->select('name')->selectSub(db()->posts->selectRaw('COUNT(*)')->whereColumn('posts.user_id', 'users.id'), 'posts')
    ->orderBy('id')->all();
echo 'selectSub: ', implode(', ', array_map(fn ($r) => "{$r['name']}:{$r['posts']}", $rows)), "\n";
$rows = db()->from(db()->posts->select('user_id')->selectRaw('SUM(views) AS total')->groupBy('user_id'), 't')
    ->where('total', '>', 50)->orderBy('total', 'desc')->all();
echo 'fromSub: ', implode(', ', array_map(fn ($r) => "{$r['user_id']}:{$r['total']}", $rows)), "\n";
$rows = db()->users->joinSub(db()->posts->select('user_id')->selectRaw('MAX(views) AS best')->groupBy('user_id'), 'b', 'b.user_id', '=', 'users.id')
    ->select('users.name', 'b.best')->orderBy('b.best', 'desc')->all();
echo 'joinSub: ', implode(', ', array_map(fn ($r) => "{$r['name']}:{$r['best']}", $rows)), "\n";
echo 'where = (subquery): ', names(db()->posts->where('views', '=', db()->posts->selectRaw('MAX(views)'))->all(), 'title'), "\n";

// ---- groupBy / having / distinct ----
echo "\n-- groupBy / having\n";
$rows = db()->posts->select('user_id')->selectRaw('COUNT(*) AS n, SUM(views) AS total')->groupBy('user_id')
    ->havingRaw('COUNT(*) > ?', [1])->orderBy('user_id')->all();
echo 'havingRaw: ', implode(', ', array_map(fn ($r) => "{$r['user_id']}:{$r['n']}:{$r['total']}", $rows)), "\n";
$rows = db()->posts->select('published')->selectRaw('COUNT(*) AS n')->groupBy('published')->having(Db::raw('COUNT(*)'), '>=', 2)->orderBy('published')->all();
echo 'having: ', json_encode($rows), "\n";
echo 'distinct: ', json_encode(db()->users->distinct()->select('country')->whereNotNull('country')->orderBy('country')->pluck('country')), ' count: ', db()->users->distinct()->count('country'), "\n";
echo 'grouped count: ', db()->posts->groupBy('user_id')->count(), "\n";

// ---- unions ----
echo "\n-- unions\n";
$vip = db()->users->select('name')->where('vip', true);
echo 'union: ', names(db()->users->select('name')->where('score', '<', 25)->union($vip)->orderBy('name')->all()), "\n";
echo 'unionAll + limit: ', names(db()->users->select('name')->where('country', 'uz')->unionAll($vip)->orderBy('name')->limit(3)->all()), "\n";
echo 'union count: ', db()->users->select('name')->where('score', '<', 25)->union($vip)->count(), "\n";

// ---- raw expressions and aggregates ----
echo "\n-- raw / aggregates\n";
$rows = db()->users->select('name', Db::raw('score * 2 AS double_score'))->where('id', '<=', 2)->orderBy('id')->all();
echo 'Db::raw select: ', implode(', ', array_map(fn ($r) => "{$r['name']}:{$r['double_score']}", $rows)), "\n";
echo 'orderBy raw: ', names(db()->users->orderByRaw('LENGTH(email) DESC, id ASC')->limit(2)->all()), "\n";
echo 'count / sum / avg / min / max: ', db()->posts->count(), ' ', db()->posts->sum('views'), ' ', round(db()->posts->avg('views'), 2), ' ',
    db()->posts->min('views'), ' ', db()->posts->max('views'), "\n";
echo 'with where: ', db()->posts->where('published', true)->sum('views'), ' ', db()->posts->where('user_id', 1)->max('title'), ' ',
    json_encode(db()->posts->where('user_id', 99)->avg('views')), ' ', db()->posts->where('user_id', 99)->sum('views'), "\n";
echo 'sum decimal: ', db()->posts->sum('price'), ' types: ', get_debug_type(db()->posts->sum('views')), ' ', get_debug_type(db()->posts->max('views')), "\n";
echo 'exists: ', json_encode([db()->posts->where('views', '>', 200)->exists(), db()->posts->where('views', '>', 500)->exists(), db()->posts->where('views', '>', 500)->doesntExist()]), "\n";
echo 'value / pluck keyed: ', db()->users->where('name', 'Bob')->value('email'), ' ', json_encode(db()->users->where('vip', true)->orderBy('id')->pluck('name', 'id')), "\n";

// ---- chunk / lazy ----
echo "\n-- chunk / lazy\n";
$seen = [];
db()->posts->chunk(4, function (array $rows, int $page) use (&$seen) {
    $seen[] = $page . ':' . names($rows, 'title');
});
echo 'chunk: ', implode(' | ', $seen), "\n";
$seen = [];
$r = db()->posts->orderBy('views', 'desc')->chunk(2, function (array $rows) use (&$seen) {
    $seen[] = names($rows, 'title');
    return false;
});
echo 'chunk stop: ', implode(' | ', $seen), ' ', json_encode($r), "\n";
$seen = [];
db()->posts->where('published', false)->chunkById(1, function (array $rows) use (&$seen) {
    foreach ($rows as $row) {
        db()->posts->update($row['id'], published: true); // changes the filtered column: chunkById is safe
        $seen[] = $row['title'];
    }
});
echo 'chunkById: ', implode(', ', $seen), ' left: ', db()->posts->where('published', false)->count(), "\n";
db()->posts->whereIn('title', $seen)->update(published: false);
$titles = [];
foreach (db()->posts->lazy(4) as $row) {
    $titles[] = $row['title'];
}
echo 'lazy: ', implode(', ', $titles), "\n";
$n = 0;
db()->posts->orderBy('id')->each(function (array $row) use (&$n) {
    $n++;
    return $n < 3;
}, 2);
echo 'each stops: ', $n, "\n";

// ---- pagination ----
echo "\n-- pagination\n";
$p = db()->posts->orderBy('id')->paginate(2, perPage: 4)->withPath('/api/posts', ['q' => 'x', 'page' => 9]);
echo 'paginate: ', json_encode(['titles' => names($p->data, 'title')] + array_diff_key($p->toArray(), ['data' => 1])), "\n";
echo 'page 1 links: ', json_encode(db()->posts->paginate(1, 4)->withPath('/p')->toArray()['links']), "\n";
$c = db()->posts->orderBy('id')->cursorPaginate(4);
echo 'cursor 1: ', names($c->data, 'title'), ' more: ', json_encode($c->hasMore()), ' prev: ', json_encode($c->prevCursor), "\n";
$c2 = db()->posts->orderBy('id')->cursorPaginate(4, $c->nextCursor);
echo 'cursor 2: ', names($c2->data, 'title'), ' more: ', json_encode($c2->hasMore()), "\n";
$c3 = db()->posts->orderBy('id')->cursorPaginate(4, $c2->prevCursor);
echo 'cursor back: ', names($c3->data, 'title'), ' prev: ', json_encode($c3->prevCursor), "\n";
$c = db()->posts->orderBy('views', 'desc')->orderBy('id')->cursorPaginate(3);
$c2 = db()->posts->orderBy('views', 'desc')->orderBy('id')->cursorPaginate(3, $c->nextCursor);
echo 'cursor desc: ', names($c->data, 'title'), ' | ', names($c2->data, 'title'), ' keys: ', json_encode(array_keys($c2->withPath('/p')->toArray())), "\n";
try {
    db()->posts->cursorPaginate(2, 'not-a-cursor');
} catch (Phpn\Http\HttpError $e) {
    echo 'bad cursor: ', $e->getCode(), "\n";
}

// ---- writes ----
echo "\n-- writes\n";
echo 'increment: ', db()->posts->where('title', 'Intro')->increment('views', 5), ' ', db()->posts->where('title', 'Intro')->value('views'), "\n";
echo 'decrement + extra: ', db()->posts->where('title', 'Intro')->decrement('views', 2, ['updated_at' => 2000]), ' ',
    json_encode(db()->posts->where('title', 'Intro')->select('views', 'updated_at')->first()), "\n";
echo 'update raw: ', db()->users->where('vip', true)->update(['score' => Db::raw('score + ?', [1])]), ' ', json_encode(db()->users->orderBy('id')->pluck('score')), "\n";
echo 'update with join: ', db()->posts->join('users', 'users.id', '=', 'posts.user_id')->where('users.country', 'de')->update(['views' => 76]), ' ',
    db()->posts->where('title', 'Hello')->value('views'), "\n";
echo 'insertOrIgnore: ', db()->users->insertOrIgnore([['name' => 'Ann 2', 'email' => 'ann@example.com'], ['name' => 'Fay', 'email' => 'fay@example.com']]),
    ' ', db()->users->count(), "\n";
echo 'upsert: ', db()->stats->upsert([['day' => '2026-01-01', 'hits' => 5], ['day' => '2026-01-02', 'hits' => 7]], 'day') > 0 ? 'ok' : 'none', ' ';
db()->stats->upsert([['day' => '2026-01-01', 'hits' => 50, 'note' => 'fixed'], ['day' => '2026-01-03', 'hits' => 1, 'note' => 'new']], ['day'], ['hits']);
echo json_encode(db()->stats->orderBy('day')->all()), "\n";
db()->stats->upsert([['day' => '2026-01-02', 'hits' => 1]], 'day', ['hits' => Db::raw('stats.hits + 100')]);
echo 'upsert expression: ', db()->stats->where('day', '2026-01-02')->value('hits'), "\n";
db()->stats->updateOrInsert(['day' => '2026-01-04'], ['hits' => 4]);
db()->stats->updateOrInsert(['day' => '2026-01-04'], ['hits' => 44]);
echo 'updateOrInsert: ', json_encode(db()->stats->where('day', '2026-01-04')->first()), ' rows: ', db()->stats->count(), "\n";
echo 'delete with join: ', db()->comments->join('posts', 'posts.id', '=', 'comments.post_id')->where('posts.title', 'Unions')->delete(), ' left: ', db()->comments->count(), "\n";
Db::transaction(function () {
    $row = db()->posts->where('title', 'Locks')->lockForUpdate()->first();
    db()->posts->update($row['id'], views: $row['views'] + 1);
    echo 'lockForUpdate: ', db()->posts->where('title', 'Locks')->sharedLock()->value('views'), "\n";
});

// ---- JSON ----
echo "\n-- json\n";
echo 'meta->lang: ', names($u->where('meta->lang', 'de')->all()), "\n";
echo 'meta->age > 30: ', names($u->where('meta->age', '>', 30)->all()), "\n";
echo 'meta->admin: ', names($u->where('meta->admin', true)->all()), ' / ', names($u->where('meta->admin', false)->all()), "\n";
echo 'whereJsonContains: ', names($u->whereJsonContains('meta->tags', 'b')->all()), ' | ', names(db()->posts->whereJsonContains('tags', 'db')->orderBy('id')->all(), 'title'),
    ' | all of: ', names(db()->posts->whereJsonContains('tags', ['db', 'sql'])->all(), 'title'), "\n";
echo 'whereJsonDoesntContain: ', names(db()->posts->whereNotNull('tags')->whereJsonDoesntContain('tags', 'db')->orderBy('id')->all(), 'title'), "\n";
echo 'whereJsonLength: ', names(db()->posts->whereJsonLength('tags', '>=', 2)->orderBy('id')->all(), 'title'), "\n";
echo 'orderBy json: ', names($u->reorder('meta->lang', 'desc')->whereNotNull('meta')->all()), "\n";

// ---- models ----
echo "\n-- models\n";
echo 'scope (in place): ', names(Post::popular(100)->orderBy('id')->get(), 'title'), ' | default arg: ', names(Post::query()->popular()->orderBy('id')->get(), 'title'), "\n";
echo 'scopes chained: ', names(Post::published()->popular(70)->orderBy('views', 'desc')->get(), 'title'), "\n";
echo 'static builder methods: ', names(Post::whereNotNull('tags')->orderByDesc('price')->limit(2)->get(), 'title'), "\n";
echo 'whereHas: ', names(User::whereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 100))->orderBy('id')->get()), "\n";
echo 'has / doesntHave: ', names(User::has('posts', '>=', 2)->orderBy('id')->get()), ' | ', names(User::doesntHave('posts')->orderBy('id')->get()), "\n";
echo 'whereHas on relation conditions: ', names(User::whereHas('publishedPosts')->orderBy('id')->get()), "\n";
echo 'withCount: ', implode(', ', array_map(fn (User $u) => "$u->name:$u->posts_count", User::withCount('posts')->where('id', '<=', 4)->orderBy('id')->get()->all())), "\n";
echo 'orWhere grouped with relation: ', names(User::find(2)->posts()->where('views', '>', 100)->orWhere('title', 'Intro')->orWhere('title', 'Hello')->orderBy('id')->get(), 'title'), "\n";
echo 'aggregates: ', Post::published()->sum('views'), ' ', Post::query()->max('price'), ' ', User::where('vip', true)->avg('score'), "\n";
echo 'firstWhere / value: ', Post::query()->firstWhere('title', 'Joins')?->views, ' ', Post::where('id', 2)->value('title'), "\n";
$chunks = [];
Post::query()->chunk(4, function (array $models) use (&$chunks) {
    $chunks[] = get_class($models[0]) . ' x' . count($models);
});
echo 'model chunk: ', implode(', ', $chunks), "\n";
$t = [];
foreach (Post::published()->lazy(2) as $p) {
    $t[] = $p->title;
}
echo 'model lazy: ', implode(', ', $t), "\n";
$c = Post::query()->latest()->cursorPaginate(4);
echo 'model cursor: ', names($c->data, 'title'), ' ', json_encode(array_keys($c->toArray())), "\n";
echo 'model increment: ', Post::where('title', 'Draft')->increment('views', 3), "\n";
$p = Post::query()->firstWhere('title', 'Draft');
echo '  views / updated_at: ', $p->views, ' ', $p->updated_at, "\n";
Model::$now = 3000;
echo 'model upsert: ', Post::query()->upsert([['id' => $p->id, 'user_id' => 1, 'title' => 'Draft 2', 'views' => 0]], 'id') > 0 ? 'ok' : 'none',
    ' ', json_encode(Post::find($p->id)), "\n";
echo 'firstOrCreate: ', User::query()->firstOrCreate(['email' => 'bob@example.com'], ['name' => 'X'])->name, ' ',
    User::query()->firstOrCreate(['email' => 'gus@example.com'], ['name' => 'Gus'])->name, ' ', User::count(), "\n";
echo 'updateOrCreate: ', json_encode(User::query()->updateOrCreate(['email' => 'gus@example.com'], ['score' => 7])->score), ' ', User::count(), "\n";
echo 'toBase rows: ', json_encode(Post::where('id', 1)->toBase()->select('title')->first()), "\n";
try {
    Post::query()->nonsense();
} catch (BadMethodCallException $e) {
    echo $e->getMessage(), "\n";
}
echo 'relation delete keeps OR inside: ', User::find(4)->posts()->where('views', '>', 1000)->orWhere('title', 'Hello')->delete(), ' ', Post::count(), "\n";
