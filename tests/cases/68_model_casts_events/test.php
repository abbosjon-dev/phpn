<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model: CASTS, accessors (APPENDS) and mutators, model events (booted(), observers, cancelling, withoutEvents),
// global scopes (withoutGlobalScope) and local scopes, firstOrCreate / updateOrCreate, instance increment

use App\Models\Article;
use App\Models\Member;
use App\Models\Order;
use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1000;

function log_flush(): string
{
    $s = implode('; ', Article::$log) ?: '-';
    Article::$log = [];
    return $s;
}

// ---- accessors / mutators ----
echo "-- accessors / mutators\n";
$m = Member::create(first_name: 'Ann', last_name: 'Lee', email: '  Ann@Example.COM ', password: 'secret');
echo 'mutated: ', $m->email, ' ', $m->password, "\n";
echo 'accessor: ', $m->full_name, ' ', $m->initials, ' isset: ', json_encode([isset($m->full_name), isset($m->nothing)]), "\n";
echo 'json (HIDDEN + APPENDS): ', json_encode($m), "\n";
$row = db()->from('members')->find($m->id);
echo 'stored: ', $row['email'], ' ', $row['password'], "\n";
$m2 = Member::find($m->id);
echo 'read (no mutator on load): ', $m2->password, "\n";
$m2->update(email: 'ANN@NEW.ORG');
echo 'update mutates: ', Member::find($m->id)->email, "\n";
$m2->forceFill(['email' => 'RAW@X']);
echo 'forceFill mutates too: ', $m2->email, "\n";

// ---- casts ----
echo "\n-- casts\n";
$o = Order::create(member_id: $m->id, total: 12.5, paid: 1, meta: ['gift' => true, 'note' => 'hi'], qty: '3', placed_at: 1767225600, shipped_on: '2026-01-03 10:20:30', seen: '2026-01-02 00:00:00');
echo 'after create: ', json_encode([$o->total, $o->paid, $o->meta, $o->qty, $o->placed_at, $o->shipped_on, $o->seen]), "\n";
$o = Order::find($o->id);
echo 'read back: ', json_encode([$o->total, $o->paid, $o->meta, $o->qty, $o->placed_at, $o->shipped_on, $o->seen]), "\n";
$raw = db()->from('orders')->select('total', 'qty', 'meta', 'shipped_on', 'seen')->find($o->id);
echo 'stored: ', json_encode([(float)$raw['total'], $raw['qty'], json_decode((string)$raw['meta'], true), $raw['shipped_on'], (int)$raw['seen']]), "\n";
$o->meta = ['gift' => false];
$o->save();
echo 'array cast saved: ', json_encode(Order::find($o->id)->meta), "\n";
$empty = Order::create(member_id: $m->id);
echo 'nulls stay null: ', json_encode([$empty->meta, $empty->placed_at, $empty->seen, $empty->total, $empty->paid]), "\n";
echo 'castValue: ', json_encode([Model::castValue('bool', 'f'), Model::castValue('bool', 't'), Model::castValue('decimal:1', '2.25'),
    Model::castValue('datetime:Y/m/d', 86400), Model::castValue('json', '[1,2]'), Model::castValue('string', 5)]), "\n";

