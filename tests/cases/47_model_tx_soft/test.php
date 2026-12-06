<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model timestamps / soft deletes, Db::transaction (nested SAVEPOINTs), $db->timestamps() / softDeletes()

use App\Models\Account;
use App\Models\Author;
use App\Models\Comment;
use App\Models\Post;
use Phpn\Model;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');

function titles(iterable $posts): string
{
    return implode(', ', array_map(fn (Post $p) => $p->title, is_array($posts) ? $posts : $posts->all())) ?: '-';
}

// ---- timestamps ----
Model::$now = 1000;
$ann = Author::create(name: 'Ann');
$a = Post::create(author_id: $ann->id, title: 'First');
echo "create: {$a->created_at} {$a->updated_at} ", var_export($a->deleted_at, true), "\n";
Model::$now = 1100;
$a->update(title: 'First!');
echo "update: {$a->created_at} {$a->updated_at} | db: ", json_encode(Post::find($a->id)), "\n";
$b = new Post(author_id: $ann->id, title: 'Second');
Model::$now = 1200;
$b->save();
echo "save new: {$b->id} {$b->created_at} {$b->updated_at}\n";
Model::$now = 1300;
echo 'query update: ', Post::where('id', $b->id)->update(views: 5), ' ', json_encode(db()->from('posts')->find($b->id)), "\n";
$c = Post::create(author_id: $ann->id, title: 'Third', created_at: 500);
echo "given created_at: {$c->created_at} {$c->updated_at}\n";
$cm = Comment::create(post_id: $a->id, body: 'Nice');
echo 'comment (created_at only): ', json_encode($cm), "\n";
$acc = Account::create(name: 'cash', balance: 10);
echo 'TIMESTAMPS = false: ', json_encode($acc), "\n";

// ---- soft deletes ----
Model::$now = 2000;
echo 'delete: ', var_export($b->delete(), true), ' trashed: ', var_export($b->trashed(), true), ' ', $b->deleted_at, ' ', $b->updated_at, "\n";
echo 'all: ', titles(Post::all()), ' | count: ', Post::count(), "\n";
echo 'find trashed: ', var_export(Post::find($b->id), true), "\n";
echo 'withTrashed: ', titles(Post::withTrashed()->oldest()->get()), ' | ', Post::withTrashed()->count(), "\n";
echo 'onlyTrashed: ', titles(Post::onlyTrashed()->get()), ' | ', Post::onlyTrashed()->where('title', 'Second')->exists() ? 'yes' : 'no', "\n";
echo 'withTrashed()->find: ', Post::withTrashed()->find($b->id)?->title, "\n";
echo 'row still there: ', count(db()->from('posts')->all()), "\n";
echo 'paginate: ', json_encode(Post::query()->paginate(1, 10)->total), ' pluck: ', json_encode(Post::query()->pluck('title')), "\n";

// relations and eager loading skip trashed rows
$ann = Author::find($ann->id);
echo 'hasMany: ', titles($ann->posts()->get()), ' | count ', $ann->posts()->count(), ' | withTrashed ', $ann->posts()->withTrashed()->count(), "\n";
$authors = Author::with('posts', 'allPosts')->get();
echo 'eager: ', titles($authors[0]->posts), ' | all: ', titles($authors[0]->allPosts), "\n";
$cm2 = Comment::create(post_id: $b->id, body: 'On a trashed post');
echo 'belongsTo trashed: ', var_export($cm2->post(), true), ' eager: ', var_export(Comment::with('post')->find($cm2->id)->post, true), "\n";

// restore / forceDelete
Model::$now = 3000;
echo 'restore: ', var_export($b->restore(), true), ' ', var_export($b->trashed(), true), ' ', var_export($b->deleted_at, true), ' ', $b->updated_at, ' | ', titles(Post::query()->oldest()->get()), "\n";
echo 'forceDelete: ', var_export($c->forceDelete(), true), ' rows: ', count(db()->from('posts')->all()), "\n";

// query-level delete / restore / forceDelete
Model::$now = 4000;
echo 'query delete: ', Post::where('views', 5)->delete(), ' | ', titles(Post::all()), ' | trashed at ', Post::onlyTrashed()->first()?->deleted_at, "\n";
echo 'query restore: ', Post::where('title', 'Second')->restore(), ' | ', titles(Post::query()->oldest()->get()), "\n";
$cm->delete();
echo 'comments: ', Comment::count(), ' / ', Comment::withTrashed()->count(), ' forceDelete trashed: ', Comment::onlyTrashed()->forceDelete(), ' / ', Comment::withTrashed()->count(), "\n";
echo 'forceDelete skips trashed: ', Comment::where('id', $cm2->id)->delete(), ' ', Comment::query()->forceDelete(), ' ', Comment::withTrashed()->count(), "\n";
echo 'non-soft model restore: ', var_export($acc->restore(), true), ' trashed: ', var_export($acc->trashed(), true), "\n";

// ---- transactions ----
$r = Db::transaction(function () {
    Account::create(name: 'bank', balance: 50);
    return 'committed';
});
echo $r, ': ', Account::count(), ' level: ', Db::transactionLevel(), "\n";

try {
    Db::transaction(function (Db $db) {
        Account::create(name: 'temp', balance: 1);
        echo 'inside: ', Account::count(), ' level ', Db::transactionLevel(), ' same db: ', var_export($db === db(), true), "\n";
        throw new RuntimeException('boom');
    });
} catch (RuntimeException $e) {
    echo 'rolled back (', $e->getMessage(), '): ', Account::count(), ' level: ', Db::transactionLevel(), "\n";
}

function transfer(string $from, string $to, int $amount): void
{
    Db::transaction(function () use ($from, $to, $amount) {
        $a = Account::where('name', $from)->first();
        $b = Account::where('name', $to)->first();
        $b->update(balance: $b->balance + $amount);
        if ($a->balance < $amount) {
            throw new RuntimeException("not enough money in $from");
        }
        $a->update(balance: $a->balance - $amount);
    });
}

function balances(): string
{
    return implode(' ', array_map(fn (Account $a) => "$a->name=$a->balance", Account::query()->oldest()->get()->all()));
}

// nested: the inner failure rolls back only the inner part
Db::transaction(function () {
    transfer('bank', 'cash', 20);
    try {
        transfer('cash', 'bank', 500);
    } catch (RuntimeException $e) {
        echo 'inner: ', $e->getMessage(), ' level ', Db::transactionLevel(), "\n";
    }
    echo 'in outer: ', balances(), "\n";
});
echo 'after: ', balances(), "\n";

// an outer failure rolls back the committed inner transactions too
try {
    Db::transaction(function () {
        transfer('bank', 'cash', 5);
        Db::transaction(fn () => Account::create(name: 'nested', balance: 1));
        echo 'before failure: ', balances(), "\n";
        throw new LogicException('outer failed');
    });
} catch (LogicException $e) {
    echo $e->getMessage(), ': ', balances(), "\n";
}

// manual control; the instance call (db()->transaction) still works
Db::beginTransaction();
Account::create(name: 'manual', balance: 0);
Db::beginTransaction();
Account::where('name', 'manual')->update(balance: 7);
Db::rollBack();
Db::commit();
echo 'manual: ', balances(), "\n";
echo 'instance: ', db()->transaction(fn (Db $d) => $d->from('accounts')->count()), "\n";
try {
    Db::commit();
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
echo 'types kept: ', json_encode(Post::find($a->id)), "\n";
