<?php

declare(strict_types=1);

namespace App\Http;

use App\Post;
use App\Posts;
use App\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** /admin: every post (drafts too) and the editor. App lets only signed-in users in. */
final class AdminController
{
    public function __construct(private Posts $posts, private View $view)
    {
    }

    public function index(Context $c): Response
    {
        return $this->view->page($c, 'admin/posts', ['title' => t('admin.title'), 'posts' => $this->posts->latest(500, drafts: true)]);
    }

    public function create(Context $c): Response
    {
        return $this->form($c, null, array_fill_keys(array_keys(Posts::FIELDS), '') + ['status' => 'published', 'publish_at' => '']);
    }

    public function store(Context $c): Response
    {
        $input = $this->input($c);
        try {
            $post = $this->posts->create($input);
        } catch (HttpError $e) {
            return $this->form($c, null, $input, $e->errors(), 422);
        }
        $c->session()?->flash(self::saved($post));
        return Response::redirect('/admin', 303);
    }

    public function edit(Context $c): Response
    {
        $post = $this->post($c);
        return $this->form($c, $post, $post->values());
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
        $c->session()?->flash(self::saved($post));
        return Response::redirect('/admin', 303);
    }

    public function destroy(Context $c): Response
    {
        $post = $this->post($c);
        $this->posts->delete($post);
        $c->session()?->flash(t('admin.deleted', title: $post->title));
        return Response::redirect('/admin', 303);
    }

    /** the bulk actions of the post list */
    public const BULK_ACTIONS = ['publish', 'unpublish', 'delete'];

    /**
     * POST /admin/posts/bulk: ids[] and action. The first post shows the selected posts and asks again (a form with
     * the same fields, confirm=1 and the CSRF token); with confirm=1 the action is done. App checks the CSRF token
     * of both.
     */
    public function bulk(Context $c): Response
    {
        $action = $c->input('action');
        if (!is_string($action) || !in_array($action, self::BULK_ACTIONS, true)) {
            throw new HttpError(t('bulk.bad_action'), 422);
        }
        $ids = [];
        foreach ((array)$c->input('ids', []) as $id) {
            if (is_string($id) && ctype_digit($id) && strlen($id) < 19) {
                $ids[(int)$id] = (int)$id;
            }
        }
        $posts = $this->posts->findMany(array_slice(array_values($ids), 0, 500));
        if ($posts === []) {
            $c->session()?->flash(t('bulk.none'));
            return Response::redirect('/admin', 303);
        }
        if ($c->input('confirm') !== '1') {
            return $this->view->page($c, 'admin/bulk', ['title' => t('bulk.confirm_title'), 'action' => $action, 'posts' => $posts]);
        }
        $this->posts->bulk($action, array_map(static fn (Post $p): int => $p->id, $posts));
        $c->session()?->flash(t("bulk.done_$action", n: count($posts)));
        return Response::redirect('/admin', 303);
    }

    /** /admin/stats: posts per status and the most read posts */
    public function stats(Context $c): Response
    {
        return $this->view->page($c, 'admin/stats', ['title' => t('stats.title'), 'counts' => $this->posts->statusCounts(),
            'top' => $this->posts->mostViewed(10)]);
    }

    private static function saved(Post $post): string
    {
        return $post->status === 'scheduled'
            ? t('admin.scheduled', title: $post->title, time: substr((string)$post->publishAt, 0, 16) . ' UTC')
            : t('admin.saved', title: $post->title);
    }

    private function post(Context $c): Post
    {
        $id = $c->param('id');
        return (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
    }

    /** the form's values: every Posts::FIELDS column, the status and the time of a scheduled post */
    private function input(Context $c): array
    {
        $input = [];
        foreach (array_keys(Posts::FIELDS) as $field) {
            $input[$field] = (string)$c->input($field, '');
        }
        $status = (string)$c->input('status', '');
        // without a status field (an older form): the "published" checkbox
        return $input + ['status' => $status !== '' ? $status : ($c->input('published') !== null ? 'published' : 'draft'),
            'publish_at' => (string)$c->input('publish_at', '')];
    }

    private function form(Context $c, ?Post $post, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->view->page($c, 'admin/form', [
            'title' => $post !== null ? $post->title : t('admin.new_post'),
            'post' => $post,
            'values' => $values,
            'errors' => $errors,
        ], $status);
    }
}
