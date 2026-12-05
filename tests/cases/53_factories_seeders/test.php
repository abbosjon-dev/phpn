<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// Phpn\Factory (Model::factory(): count, make / create, states, sequences, has / for / hasAttached, callbacks),
// Phpn\Seeder (database/seeders, call()), fake() (seeded, deterministic), Migrator::fresh()

use App\Models\Comment;
use App\Models\Post;
use App\Models\Profile;
use App\Models\Tag;
use App\Models\User;
use Database\Factories\PostFactory;
use Database\Factories\UserFactory;
use Database\Seeders\DatabaseSeeder;
use Phpn\Factory;
use Phpn\Faker;
use Phpn\Migrator;
use Phpn\Model;
use Phpn\Seeder;
use Phpn\Sequence;
use Phpn\Web\Db;

$db = Db::connect(getenv('PHPN_TEST_DB') ?: 'sqlite::memory:');
Model::$now = 1700000000;

function row(Model $m): string
{
    $a = $m->attributes();
    unset($a['created_at'], $a['updated_at']);
    return json_encode($a);
}

echo "-- fake()\n";
fake()->seed(42);
$f = fake();
echo 'same instance: ', var_export($f === fake() && $f === Faker::instance(), true), "\n";
echo 'name: ', $f->name(), ' | ', $f->firstName(), ' ', $f->lastName(), "\n";
echo 'email: ', $f->email(), ' | ', $f->safeEmail(), ' | ', $f->userName(), "\n";
echo 'numbers: ', $f->numberBetween(1, 6), ' ', $f->numberBetween(100, 200), ' ', $f->numberBetween(-5, 5), ' ', $f->randomDigit(), ' ',
    $f->randomNumber(4, true), ' ', $f->numberBetween(10, 1), ' ', $f->numberBetween(), "\n";
echo 'float: ', $f->randomFloat(2, 1, 10), ' ', $f->randomFloat(0, 0, 1000), "\n";
echo 'booleans: ', implode('', array_map(fn ($i) => fake()->boolean() ? 'T' : 'F', range(1, 20))), ' ',
    var_export($f->boolean(0), true), ' ', var_export($f->boolean(100), true), "\n";
echo 'words: ', $f->word(), ' | ', json_encode($f->words(3)), ' | ', $f->words(2, true), "\n";
echo 'sentence: ', $f->sentence(), ' | ', $f->sentence(2), "\n";
echo 'paragraph: ', $f->paragraph(2), "\n";
$text = $f->text(80);
echo 'text: ', $text, ' (', strlen($text) <= 80 ? 'ok' : 'too long', ")\n";
echo 'slug: ', $f->slug(3), ' | url: ', $f->url(), "\n";
echo 'dates: ', $f->dateTime(1700000000), ' | ', $f->date('Y-m-d', 1700000000), ' | ', $f->time('H:i', 86400), ' | ',
    $f->dateTimeBetween(1600000000, 1700000000), ' | ', $f->iso8601(1000000000), ' | ', $f->unixTime(100), "\n";
$uuid = $f->uuid();
echo 'uuid: ', $uuid, ' ', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid), "\n";
echo 'choice: ', $f->randomElement(['a', 'b', 'c']), ' ', json_encode($f->randomElements(['a', 'b', 'c', 'd'], 2)), ' ',
    json_encode($f->shuffleArray([1, 2, 3, 4, 5])), ' ', $f->randomKey(['x' => 1, 'y' => 2]), ' ', var_export($f->randomElement([]), true), "\n";
echo 'patterns: ', $f->bothify('##-??'), ' ', $f->numerify('(###)'), ' ', $f->lexify('id-????'), ' ', $f->phoneNumber(), "\n";
echo 'places: ', $f->city(), ', ', $f->country(), ' | ', $f->address(), ' | ', $f->company(), ' | ', $f->jobTitle(), "\n";
echo 'colors: ', $f->hexColor(), ' ', $f->colorName(), ' | password length: ', strlen($f->password(10, 10)), "\n";
$u = [];
for ($i = 0; $i < 10; $i++) {
    $u[] = $f->unique()->numberBetween(1, 10);
}
sort($u);
echo 'unique: ', implode(',', $u), "\n";
try {
    $f->unique()->numberBetween(1, 10);
} catch (OverflowException $e) {
    echo 'unique exhausted: ', $e->getMessage(), "\n";
}
echo 'unique reset: ', $f->unique(true)->numberBetween(1, 1), "\n";
$opt = [];
for ($i = 0; $i < 8; $i++) {
    $opt[] = $f->optional(0.5, '-')->randomDigit();
}
echo 'optional: ', implode('', $opt), ' ', var_export($f->optional(0)->word(), true), "\n";
fake()->seed(7);
$a = [fake()->name(), fake()->numberBetween(1, 1000), fake()->uuid()];
fake()->seed(7);
$b = [fake()->name(), fake()->numberBetween(1, 1000), fake()->uuid()];
echo 'reseed: ', var_export($a === $b, true), ' ', json_encode($a), "\n";
$other = new Faker(7);
echo 'own instance: ', $other->name(), "\n";

