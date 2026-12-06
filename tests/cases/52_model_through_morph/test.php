<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Model: hasManyThrough / hasOneThrough, polymorphic relations (morphTo, morphMany, morphOne, morphToMany, morphedByMany),
// Model::morphMap(), Blueprint morphs() / nullableMorphs(), eager loading of all of them

use App\Models\Car;
use App\Models\Comment;
use App\Models\Country;
use App\Models\Image;
use App\Models\Mechanic;
use App\Models\Owner;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Models\Video;
use Phpn\Blueprint;
use Phpn\Model;
use Phpn\Schema;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');

function names(iterable $models): string
{
    return implode(', ', array_map(fn (Model $m) => match (true) {
        $m instanceof Post, $m instanceof Video => $m->title,
        $m instanceof Comment => $m->body,
        default => $m->name,
    }, is_array($models) ? $models : $models->all())) ?: '-';
}

function label(?Model $m): string
{
    if ($m === null) {
        return 'null';
    }
    $short = substr((string)strrchr('\\' . get_class($m), '\\'), 1);
    return $short . '#' . $m->id . '(' . ($m instanceof Post || $m instanceof Video ? $m->title : ($m->name ?? '')) . ')';
}

echo "-- blueprint\n";
foreach (Schema::toSql('comments', function (Blueprint $t) {
    $t->id();
    $t->morphs('commentable');
    $t->nullableMorphs('owner', 'owner_idx');
}) as $sql) {
    echo $sql, "\n";
}
echo implode("\n", Schema::toSql('comments', fn (Blueprint $t) => $t->dropMorphs('owner'), 'sqlite', false)), "\n";
echo implode("\n", Schema::toSql('comments', fn (Blueprint $t) => $t->morphs('taggable'), 'pgsql')), "\n";
echo 'tables: ', implode(' ', Schema::getTableListing()), "\n";

echo "\n-- has many through\n";
$uz = Country::create(name: 'Uzbekistan');
$fr = Country::create(name: 'France');
$es = Country::create(name: 'Spain');
$ali = User::create(name: 'Ali', country_id: $uz->id);
$vali = User::create(name: 'Vali', country_id: $uz->id);
$jean = User::create(name: 'Jean', country_id: $fr->id);
$gone = User::create(name: 'Gone', country_id: $fr->id);
$p1 = Post::create(title: 'Samarkand', user_id: $ali->id);
$p2 = Post::create(title: 'Bukhara', user_id: $vali->id);
$p3 = Post::create(title: 'Khiva', user_id: $ali->id);
$p4 = Post::create(title: 'Paris', user_id: $jean->id);
$p5 = Post::create(title: 'Lost', user_id: $gone->id);
$p6 = Post::create(title: 'Deleted', user_id: $ali->id);
$p6->delete();
$gone->delete();
echo 'uz posts: ', names($uz->posts()->oldest()->get()), "\n";
echo 'uz recent: ', names($uz->recentPosts()->get()), "\n";
echo 'fr posts (trashed user skipped): ', names($fr->posts()->get()), "\n";
echo 'es posts: ', names($es->posts()->get()), "\n";
echo 'count / where / find: ', $uz->posts()->count(), ' ', names($uz->posts()->where('title', 'like', '%a%')->oldest()->get()),
    ' ', $uz->posts()->find($p2->id)?->title, ' ', var_export($uz->posts()->find($p4->id), true), "\n";
echo 'with trashed: ', names($uz->posts()->withTrashed()->oldest()->get()), "\n";
echo 'pluck: ', json_encode($uz->posts()->oldest()->pluck('title')), "\n";
echo 'first post: ', label($uz->firstPost()), ' ', label($es->firstPost()), "\n";
echo 'property: ', names($uz->posts), ' | ', label($fr->firstPost), "\n";
echo 'attributes: ', json_encode($uz->posts()->oldest()->first()), "\n";

