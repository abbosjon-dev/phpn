<?php

namespace App\Controllers;

use App\Models\Post;
use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** /admin (behind App\Http\Middleware\AdminAuth): HTML forms post here; PUT/DELETE are spelled POST …/{post} and POST …/delete */
class AdminController
{
    // GET /admin
    public function index(): Response
    {
        return view('web/admin/Posts', ['title' => 'Admin · __APP_TITLE__', 'posts' => Post::latest()->with('tags')->withCount('comments')->get()]);
    }

    // GET /admin/posts/new
    public function create(): Response
    {
        return $this->form(new Post(), ['title' => '', 'body' => '', 'tags' => '', 'published' => true], []);
    }

    // POST /admin/posts
    public function store(Request $r): Response
    {
        return $this->save(new Post(), $r);
    }

    // GET /admin/posts/{post}/edit
    public function edit(Post $post): Response
    {
        return $this->form($post, ['title' => $post->title, 'body' => $post->body, 'tags' => $post->tagList(), 'published' => $post->published], []);
    }

    // POST /admin/posts/{post}
    public function update(Post $post, Request $r): Response
    {
        return $this->save($post, $r);
    }

    // POST /admin/posts/{post}/delete
    public function destroy(Post $post): Response
    {
        $post->delete();
        return Response::redirect('/admin');
    }

    private function save(Post $post, Request $r): Response
    {
        $published = in_array($r->input('published', false), [true, 1, '1', 'on', 'true'], true);
        $input = ['title' => trim((string)$r->input('title', '')), 'body' => (string)$r->input('body', ''),
            'tags' => (string)$r->input('tags', ''), 'published' => $published];
        try {
            $post->fill(['title' => $input['title'], 'body' => $input['body'], 'published' => $published]);
            if ($post->slug === '' && $input['title'] !== '') {
                $post->slug = Post::uniqueSlug($input['title'], $post->id);
            }
            if ($published && $post->published_at === null) {
                $post->published_at = Post::freshTimestamp();
            }
            $post->save();
        } catch (HttpError $e) {
            return $this->form($post, $input, $e->errors(), 422);
        }
        $post->syncTags($input['tags']);
        return Response::redirect('/admin');
    }

    private function form(Post $post, array $old, array $errors, int $status = 200): Response
    {
        $res = view('web/admin/Form', [
            'title' => ($post->id ? 'Edit post' : 'New post') . ' · __APP_TITLE__',
            'post' => $post,
            'action' => $post->id ? "/admin/posts/{$post->id}" : '/admin/posts',
            'old' => $old,
            'errors' => $errors + ['title' => '', 'body' => '', 'slug' => ''],
        ]);
        $res->status = $status;
        return $res;
    }
}