echo "\n-- make / create\n";
fake()->seed(1);
$user = User::factory()->make();
echo 'make: ', get_class($user), ' id=', $user->id, ' ', row($user), ' saved: ', User::count(), "\n";
$users = User::factory()->count(2)->make(['admin' => true]);
echo 'make count: ', count($users), ' ', implode(' | ', array_map('row', $users)), "\n";
$user = User::factory()->create();
echo 'create: ', row($user), ' ', $user->created_at, ' saved: ', User::count(), "\n";
$users = User::factory(2)->create();
echo 'factory(2): ', implode(' | ', array_map(fn (User $u) => $u->id . ' ' . $u->email, $users)), "\n";
echo 'factory([state]): ', row(User::factory(['name' => 'Zed'])->make()), "\n";
echo 'count(1) is a list: ', count(User::factory()->count(1)->make()), ' count(0): ', json_encode(User::factory()->count(0)->create()), "\n";
echo 'makeOne / createOne: ', get_class(User::factory()->count(3)->makeOne()), ' ', User::factory()->count(5)->createOne()->id, "\n";
echo 'createMany: ', implode(',', array_map(fn (User $u) => $u->name, User::factory()->createMany([['name' => 'A'], ['name' => 'B']]))),
    ' ', count(User::factory()->createMany(2)), "\n";
echo 'raw: ', json_encode(User::factory()->raw(['admin' => true])), ' ', count(User::factory()->count(2)->raw()), "\n";
echo 'new / times: ', get_class(UserFactory::new()), ' ', count(UserFactory::times(3)->make()), ' ', row(UserFactory::new(['name' => 'New'])->make()), "\n";
echo 'modelName: ', (new UserFactory())->modelName(), ' ', PostFactory::new()->modelName(), ' ', Tag::factory()->modelName(), "\n";

echo "\n-- states and sequences\n";
echo 'named state: ', row(User::factory()->admin()->make()), "\n";
$p = Post::factory()->draft()->make(['user_id' => 1]);
echo 'closure state: ', $p->title, ' published=', var_export($p->published, true), ' status=', $p->status, "\n";
$p = Post::factory()->published()->state(['title' => 'Fixed'])->make(['user_id' => 1]);
echo 'state chain: ', $p->title, ' ', $p->status, "\n";
$names = array_map(fn (User $u) => $u->name . ($u->admin ? '*' : ''), User::factory()->count(5)
    ->sequence(['name' => 'Ann', 'admin' => true], ['name' => 'Bob'], fn (Sequence $s) => ['name' => 'User' . $s->index])->make());
echo 'sequence: ', implode(', ', $names), "\n";
$seq = new Sequence(['status' => 'a'], ['status' => 'b']);
$st = array_map(fn (Post $p) => $p->status, Post::factory()->count(3)->state($seq)->make(['user_id' => 1]));
echo 'state(new Sequence): ', implode('', $st), ' index=', $seq->index, ' count=', $seq->count, "\n";
$base = User::factory()->state(['name' => 'Base']);
$changed = $base->admin();
echo 'immutable: ', row($base->make()), ' | ', row($changed->make()), "\n";
try {
    Post::factory()->create(['title' => str_repeat('x', 61)]);
} catch (Phpn\Http\HttpError $e) {
    echo 'rules: ', $e->getMessage(), ' ', json_encode($e->data ?? null), "\n";
}

echo "\n-- belongs to: definition factory, for()\n";
$before = User::count();
$post = Post::factory()->create();
echo 'definition factory: ', $post->user_id, ' users +', User::count() - $before, ' author: ', $post->user->name, "\n";
$owner = User::factory()->create(['name' => 'Owner']);
$before = User::count();
$posts = Post::factory()->count(3)->for($owner)->create();
echo 'for(model): ', implode(',', array_map(fn (Post $p) => $p->user_id, $posts)), ' = ', $owner->id, ' users +', User::count() - $before, "\n";
$posts = Post::factory()->count(2)->for(User::factory()->state(['name' => 'Shared']))->create();
echo 'for(factory) once: ', $posts[0]->user_id === $posts[1]->user_id ? 'same' : 'different', ' ', $posts[0]->user->name, ' users +', User::count() - $before, "\n";
$p = Post::factory()->forUser(['name' => 'Magic'])->create();
echo 'forUser(): ', $p->user->name, "\n";
$p = Post::factory()->for($owner, 'author')->make();
echo 'for(model, relation): ', $p->user_id, ' ', $p->id, "\n";
$c = Comment::factory()->for($post, 'commentable')->create();
echo 'for() morphTo: ', $c->commentable_type, ' ', $c->commentable_id, ' ', $c->commentable->title === $post->title ? 'ok' : 'no', "\n";
$c = Comment::factory()->for($owner, 'commentable')->create();
echo 'for(user, commentable): ', $c->commentable_type, ' ', $c->commentable->name, "\n";