$before = $db->queryCount;
$countries = Country::with('posts', 'firstPost', 'recentPosts')->oldest()->get();
echo 'eager queries: ', $db->queryCount - $before, "\n";
foreach ($countries as $c) {
    echo "  {$c->name}: ", names($c->posts), ' | first ', label($c->firstPost), ' | recent ', names($c->recentPosts), "\n";
}
$before = $db->queryCount;
$countries = Country::with('posts.comments', 'users')->oldest()->get();
echo 'nested queries: ', $db->queryCount - $before, ' ', json_encode(array_map(fn (Post $p) => $p->relationLoaded('comments'), $countries[0]->posts->all())), "\n";

echo "\n-- has one through\n";
$m1 = Mechanic::create(name: 'Bob');
$m2 = Mechanic::create(name: 'Max');
$car = Car::create(mechanic_id: $m1->id, model: 'Nexia');
Owner::create(car_id: $car->id, name: 'Dilshod');
echo 'owner: ', label($m1->carOwner()), ' ', label($m2->carOwner()), "\n";
$before = $db->queryCount;
$ms = Mechanic::with('carOwner')->get();
echo 'eager: ', $db->queryCount - $before, ' ', implode(', ', array_map(fn (Mechanic $m) => $m->name . '=' . label($m->carOwner), $ms->all())), "\n";
echo 'json: ', json_encode($ms[0]), "\n";

echo "\n-- morph many / morph one\n";
$v1 = Video::create(title: 'Intro');
$v2 = Video::create(title: 'Outro');
$c1 = $p1->comments()->create(body: 'Nice city');
$c2 = $v1->comments()->create(['body' => 'Good video']);
$c3 = $p1->comments()->create(body: 'Been there');
$c4 = $v2->comments()->create(body: 'Short');
Comment::create(body: 'Orphan', commentable_type: 'App\Models\Video', commentable_id: 999);
echo 'stored: ', json_encode(db()->sql('SELECT body, commentable_type, commentable_id FROM comments ORDER BY id')), "\n";
echo 'p1 comments: ', names($p1->comments()->get()), ' | v1: ', names($v1->comments), ' | p2: ', names($p2->comments), "\n";
echo 'same id, other type: ', $p1->id === $v1->id ? 'yes' : 'no', ' ', $v1->comments()->count(), "\n";
$i1 = $p1->image()?->url ?? 'none';
Image::create(url: 'p1.png', imageable_type: Post::class, imageable_id: $p1->id);
Image::create(url: 'ali.png', imageable_type: User::class, imageable_id: $ali->id);
Image::create(url: 'loose.png');
echo 'image: ', $i1, ' -> ', $p1->image()->url, ' | ', $ali->avatar?->url, ' | ', var_export($vali->avatar, true), "\n";

echo "\n-- morph to\n";
echo 'commentable(): ', label($c1->commentable()), ' ', label($c2->commentable()), ' ', label($c2->parent()), "\n";
echo 'property: ', label($c4->commentable), "\n";
$loose = Image::where('url', 'loose.png')->first();
echo 'null owner: ', label($loose->imageable), ' ', label($loose->imageable()), "\n";
$before = $db->queryCount;
$comments = Comment::with('commentable')->oldest()->get();
echo 'eager queries (1 + one per type): ', $db->queryCount - $before, "\n";
foreach ($comments as $c) {
    echo "  {$c->body}: ", label($c->commentable), "\n";
}
$before = $db->queryCount;
$comments = Comment::with('commentable.comments')->oldest()->get();
echo 'nested queries: ', $db->queryCount - $before, ' ', names($comments[0]->commentable->comments), ' | ', names($comments[1]->commentable->comments), "\n";
$images = Image::with('imageable')->get();
echo 'images: ', implode(', ', array_map(fn (Image $i) => $i->url . '=' . label($i->imageable), $images->all())), "\n";
echo 'json: ', json_encode(Comment::with('commentable')->find($c2->id)), "\n";
try {
    Comment::create(body: 'Bad', commentable_type: 'NoSuchModel', commentable_id: 1)->commentable;
} catch (RuntimeException $e) {
    echo 'error: ', $e->getMessage(), "\n";
}
db()->sql("DELETE FROM comments WHERE body = 'Bad'");

