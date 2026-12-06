<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model belongsToMany: pivot tables, ->pivot, withPivot / withTimestamps, eager loading, attach / detach / sync / toggle

use App\Models\AudioTrack;
use App\Models\Post;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use Phpn\Model;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1000;

function names(iterable $models): string
{
    return implode(', ', array_map(fn (Model $m) => $m instanceof Post ? $m->title : $m->name, is_array($models) ? $models : $models->all())) ?: '-';
}

function pivots(iterable $tags): string
{
    return implode(', ', array_map(fn (Tag $t) => $t->name . '(' . var_export($t->pivot->note, true) . ' ' . $t->pivot->created_at . '/' . $t->pivot->updated_at . ')', is_array($tags) ? $tags : $tags->all())) ?: '-';
}

function pivotRows(): string
{
    return json_encode(db()->sql('SELECT post_id, tag_id, note FROM post_tag ORDER BY post_id, tag_id'));
}

$a = Post::create(title: 'Alpha');
$b = Post::create(title: 'Beta');
$c = Post::create(title: 'Gamma');
$php = Tag::create(name: 'php');
$c99 = Tag::create(name: 'c');
$web = Tag::create(name: 'web');
$db1 = Tag::create(name: 'db');

echo 'pivot tables: ', $a->tags()->pivotRelation()->table, ' ', $php->posts()->pivotRelation()->table, ' ',
    (new AudioTrack())->tags()->pivotRelation()->table, ' ', json_encode(Post::query()->pivotRelation()), "\n";

echo "\n-- attach\n";
$a->tags()->attach($php->id);
Model::$now = 1100;
$a->tags()->attach([$c99->id, $web->id], ['note' => 'bulk']);
$a->tags()->attach($db1, ['note' => 'model']);
$b->tags()->attach([$php->id => ['note' => 'first'], $web->id]);
$c->plainTags()->attach(['2', 4]);
echo 'rows: ', pivotRows(), "\n";
echo 'a: ', pivots($a->tags()->get()), "\n";
echo 'a->tags (loaded once): ', names($a->tags), ' | ', var_export($a->relationLoaded('tags'), true), "\n";
echo 'b plain: ', names($b->plainTags()->oldest()->get()), ' pivot keys: ', json_encode($b->plainTags()->oldest()->first()->pivot), "\n";
echo 'inverse: ', names($web->posts()->get()), ' | ', names($php->posts), "\n";
echo 'count / exists: ', $a->tags()->count(), ' ', var_export($c->tags()->exists(), true), ' ', var_export((new Post())->tags()->exists(), true), "\n";
echo 'where / find: ', names($a->tags()->where('name', 'like', '%b%')->get()), ' | ', $a->tags()->find($web->id)?->name, ' | ', var_export($b->tags()->find($c99->id), true), "\n";
echo 'wherePivot: ', names($a->notedTags()->get()), ' | ', names($a->tags()->wherePivot('note', 'bulk')->get()), "\n";
echo 'pluck / paginate: ', json_encode($a->tags()->pluck('name')), ' ', json_encode($a->tags()->paginate(2, 3)), "\n";
echo 'not a pivot model: ', var_export($a->pivot, true), ' ', var_export(isset($a->pivot), true), "\n";

echo "\n-- eager loading\n";
$before = $db->queryCount;
$posts = Post::with('tags')->oldest()->get();
echo 'queries: ', $db->queryCount - $before, "\n";
foreach ($posts as $p) {
    echo "  {$p->title}: ", pivots($p->tags), "\n";
}
$before = $db->queryCount;
$tags = Tag::with('posts.tags')->orderBy('name')->get();
echo 'nested queries: ', $db->queryCount - $before, "\n";
foreach ($tags as $t) {
    echo "  {$t->name}: ", implode('; ', array_map(fn (Post $p) => $p->title . ' [' . names($p->tags) . ']', $t->posts->all())), "\n";
}
echo 'load: ', names($c->load('plainTags')->plainTags), "\n";
echo 'json: ', json_encode(Post::with('tags')->find($b->id)), "\n";
echo 'empty: ', json_encode(Post::with('tags')->whereIn('id', [])->get()), ' ', json_encode((new Post())->tags), "\n";

