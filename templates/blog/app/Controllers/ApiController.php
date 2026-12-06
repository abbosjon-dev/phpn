<?php

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use Phpn\Http\Request;
use Phpn\Paginator;

/** JSON API for the reader app (main.php): /api/posts, /api/posts/{slug}, comments, tags */
class ApiController
{
    // GET /api/posts?page=2&tag=php -> {"data": [...summaries], "page": 2, "perPage": 5, "total": 12, "lastPage": 3, "links": {...}}
    public function posts(string $tag = ''): Paginator
    {
        $query = Post::live();
        if ($tag !== '') {
            $t = Tag::where('slug', $tag)->first();
            $query = $t === null ? $query->where('id', 0) : $t->posts()->live();
        }
        // one query each for the page, the total, the tags and the comment counts — however many posts
        return $query->with('tags')->withCount('comments')->paginate(perPage: Post::PER_PAGE)->through(fn (Post $post) => $post->summary());
    }

    // GET /api/posts/welcome -> the post with its markdown body, rendered html and comments
    public function post(string $slug): ?array
    {
        $post = Post::bySlug($slug);
        if ($post === null) {
            return null;
        }
        return $post->summary() + [
            'body' => $post->body,
            'html' => $post->html(),
            'comments' => $post->comments()->get()->toArray(),
        ];
    }

    // POST /api/posts/welcome/comments {"author": "Ann", "body": "..."} -> 201, 422 with errors
    public function comment(string $slug, Request $r): ?Comment
    {
        $post = Post::bySlug($slug);
        return $post === null ? null : $post->comments()->create(Comment::fillable($r->all()));
    }

    // GET /api/tags
    public function tags(): array
    {
        return Tag::query()->orderBy('name')->get()->map(fn (Tag $t) => ['name' => $t->name, 'slug' => $t->slug])->all();
    }
}