echo "\n-- morph map\n";
echo 'before: ', Post::morphClass(), ' ', (new Video())->getMorphClass(), "\n";
Model::morphMap(['post' => Post::class, 'video' => Video::class]);
echo 'map: ', json_encode(Model::morphMap()), ' ', Post::morphClass(), ' ', Model::getMorphedModel('video'), ' ', var_export(Model::getMorphedModel('nothing'), true), "\n";
$c5 = $p2->comments()->create(body: 'Mapped');
echo 'stored type: ', db()->sql('SELECT commentable_type FROM comments WHERE id = ?', [$c5->id])[0]['commentable_type'], "\n";
echo 'by alias: ', label($c5->commentable), ' | p2 comments: ', names($p2->comments()->get()), "\n";
db()->sql("UPDATE comments SET commentable_type = 'post' WHERE commentable_type = ?", [Post::class]);
db()->sql("UPDATE comments SET commentable_type = 'video' WHERE commentable_type = ?", [Video::class]);
$comments = Comment::with('commentable')->oldest()->get();
echo 'eager by alias: ', implode(', ', array_map(fn (Comment $c) => $c->body . '=' . label($c->commentable), $comments->all())), "\n";
echo 'class name still works: ', label(Model::getMorphedModel(Video::class)::find($v2->id)), "\n";

echo "\n-- morph to many\n";
$php = Tag::create(name: 'php');
$travel = Tag::create(name: 'travel');
$fun = Tag::create(name: 'fun');
$p1->tags()->attach([$php->id, $travel->id => ['note' => 'trip']]);
$v1->tags()->attach($php);
$v1->tags()->attach($fun->id);
$p2->tags()->attach($travel);
echo 'rows: ', json_encode(db()->sql('SELECT tag_id, taggable_type, taggable_id, note FROM taggables ORDER BY taggable_type, taggable_id, tag_id')), "\n";
echo 'p1 tags: ', names($p1->tags()->oldest()->get()), ' | pivot: ', json_encode($p1->tags()->find($travel->id)->pivot), "\n";
echo 'v1 tags (id clash with p1): ', names($v1->tags), "\n";
echo 'inverse: php posts ', names($php->posts()->get()), ' videos ', names($php->videos), ' | travel posts ', names($travel->posts()->oldest()->get()), "\n";
echo 'sync: ', json_encode($p1->tags()->sync([$fun->id, $travel->id])), ' -> ', names($p1->tags()->oldest()->get()), ' | v1 untouched: ', names($v1->tags()->oldest()->get()), "\n";
echo 'toggle: ', json_encode($v1->tags()->toggle([$php->id, $travel->id])), ' -> ', names($v1->tags()->oldest()->get()), "\n";
echo 'detach: ', $p1->tags()->detach($fun), ' updateExistingPivot: ', $p1->tags()->updateExistingPivot($travel->id, ['note' => 'again']), ' -> ', json_encode($p1->tags()->first()->pivot), "\n";
$t = $p2->tags()->create(name: 'new');
echo 'create: ', $t->name, ' ', names($p2->tags()->oldest()->get()), ' ', names($t->posts), "\n";
$before = $db->queryCount;
$posts = Post::with('tags')->oldest()->get();
$tags = Tag::with('posts', 'videos')->oldest()->get();
echo 'eager queries: ', $db->queryCount - $before, "\n";
foreach ($posts as $p) {
    echo "  {$p->title}: ", names($p->tags), "\n";
}
foreach ($tags as $t) {
    echo "  {$t->name}: posts ", names($t->posts), ' videos ', names($t->videos), "\n";
}
$v = Video::with('tags', 'comments')->find($v1->id);
$tags = $v->tags->all();
usort($tags, fn (Tag $a, Tag $b) => $b->id <=> $a->id); // no ORDER BY in the relation: PostgreSQL / MySQL may return another order
$v->setRelation('tags', $tags);
echo 'json: ', json_encode($v), "\n";