// ---- events and observers ----
echo "\n-- events\n";
$a = Article::create(title: 'Hello World');
echo 'create: ', log_flush(), ' | slug: ', $a->slug, "\n";
$a->update(title: 'Hello Again');
echo 'update: ', log_flush(), "\n";
$f = Article::create(title: 'forbidden');
echo 'cancelled: ', log_flush(), ' | id: ', $f->id, ' rows: ', Article::count(), "\n";
$a->title = 'forbidden';
$a->save();
echo 'cancelled update: ', log_flush(), ' | stored: ', Article::find($a->id)->title, "\n";
$a->title = 'Hello Again';
$l = Article::create(title: 'Locked', status: 'locked');
log_flush();
echo 'delete refused: ', json_encode($l->delete()), ' ', log_flush(), ' | still there: ', json_encode(Article::find($l->id) !== null), "\n";
echo 'soft delete: ', json_encode($a->delete()), ' ', log_flush(), "\n";
echo 'restore: ', json_encode($a->restore()), ' ', log_flush(), "\n";
Model::withoutEvents(function () {
    Article::create(title: 'Quiet One');
});
echo 'withoutEvents: ', log_flush(), ' | slug not set: ', json_encode(Article::query()->firstWhere('title', 'Quiet One')->slug), "\n";
Article::where('title', 'Quiet One')->update(views: 3);
echo 'query update fires no events: ', log_flush(), "\n";
Article::listen('saved', fn (Article $x) => Article::$log[] = "saved #$x->id");
$q = Article::create(title: 'Extra Listener');
echo 'listen(): ', log_flush(), "\n";

// ---- scopes ----
echo "\n-- scopes\n";
foreach ([['Alpha', 'published', 15, false], ['Beta', 'published', 5, false], ['Gamma', 'published', 50, true], ['Delta', 'draft', 30, false]] as [$t, $s, $v, $h]) {
    Article::withoutEvents(fn () => Article::create(title: $t, status: $s, views: $v, hidden: $h));
}
$titles = fn (iterable $rows) => implode(', ', array_map(fn (Article $x) => $x->title, is_array($rows) ? $rows : $rows->all())) ?: '-';
echo 'global scope: ', Article::count(), ' visible, ', Article::query()->withoutGlobalScope('visible')->count(), ' in all, ',
    Article::query()->withoutGlobalScopes()->withTrashed()->count(), ' with trashed', "\n";
echo 'local scope with arg: ', $titles(Article::status('published')->orderBy('id')->get()), "\n";
echo 'chained scopes: ', $titles(Article::status('published')->popular()->get()), ' | ', $titles(Article::popular()->status('draft')->get()), "\n";
echo 'orWhere keeps the scope: ', $titles(Article::where('title', 'Gamma')->orWhere('title', 'Alpha')->get()), "\n";
echo 'whereIn / find with scope: ', $titles(Article::query()->whereIn('title', ['Gamma', 'Beta'])->get()), ' ', json_encode(Article::find(Article::query()->withoutGlobalScope('visible')->firstWhere('title', 'Gamma')->id)), "\n";
echo 'scope in when(): ', $titles(Article::query()->when(true, fn (ModelQuery $q) => $q->popular())->orderBy('views', 'desc')->get()), "\n";
echo 'aggregates with scope: ', Article::query()->sum('views'), ' ', Article::query()->withoutGlobalScope('visible')->sum('views'), "\n";
echo 'paginate with scope: ', Article::query()->orderBy('id')->paginate(1, 2)->total, "\n";

// ---- firstOrCreate / updateOrCreate / increment ----
echo "\n-- helpers\n";
Model::$now = 2000;
$x = Article::query()->firstOrCreate(['title' => 'Alpha'], ['status' => 'x']);
echo 'firstOrCreate existing: ', $x->status, ' ', log_flush(), "\n";
$x = Article::query()->firstOrCreate(['title' => 'Omega'], ['status' => 'new']);
echo 'firstOrCreate new: ', $x->status, ' ', $x->slug, ' ', log_flush(), "\n";
$x = Article::query()->updateOrCreate(['title' => 'Omega'], ['status' => 'done']);
echo 'updateOrCreate: ', $x->status, ' ', log_flush(), "\n";
$n = Article::query()->firstOrNew(['title' => 'Unsaved']);
echo 'firstOrNew: ', $n->id, ' ', $n->title, "\n";
echo 'instance increment: ', $x->increment('views', 5), ' ', $x->views, ' ', $x->updated_at, ' db: ', Article::find($x->id)->views, "\n";
echo 'instance decrement: ', $x->decrement('views'), ' ', Article::find($x->id)->views, "\n";