echo "\n-- has: hasMany, hasOne, morphMany, belongsToMany\n";
$u = User::factory()->has(Post::factory()->count(3)->published())->create();
echo 'has(posts): ', $u->posts()->count(), ' ', implode(',', $u->posts()->pluck('status')), "\n";
$u = User::factory()->hasPosts(2)->hasProfile(['city' => 'Tashkent'])->create();
echo 'hasPosts(2) / hasProfile([...]): ', count($u->posts), ' ', $u->profile->city, "\n";
$u = User::factory()->has(Profile::factory(), 'profile')->hasComments(2, ['body' => 'hi'])->create();
echo 'has(profile) / hasComments: ', $u->profile !== null ? 'profile' : '-', ' ', implode(',', array_map(fn (Comment $c) => $c->body . '@' . $c->commentable_type, $u->comments)), "\n";
$users = User::factory()->count(2)->has(Post::factory()->count(2)->has(Comment::factory()->count(2)))->create();
echo 'nested has: ', implode(' | ', array_map(fn (User $u) => count($u->posts) . ' posts, ' . array_sum(array_map(fn (Post $p) => count($p->comments), $u->posts)) . ' comments', $users)), "\n";
fake()->unique(true);
$p = Post::factory()->has(Tag::factory()->count(2))->create();
echo 'has(tags) attaches: ', implode(',', array_map(fn (Tag $t) => $t->name . ' ' . var_export($t->pivot->note, true), $p->tags)), "\n";
$p = Post::factory()->hasAttached(Tag::factory()->count(2), ['note' => 'auto'])->create();
echo 'hasAttached(factory): ', implode(',', array_map(fn (Tag $t) => $t->pivot->note, $p->tags)), "\n";
$existing = Tag::all();
$p = Post::factory()->hasAttached(array_slice($existing, 0, 3), fn (Post $p) => ['note' => 'for ' . $p->id])->create();
echo 'hasAttached(models): ', count($p->tags), ' ', $p->tags[0]->pivot->note, "\n";
$p = Post::factory()->hasAttachedTags(1, ['note' => 'magic'])->create();
echo 'hasAttachedTags(): ', $p->tags[0]->pivot->note, "\n";
$p = Post::factory()->afterMaking(fn (Post $p) => $p->title = 'made')->afterCreating(fn (Post $p) => $p->body = 'created ' . $p->id)->create();
echo 'callbacks: ', $p->title, ' / ', $p->body, ' / stored: ', Post::find($p->id)->body === $p->body ? 'same' : 'not saved', "\n";

echo "\n-- errors\n";
foreach ([
    fn () => Comment::factory()->hasNothing()->create(),
    fn () => Comment::factory()->for($post)->create(),
    fn () => Post::factory()->unknownMethod(),
    fn () => Post::factory()->for($owner, 'tags')->make(),
    fn () => User::factory()->has(Profile::factory(), 'comments_x')->create(),
    fn () => Factory::factoryForModel('App\Models\Missing'),
    fn () => Seeder::seed('NoSeeder'),
] as $fn) {
    try {
        $fn();
        echo "no error\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

echo "\n-- seeders\n";
fake()->seed(3);
Migrator::fresh($db);
echo 'fresh: ', User::count(), ' users, ', Post::count(), ' posts, migrations: ', count(Migrator::applied($db)), "\n";
Seeder::$verbose = true;
Seeder::seed();
Seeder::$verbose = false;
echo 'users: ', implode(', ', array_map(fn (User $u) => $u->name . ($u->admin ? ' (admin)' : ''), User::all())), "\n";
echo 'tags: ', implode(', ', array_map(fn (Tag $t) => $t->name, Tag::all())), "\n";
echo 'posts per user: ', json_encode(array_map(fn (User $u) => $u->posts()->count(), User::all())), "\n";
Seeder::seed('PostSeeder');
(new DatabaseSeeder())->callSilent('TagSeeder');
echo 'after more seeding: ', Post::count(), ' posts, ', Tag::count(), ' tags', "\n";
echo 'resolve: ', Seeder::resolve('PostSeeder'), ' ', Seeder::resolve('\Database\Seeders\UserSeeder'), "\n";
echo 'registered: ', implode(' ', array_keys(Seeder::$seeders)), "\n";
echo 'factories: ', implode(' ', array_keys(Factory::$factories)), "\n";
