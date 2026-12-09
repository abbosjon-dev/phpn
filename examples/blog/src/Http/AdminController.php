<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Comments;
use Blog\Markdown;
use Blog\Post;
use Blog\Posts;
use Blog\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** /admin: every post (drafts too), the editor and comment moderation. App lets only signed-in users in. */
final class AdminController
{
    public function __construct(private Posts $posts, private Comments $comments, private View $view)
    {
    }

    public function index(Context $c): Response
    {
        return $this->view->page($c, 'admin/posts', [
            'title' => t('admin.title'),
            'page' => $this->posts->paginate($c->page(), 20, null, drafts: true),
            'comments' => $this->comments->recent(8),
        ]);
    }

    public function create(Context $c): Response
    {
        return $this->form($c, null, ['title' => '', 'slug' => '', 'tags' => '', 'body' => '', 'published' => false]);
    }

    public function store(Context $c): Response
    {
        $input = $this->input($c);
        try {
            $post = $this->posts->create($input, $c->user()['id'] ?? null);
        } catch (HttpError $e) {
            return $this->form($c, null, $input, $e->errors(), 422);
        }
        $c->session()?->flash(t($post->published ? 'admin.published' : 'admin.saved', title: $post->title));
        return Response::redirect("/admin/posts/{$post->id}/edit", 303);
    }

    public function edit(Context $c): Response
    {
        $post = $this->post($c);
        return $this->form($c, $post, ['title' => $post->title, 'slug' => $post->slug, 'tags' => $post->tagNames(),
            'body' => $post->body, 'published' => $post->published]);
    }

    public function update(Context $c): Response
    {
        $post = $this->post($c);
        $input = $this->input($c);
        try {
            $post = $this->posts->update($post, $input);
        } catch (HttpError $e) {
            return $this->form($c, $post, $input, $e->errors(), 422);
        }
        $c->session()?->flash(t('admin.saved', title: $post->title));
        return Response::redirect("/admin/posts/{$post->id}/edit", 303);
    }

    public function destroy(Context $c): Response
    {
        $post = $this->post($c);
        $this->posts->delete($post);
        $c->session()?->flash(t('admin.deleted', title: $post->title));
        return Response::redirect('/admin', 303);
    }

    public function deleteComment(Context $c): Response
    {
        if (!$this->comments->delete((int)$c->param('id'))) {
            throw new HttpError(t('error.not_found'), 404);
        }
        $c->session()?->flash(t('admin.comment_deleted'));
        return Response::redirect('/admin#comments', 303);
    }

    /** POST /admin/preview (from admin.js, with the X-CSRF-Token header): Markdown -> HTML for the live preview */
    public function preview(Context $c): Response
    {
        return Response::html(Markdown::toHtml((string)$c->input('body', '')));
    }

    private function post(Context $c): Post
    {
        $id = $c->param('id');
        return (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
    }

    private function input(Context $c): array
    {
        return [
            'title' => (string)$c->input('title', ''),
            'slug' => (string)$c->input('slug', ''),
            'tags' => (string)$c->input('tags', ''),
            'body' => (string)$c->input('body', ''),
            'published' => $c->input('published') !== null,
        ];
    }

    private function form(Context $c, ?Post $post, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->view->page($c, 'admin/form', [
            'title' => $post !== null ? t('admin.edit_title', title: $post->title) : t('admin.new_post'),
            'post' => $post,
            'values' => $values,
            'errors' => $errors,
            'preview' => Markdown::toHtml((string)$values['body']),
        ], $status);
    }
}
