<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Collection, eager loading constraints / loadMissing / counts and aggregates (no N+1), whereHas on every
// relation kind, the SoftDeletes trait, Scope classes, hidden / visible / appends, touch / fresh / is

use App\Models\Comment;
use App\Models\Country;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Scopes\ApprovedScope;
use Phpn\Collection;
use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1000;

/** runs $fn and returns "<queries> queries" */
function queries(Db $db, Closure $fn): string
{
    $n = $db->queryCount;
    $fn();
    return ($db->queryCount - $n) . ' queries';
}

echo "-- Collection\n";
$c = collect([3, 1, 4, 1, 5, 9, 2, 6]);
echo 'basics: ', count($c), ' ', $c[2], ' ', $c->first(), ' ', $c->last(), ' ', $c->sum(), ' ', $c->avg(), ' ', $c->min(), ' ', $c->max(), ' ', $c->median(), "\n";
echo 'chain: ', $c->filter(fn ($x) => $x > 2)->map(fn ($x) => $x * 10)->values()->implode(','), ' | ', $c->unique()->sort()->values()->implode(' '), ' | ', $c->sortDesc()->take(3)->implode(' '), "\n";
echo 'json: ', json_encode($c->chunk(3)), ' ', json_encode($c->reject(fn ($x) => $x < 5)), ' ', json_encode($c->reverse()->values()->all()), "\n";
echo 'reduce / contains: ', $c->reduce(fn ($carry, $x) => $carry + $x, 100), ' ', var_export($c->contains(9), true), ' ', var_export($c->contains(fn ($x) => $x > 8), true), ' ', var_export($c->contains(7), true), ' ', var_export($c->every(fn ($x) => $x > 0), true), "\n";
$people = Collection::make([
    ['name' => 'Ann', 'team' => 'red', 'age' => 31],
    ['name' => 'Bob', 'team' => 'blue', 'age' => 25],
    ['name' => 'Cid', 'team' => 'red', 'age' => 40],
]);
echo 'pluck: ', json_encode($people->pluck('name')), ' ', json_encode($people->pluck('age', 'name')), "\n";
echo 'keyBy / groupBy: ', json_encode($people->keyBy('name')->keys()), ' ', json_encode($people->groupBy('team')->map(fn (Collection $g) => $g->pluck('name'))), "\n";
echo 'sortBy: ', $people->sortBy('age')->pluck('name')->implode(','), ' ', $people->sortByDesc(fn ($p) => $p['age'])->pluck('name')->implode(','), "\n";
echo 'where: ', $people->where('age', '>', 30)->pluck('name')->implode(','), ' ', $people->where('team', 'blue')->count(), ' ', $people->firstWhere('team', 'red')['name'], ' ', $people->whereIn('name', ['Bob', 'Zed'])->count(), "\n";
echo 'countBy / partition: ', json_encode($people->countBy('team')), ' ', json_encode(array_map(fn (Collection $p) => $p->pluck('name')->values(), $people->partition(fn ($p) => $p['age'] < 35))), "\n";
echo 'mapWithKeys / flatMap: ', json_encode($people->mapWithKeys(fn ($p) => [$p['name'] => $p['age']])), ' ', json_encode(collect([[1, 2], [3], []])->collapse()), ' ', json_encode($people->flatMap(fn ($p) => [$p['name'], $p['age']])->take(4)), "\n";
$seen = [];
$people->each(function ($p) use (&$seen) {
    $seen[] = $p['name'];
    return $p['name'] !== 'Bob'; // false stops
});
echo 'each: ', implode(',', $seen), ' | empty: ', var_export(collect()->isEmpty(), true), ' ', var_export(collect([0])->isNotEmpty(), true), ' ', json_encode(collect()->first()), ' ', collect()->sum(), "\n";
echo 'push / put / forget: ', json_encode(collect([1])->push(2, 3)->put(5, 'x')->forget(0)->all()), ' ', json_encode(collect(['a' => 1, 'b' => 2, 'c' => 3])->only('a', 'c')), ' ', json_encode(collect(['a' => 1, 'b' => 2])->except(['a'])), "\n";
echo 'join / times: ', collect(['a', 'b', 'c'])->join(', ', ' and '), ' ', Collection::times(3, fn ($i) => $i * $i)->implode(' '), ' ', json_encode(collect([[1, [2]], 3])->flatten()), "\n";

