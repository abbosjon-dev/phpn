<?php
// The schema (schema builder) and the seed data (Eloquent).

use App\Models\User;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return function (Capsule $db): void {
    $schema = $db->schema();
    $schema->create('users', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('email')->unique();
        $t->boolean('is_admin')->default(false);
        $t->json('settings')->nullable();
        $t->timestamps();
    });
    $schema->create('posts', function (Blueprint $t) {
        $t->id();
        $t->foreignId('user_id')->constrained()->cascadeOnDelete();
        $t->string('title');
        $t->text('body');
        $t->unsignedInteger('views')->default(0);
        $t->json('meta')->nullable();
        $t->timestamp('published_at')->nullable();
        $t->timestamps();
    });
    $schema->create('comments', function (Blueprint $t) {
        $t->id();
        $t->foreignId('post_id')->constrained();
        $t->string('author');
        $t->string('body');
    });
    $schema->table('users', function (Blueprint $t) {
        $t->string('city')->nullable();
    });

    $people = [
        ['Ada Lovelace', 'ada@example.com', true, 'London'],
        ['Grace Hopper', 'grace@example.com', false, 'New York'],
        ['Alan Turing', 'alan@example.com', false, 'Wilmslow'],
    ];
    foreach ($people as $i => [$name, $email, $admin, $city]) {
        $u = User::create(['name' => $name, 'email' => $email, 'is_admin' => $admin, 'settings' => ['theme' => $i % 2 ? 'dark' : 'light']]);
        $u->city = $city;
        $u->save();
        foreach (range(1, 3 - $i) as $n) {
            $post = $u->posts()->create([
                'title' => "Note $n by {$u->name}",
                'body' => str_repeat("Thoughts on computing, part $n. ", 2),
                'views' => ($i + 1) * 10 + $n,
                'published_at' => $n === 3 ? null : '2024-0' . $n . '-1' . $i . ' 09:30:00',
                'meta' => ['tags' => $n % 2 ? ['math', 'history'] : ['engines']],
            ]);
            $post->comments()->createMany([
                ['author' => 'reader' . $n, 'body' => 'Nice one'],
                ['author' => 'critic', 'body' => 'Needs more detail'],
            ]);
        }
    }
};