echo "\n-- detach\n";
echo 'detach one: ', $a->tags()->detach($c99->id), ' -> ', names($a->tags()->get()), "\n";
echo 'detach list: ', $a->tags()->detach([$db1, $web->id, 999]), ' -> ', names($a->tags()->get()), "\n";
echo 'detach []: ', $a->tags()->detach([]), "\n";
echo 'detach all: ', $b->tags()->detach(), ' -> ', names($b->tags()->get()), ' rows: ', pivotRows(), "\n";

echo "\n-- sync / toggle\n";
Model::$now = 1200;
echo 'sync: ', json_encode($a->tags()->sync([$web->id, $c99->id, $php->id])), ' -> ', names($a->tags()->get()), "\n";
Model::$now = 1300;
echo 'sync attrs: ', json_encode($a->tags()->sync([$web->id => ['note' => 'kept'], $db1->id => ['note' => 'new']])), ' -> ', pivots($a->tags()->get()), "\n";
echo 'sync same: ', json_encode($a->tags()->sync([$web->id, $db1->id])), "\n";
echo 'sync models: ', json_encode($b->plainTags()->sync([$php, $web])), ' -> ', names($b->plainTags()->oldest()->get()), "\n";
echo 'syncWithoutDetaching: ', json_encode($b->plainTags()->syncWithoutDetaching([$c99->id, $php->id])), ' -> ', names($b->plainTags()->oldest()->get()), "\n";
echo 'sync []: ', json_encode($c->plainTags()->sync([])), ' -> ', names($c->plainTags()->get()), "\n";
Model::$now = 1400;
echo 'toggle: ', json_encode($a->tags()->toggle([$web->id, $php->id])), ' -> ', pivots($a->tags()->get()), "\n";
echo 'toggle one: ', json_encode($a->tags()->toggle($web)), ' -> ', names($a->tags()->get()), "\n";
Model::$now = 1500;
echo 'updateExistingPivot: ', $a->tags()->updateExistingPivot($db1->id, ['note' => 'changed']), ' ', $a->tags()->updateExistingPivot($c99->id, ['note' => 'x']), ' -> ', pivots($a->tags()->get()), "\n";
$n = $a->tags()->create(name: 'new');
echo 'create through the relation: ', $n->name, ' #', $n->id, ' -> ', pivots($a->tags()->get()), "\n";

echo "\n-- soft-deleted related models\n";
$db1->delete();
echo 'a: ', names($a->tags()->get()), ' | count ', $a->tags()->count(), ' | withTrashed: ', names($a->tags()->withTrashed()->get()), "\n";
echo 'eager: ', names(Post::with('tags')->find($a->id)->tags), ' | onlyTrashed: ', names($a->tags()->onlyTrashed()->get()), "\n";
echo 'pivot row kept: ', pivotRows(), "\n";
$db1->restore();
echo 'restored: ', names($a->tags()->get()), "\n";

echo "\n-- cascade on delete (foreign keys)\n";
$a->delete();
echo 'rows after deleting Alpha: ', pivotRows(), "\n";
$web->forceDelete();
echo 'rows after force-deleting web: ', pivotRows(), "\n";

echo "\n-- custom table and keys\n";
$ann = User::create(name: 'Ann');
$bob = User::create(name: 'Bob');
$admin = Role::create(name: 'admin');
$editor = Role::create(name: 'editor');
$ann->roles()->attach([$admin->id => ['level' => 3], $editor->id]);
$bob->roles()->attach($editor, ['level' => 2]);
foreach (User::with('roles')->get() as $u) {
    echo "  {$u->name}: ", implode(', ', array_map(fn (Role $r) => "{$r->name} level={$r->pivot->level} row={$r->pivot->id} member={$r->pivot->member_id}", $u->roles->all())), "\n";
}
echo 'editor users (latest first): ', names($editor->users), "\n";
echo 'sync: ', json_encode($ann->roles()->sync([$editor->id => ['level' => 5]])), ' -> ', json_encode(db()->sql('SELECT member_id, group_id, level FROM memberships ORDER BY id')), "\n";

echo "\n-- errors\n";
try {
    Post::query()->attach(1);
} catch (LogicException $e) {
    echo $e->getMessage(), "\n";
}
try {
    Tag::query()->withPivot('x');
} catch (LogicException $e) {
    echo $e->getMessage(), "\n";
}