echo "\n-- models\n";
$uz = Country::create(name: 'Uzbekistan');
$kz = Country::create(name: 'Kazakhstan');
$ann = User::create(name: 'Ann', password: 'secret', country_id: $uz->id);
$bob = User::create(name: 'Bob', password: 'secret', country_id: $uz->id);
$cid = User::create(name: 'Cid', password: 'secret', country_id: $kz->id);
User::create(name: 'Dee', password: 'secret');
$titles = ['Ann' => [['Hello', 12, true], ['Draft', 0, false], ['Deep dive', 120, true]], 'Bob' => [['Bob says', 30, true]], 'Cid' => [['Cid draft', 5, false]]];
foreach ([$ann, $bob, $cid] as $u) {
    foreach ($titles[$u->name] as [$t, $v, $pub]) {
        $p = $u->posts()->create(title: $t, views: $v, published: $pub);
        foreach (range(1, $v > 50 ? 3 : ($v > 0 ? 1 : 0)) as $i) {
            if ($v > 0) {
                $p->comments()->create(body: "$t #$i", approved: $i !== 2);
            }
        }
    }
}
$php = Tag::create(name: 'php');
$news = Tag::create(name: 'news');
Post::find(1)->tags()->attach([$php->id => ['note' => 'main'], $news->id]);
Post::find(3)->tags()->attach($php);

$users = User::query()->orderBy('id')->get();
echo 'get(): ', get_class($users), ' ', count($users), ' ', $users[0]->name, ' ', $users->last()->name, ' ', $users->pluck('name')->implode(','), "\n";
echo 'keyBy / find / modelKeys: ', json_encode($users->keyBy('id')->map(fn (User $u) => $u->name)), ' ', $users->find(2)?->name, ' ', json_encode($users->modelKeys()), "\n";
echo 'contains model: ', var_export($users->contains($bob), true), ' ', var_export($users->contains(User::find(4)), true), ' is: ', var_export($ann->is(User::find($ann->id)), true), ' ', var_export($ann->isNot($bob), true), "\n";
echo 'all(): ', get_class(Post::all()), ' ', Post::all()->sum('views'), ' ', Post::all()->groupBy('published')->map(fn (Collection $g) => $g->count())->toJson(), ' ', Post::all()->sortByDesc('views')->first()->title, "\n";
echo 'json: ', json_encode(User::query()->orderBy('id')->limit(2)->get()), "\n";

echo "\n-- eager loading constraints (no N+1)\n";
echo 'with closure: ', queries($db, function () {
    foreach (User::with(['posts' => fn (ModelQuery $q) => $q->where('published', true)])->orderBy('id')->get() as $u) {
        echo $u->name, '=', $u->posts->pluck('title')->implode('/') ?: '-', ' ';
    }
}), "\n";
echo 'nested with closure: ', queries($db, function () {
    $users = User::with('posts', ['posts.comments' => fn (ModelQuery $q) => $q->where('body', 'like', '%#1')])->orderBy('id')->get();
    foreach ($users as $u) {
        echo $u->name, ':', $u->posts->map(fn (Post $p) => count($p->comments))->implode('+'), ' ';
    }
}), "\n";
echo 'global scope in eager load: ', Post::with('comments')->find(3)->comments->pluck('body')->implode(', '), ' | without: ',
    Post::with(['comments' => fn (ModelQuery $q) => $q->withoutGlobalScope(ApprovedScope::class)])->find(3)->comments->count(), "\n";
$users = User::query()->orderBy('id')->get();
echo 'load(): ', queries($db, fn () => $users->load(['posts' => fn (ModelQuery $q) => $q->where('views', '>', 5)])), ' ', $users->map(fn (User $u) => count($u->posts))->implode(','), "\n";
echo 'loadMissing(): ', queries($db, fn () => $users->loadMissing('posts.comments', 'country')), ' then ', queries($db, fn () => $users->loadMissing('posts.comments', 'country')),
    ' ', $users[0]->posts->pluck('title')->implode('/'), ' ', $users[0]->country->name, "\n";
$p = Post::find(1);
echo 'model loadMissing: ', queries($db, fn () => $p->loadMissing('user.country', 'tags')), ' ', $p->user->country->name, ' ', $p->tags->pluck('name')->implode(','), ' ', $p->tags[0]->pivot->note, "\n";
echo 'without(): ', count(Post::with('tags', 'user')->without('tags')->getEagerLoads()), ' withWhereHas: ',
    User::withWhereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 20))->orderBy('id')->get()->map(fn (User $u) => $u->name . ':' . $u->posts->pluck('title')->implode('/'))->implode(' '), "\n";
$deep = Country::with('posts.comments')->orderBy('id')->get();
echo 'through + nested: ', $deep->map(fn (Country $c) => $c->name . '=' . $c->posts->count() . '/' . $c->posts->sum(fn (Post $p) => count($p->comments)))->implode(' '), "\n";

