<?php

namespace Database\Seeders;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use Phpn\Seeder;

/** demo content: phpn migrate --seed  |  phpn migrate:fresh --seed */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        fake()->seed(7);
        // named constructor arguments are trusted (create() keeps to Post::FILLABLE)
        $welcome = (new Post(
            title: 'Welcome to __APP_TITLE__',
            slug: 'welcome',
            body: "This blog is written in **PHP** and compiled to a native server with [phpn](https://github.com/abbosjon-dev/phpn).\n\n"
                . "## What is inside\n\n- Posts in *Markdown*, with tags and comments\n- An admin area at `/admin`\n"
                . "- An RSS feed at `/feed.xml`\n- A JSON API at `/api/posts` for the reader app\n\n"
                . "> Edit this post in the admin area, or run `phpn migrate:fresh --seed` to start over.\n\n"
                . "```php\n\$server->get('/feed.xml', [FeedController::class, 'rss']);\n```",
            published: true,
            published_at: time(),
        ))->save();
        $welcome->syncTags('phpn, news');
        $names = ['php', 'native', 'web', 'tutorial', 'design'];
        foreach (Post::factory()->count(11)->create() as $i => $post) {
            $post->syncTags($names[$i % 5] . ', ' . $names[($i + 2) % 5]);
            if ($i % 3 > 0) {
                Comment::factory()->count($i % 3)->create(['post_id' => $post->id]);
            }
        }
        Post::factory()->draft()->create(['title' => 'A draft nobody sees yet']);
        Comment::factory()->create(['post_id' => $welcome->id, 'author' => 'Ann', 'body' => 'Great start, looking forward to more!']);
        Tag::named('phpn');
    }
}
