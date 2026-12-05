<?php

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** public HTML pages: views/web/*.tpl */
class BlogController
{
    // GET /?page=2
    public function index(int $page = 1): Response
    {
        return view('web/Index', [
            'title' => '__APP_TITLE__',
            'heading' => '',
            'posts' => Post::live()->with('tags')->paginate($page, Post::PER_PAGE),
            'base' => '/',
        ]);
    }

    // GET /tags/php?page=2
    public function tag(string $slug, int $page = 1): ?Response
    {
        $tag = Tag::where('slug', $slug)->first();
        if ($tag === null) {
            return null;
        }
        return view('web/Index', [
            'title' => "#{$tag->name} · __APP_TITLE__",
            'heading' => "Posts tagged #{$tag->name}",
            'posts' => $tag->posts()->where('published', true)->latest('published_at')->with('tags')->paginate($page, Post::PER_PAGE),
            'base' => "/tags/{$tag->slug}",
        ]);
    }

    // GET /posts/welcome
    public function show(string $slug): ?Response
    {
        $post = Post::bySlug($slug);
        return $post === null ? null : $this->page($post, ['author' => '', 'body' => ''], []);
    }

    // POST /posts/welcome/comments  (form: author, body) -> back to the post, or the form again with errors (422)
    public function comment(string $slug, Request $r): ?Response
    {
        $post = Post::bySlug($slug);
        if ($post === null) {
            return null;
        }
        $input = ['author' => trim((string)$r->input('author', '')), 'body' => trim((string)$r->input('body', ''))];
        try {
            $post->comments()->create(Comment::fillable($input));
        } catch (HttpError $e) {
            return $this->page($post, $input, $e->errors(), 422);
        }
        return Response::redirect("/posts/{$post->slug}#comments");
    }

    private function page(Post $post, array $old, array $errors, int $status = 200): Response
    {
        $res = view('web/Post', [
            'title' => "{$post->title} · __APP_TITLE__",
            'post' => $post,
            'comments' => $post->comments()->get(),
            'old' => $old,
            'errors' => $errors + ['author' => '', 'body' => ''],
        ]);
        $res->status = $status;
        return $res;
    }
}