echo "\n-- counts and aggregates\n";
echo 'withCount: ', queries($db, function () {
    $us = User::withCount('posts', ['posts as published_count' => fn (ModelQuery $q) => $q->where('published', true)])->orderBy('id')->get();
    echo $us->map(fn (User $u) => "$u->name:$u->posts_count/$u->published_count")->implode(' '), ' ';
}), "\n";
echo 'pivot / through / scoped counts: ', Post::withCount('tags', 'comments')->orderBy('id')->get()->map(fn (Post $p) => "$p->id:$p->tags_count/$p->comments_count")->implode(' '),
    ' | ', Tag::withCount('posts')->orderBy('id')->get()->map(fn (Tag $t) => "$t->name:$t->posts_count")->implode(' '),
    ' | ', Country::withCount('posts')->orderBy('id')->get()->map(fn (Country $c) => "$c->name:$c->posts_count")->implode(' '), "\n";
$us = User::withSum('posts', 'views')->withMax('posts', 'views')->withAvg('posts', 'views')->withExists('posts')->orderBy('id')->get();
echo 'withSum / Max / Avg / Exists: ', $us->map(fn (User $u) => $u->name . ':' . json_encode([$u->posts_sum_views, $u->posts_max_views, $u->posts_avg_views === null ? null : (string)$u->posts_avg_views, $u->posts_exists]))->implode(' '), "\n";
echo 'aggregates in JSON: ', json_encode(User::withCount('posts')->find(2)), "\n";
$users = User::query()->orderBy('id')->get();
echo 'loadCount: ', queries($db, fn () => $users->loadCount('posts')), ' ', $users->pluck('posts_count')->implode(','), ' ', Post::find(3)->loadCount('comments')->comments_count, "\n";

echo "\n-- whereHas\n";
$names = fn (Collection $c) => $c->pluck('name')->implode(',') ?: '-';
echo 'nested has: ', $names(User::has('posts.comments')->orderBy('id')->get()), ' | >= 2: ', $names(User::has('posts.comments', '>=', 2)->orderBy('id')->get()),
    ' | doesntHave nested: ', $names(User::doesntHave('posts.comments')->orderBy('id')->get()), "\n";
echo 'pivot: ', $names(Tag::whereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 50))->orderBy('id')->get()), ' | ',
    Post::whereHas('tags', fn (ModelQuery $q) => $q->where('name', 'news'))->pluck('title')[0], "\n";
echo 'through: ', $names(Country::whereHas('posts', fn (ModelQuery $q) => $q->where('published', false))->orderBy('id')->get()), ' | belongsTo: ',
    Post::whereRelation('user', 'name', 'Bob')->count(), "\n";
echo 'orWhereHas: ', $names(User::where('name', 'Dee')->orWhereHas('posts', fn (ModelQuery $q) => $q->where('views', '>', 100))->orderBy('id')->get()),
    ' | orWhereDoesntHave: ', $names(User::where('name', 'Ann')->orWhereDoesntHave('posts')->orderBy('id')->get()), "\n";
echo 'local scope + has: ', $names(User::named('C')->has('posts')->get()), "\n";

echo "\n-- soft deletes (trait)\n";
$draft = Post::find(2);
echo 'uses: ', var_export(Post::usesSoftDeletes(), true), ' delete: ', var_export($draft->delete(), true), ' trashed: ', var_export($draft->trashed(), true), ' ', $draft->deleted_at, "\n";
echo 'counts: ', Post::count(), ' ', Post::withTrashed()->count(), ' ', Post::onlyTrashed()->count(), ' ', Post::withTrashed()->withoutTrashed()->count(), ' relation: ', $ann->posts()->count(), ' eager: ', count(User::with('posts')->find($ann->id)->posts), "\n";
echo 'restore: ', var_export(Post::withTrashed()->find(2)->restore(), true), ' ', Post::count(), ' forceDelete: ', var_export(Post::find(5)->forceDelete(), true), ' ', Post::withTrashed()->count(), "\n";

echo "\n-- serialization\n";
$u = User::find(1);
echo 'hidden + appends: ', json_encode($u), "\n";
echo 'makeVisible / makeHidden / append: ', json_encode($u->makeVisible('password')->makeHidden('country_id', 'initial')), "\n";
echo 'collection: ', json_encode(User::query()->orderBy('id')->limit(2)->get()->makeHidden('initial', 'country_id')), "\n";
echo 'hidden relation: ', json_encode(Post::with('user')->find(1)->makeHidden('user', 'views')), "\n";

echo "\n-- touch / fresh\n";
Model::$now = 2000;
echo 'touch: ', var_export($u->touch(), true), ' ', $u->updated_at, ' ', User::find(1)->makeVisible('updated_at')->updated_at, "\n";
$stale = Post::find(1);
Post::where('id', 1)->update(['title' => 'Hello again']);
$fresh = $stale->fresh('user');
echo 'fresh: ', $stale->title, ' -> ', $fresh->title, ' ', $fresh->user->name, ' ', var_export($fresh->is($stale), true), ' ', var_export((new Post())->fresh(), true), "\n";
