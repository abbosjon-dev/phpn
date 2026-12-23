<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Author;
use Blog\Authors;
use Blog\Comments;
use Blog\Drafts;
use Blog\Mailer;
use Blog\Markdown;
use Blog\Moderation;
use Blog\Notifier;
use Blog\Post;
use Blog\Posts;
use Blog\Stats;
use Blog\Transfer;
use Blog\Uploads;
use Blog\View;
use Blog\Views;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/**
 * /admin: every post (drafts too), the editor with image uploads and autosave, and comment moderation. App lets
 * only signed-in users in.
 */
final class AdminController
{
    public function __construct(
        private Posts $posts,
        private Comments $comments,
        private Uploads $uploads,
        private Drafts $drafts,
        private View $view,
        private Authors $authors,
        private Stats $stats,
        private Views $views,
        private Transfer $transfer,
        private Moderation $moderation,
        private Notifier $notifier,
        private Mailer $mailer,
        private string $siteTitle = '',
    ) {
    }

    public function index(Context $c): Response
    {
        return $this->view->page($c, 'admin/posts', [
            'title' => t('admin.title'),
            'page' => $this->posts->paginate($c->page(), 20, null, drafts: true),
            'comments' => $this->comments->recent(8),
            'pending' => $this->comments->counts()[Comments::PENDING],
        ]);
    }

    public function create(Context $c): Response
    {
        return $this->editor($c, null, ['title' => '', 'slug' => '', 'tags' => '', 'body' => '', 'status' => Posts::DRAFT, 'publish_at' => '']);
    }

    /**
     * POST /admin/posts (form or multipart/form-data with a `cover` image): validation errors show the form again
     * (422; 413 / 422 for a cover image that is too large or not an image).
     */
    public function store(Context $c): Response
    {
        $input = $this->input($c);
        $userId = $this->userId($c);
        try {
            $cover = $this->storeCover($c, null, $userId);
        } catch (HttpError $e) {
            return $this->form($c, null, $input, ['cover' => $e->getMessage()], $e->getCode());
        }
        try {
            $post = $this->posts->create($input, $userId);
        } catch (HttpError $e) {
            if ($cover !== null) {
                $this->uploads->delete($cover); // nothing saved: not the picture either
            }
            return $this->form($c, null, $input, $e->errors() + ($cover !== null ? ['cover' => t('cover.again')] : []), 422);
        }
        $this->uploads->attach($post->id, $post->body, $userId);
        if ($cover !== null) {
            $this->uploads->assign($cover, $post->id);
            $this->posts->setCover($post, $cover);
        }
        $this->drafts->delete($userId, Drafts::key(null));
        $c->session()?->flash($this->savedMessage($post));
        return Response::redirect("/admin/posts/{$post->id}/edit", 303);
    }

    public function edit(Context $c): Response
    {
        $post = $this->post($c);
        return $this->editor($c, $post, self::values($post));
    }

    public function update(Context $c): Response
    {
        $post = $this->post($c);
        $input = $this->input($c);
        try {
            $cover = $this->storeCover($c, $post->id, $this->userId($c));
        } catch (HttpError $e) {
            return $this->form($c, $post, $input, ['cover' => $e->getMessage()], $e->getCode());
        }
        try {
            $post = $this->posts->update($post, $input);
        } catch (HttpError $e) {
            if ($cover !== null) {
                $this->uploads->delete($cover);
            }
            return $this->form($c, $post, $input, $e->errors() + ($cover !== null ? ['cover' => t('cover.again')] : []), 422);
        }
        $this->uploads->attach($post->id, $post->body, $this->userId($c));
        if ($cover !== null || $c->input('remove_cover') !== null) {
            $old = $this->posts->setCover($post, $cover);
            if ($old !== null && $old !== $cover && !str_contains($post->body, "/uploads/$old")) {
                $this->uploads->delete($old); // the replaced picture, unless the text shows it too
            }
        }
        $this->drafts->delete($this->userId($c), Drafts::key($post->id));
        $c->session()?->flash($this->savedMessage($post));
        return Response::redirect("/admin/posts/{$post->id}/edit", 303);
    }

    /**
     * GET /admin/stats: posts per status, comments waiting, the most read posts, the scheduled posts and the
     * comments a day of the last 30 days as a chart.
     */
    public function stats(Context $c): Response
    {
        $this->views->flush(); // this process's counted views first
        return $this->view->page($c, 'admin/stats', [
            'title' => t('stats.title'),
            'posts' => $this->posts->statusCounts(),
            'comments' => $this->comments->counts(),
            'top' => $this->posts->mostViewed(10),
            'upcoming' => $this->posts->upcoming(10),
            'days' => $this->stats->commentsPerDay(30),
        ]);
    }

    /** the cover image of the form (the `cover` file), stored; null when none was sent */
    private function storeCover(Context $c, ?int $postId, ?int $userId): ?string
    {
        $file = $c->file('cover');
        if ($file === null || ($file['data'] === '' && $file['name'] === '')) {
            return null;
        }
        return $this->uploads->store($file, $postId, $userId)['name'];
    }

    private function savedMessage(Post $post): string
    {
        return match ($post->status) {
            Posts::PUBLISHED => t('admin.published', title: $post->title),
            Posts::SCHEDULED => t('admin.scheduled', title: $post->title, time: substr((string)$post->publishAt, 0, 16) . ' UTC'),
            default => t('admin.saved', title: $post->title),
        };
    }

    /** the editor's values of a saved post */
    private static function values(Post $post): array
    {
        return ['title' => $post->title, 'slug' => $post->slug, 'tags' => $post->tagNames(), 'body' => $post->body,
            'status' => $post->status, 'publish_at' => $post->publishAt !== null ? str_replace(' ', 'T', substr($post->publishAt, 0, 16)) : ''];
    }

    public function destroy(Context $c): Response
    {
        $post = $this->post($c);
        $this->uploads->deleteForPost($post->id); // the image files too
        $this->posts->delete($post);
        $this->drafts->delete($this->userId($c), Drafts::key($post->id));
        $c->session()?->flash(t('admin.deleted', title: $post->title));
        return Response::redirect('/admin', 303);
    }

    /** GET /admin/comments?status=pending|approved|spam: the moderation queue (pending first) */
    public function comments(Context $c): Response
    {
        $status = $this->status($c->input('status'));
        return $this->view->page($c, 'admin/comments', [
            'title' => t('moderation.title'),
            'status' => $status,
            'counts' => $this->comments->counts(),
            'page' => $this->comments->moderation($status, $c->page(), 20),
            'mode' => $this->moderation->settings()['mode'],
        ]);
    }

    public function approveComment(Context $c): Response
    {
        $response = $this->moderate($c, Comments::APPROVED, 'moderation.done_approved');
        $this->notifier->commentApproved((int)$c->param('id'), $c->baseUrl()); // the writer, when they asked
        return $response;
    }

    public function spamComment(Context $c): Response
    {
        return $this->moderate($c, Comments::SPAM, 'moderation.done_spam');
    }

    public function deleteComment(Context $c): Response
    {
        if (!$this->comments->delete((int)$c->param('id'))) {
            throw new HttpError(t('error.not_found'), 404);
        }
        $c->session()?->flash(t(str_ends_with($c->request->path, '/reject') ? 'moderation.done_rejected' : 'admin.comment_deleted'));
        return Response::redirect($this->back($c), 303);
    }

    public const COMMENT_BULK_ACTIONS = ['approve', 'reject', 'spam'];

    /**
     * POST /admin/comments/bulk: ids[] and action (approve, reject = delete, spam), with the same confirmation step
     * as the posts' bulk actions (a page that lists the comments; its button posts confirm=1). CSRF-checked by App.
     */
    public function bulkComments(Context $c): Response
    {
        $action = $c->input('action');
        if (!is_string($action) || !in_array($action, self::COMMENT_BULK_ACTIONS, true)) {
            throw new HttpError(t('bulk.bad_action'), 422);
        }
        $ids = self::ids($c->input('ids'));
        if (count($ids) > self::BULK_MAX) {
            throw new HttpError(t('bulk.too_many_comments', n: self::BULK_MAX), 422);
        }
        $back = $this->back($c);
        $comments = $this->comments->findMany($ids);
        if ($comments === []) {
            $c->session()?->flash(t('bulk.none_comments'));
            return Response::redirect($back, 303);
        }
        $n = count($comments);
        if ($c->input('confirm') !== '1') {
            return $this->view->page($c, 'admin/bulk', [
                'title' => t('bulk.confirm_title'),
                'action' => $action,
                'formAction' => '/admin/comments/bulk',
                'cancel' => $back,
                'question' => t("bulk.confirm_comments_$action", n: $n),
                'button' => t("bulk.do_comments_$action", n: $n),
                'danger' => $action === 'reject',
                'items' => array_map(fn (array $cm): string => '<strong>' . $this->view->e($cm['author']) . '</strong> '
                    . $this->view->e(mb_strimwidth($cm['body'], 0, 90, '…')) . ' <small class="muted">' . $this->view->e(t('admin.on_post', title: $cm['post_title'])) . '</small>', $comments),
                'ids' => array_column($comments, 'id'),
                'hidden' => ['back' => (string)$c->input('back', ''), 'page' => (string)$c->input('page', '1')],
            ]);
        }
        foreach ($comments as $cm) {
            if ($action === 'reject') {
                $this->comments->delete($cm['id']);
                continue;
            }
            $this->comments->setStatus($cm['id'], $action === 'approve' ? Comments::APPROVED : Comments::SPAM);
            if ($action === 'approve' && $cm['status'] !== Comments::APPROVED) {
                $this->notifier->commentApproved($cm['id'], $c->baseUrl());
            }
        }
        $c->session()?->flash(t("bulk.done_comments_$action", n: $n));
        return Response::redirect($back, 303);
    }

    /** GET /admin/comments/settings: which comments wait (all, first-time commenters, many links, none), the blocklist */
    public function moderationSettings(Context $c, array $old = [], array $errors = [], int $status = 200): Response
    {
        $s = $this->moderation->settings();
        return $this->view->page($c, 'admin/moderation', [
            'title' => t('moderation_settings.title'),
            'values' => $old + ['mode' => $s['mode'], 'links' => (string)$s['links'], 'blocklist' => implode("\n", $s['blocklist'])],
            'errors' => $errors,
            'counts' => $this->comments->counts(),
        ], $status);
    }

    public function saveModerationSettings(Context $c): Response
    {
        $input = ['mode' => (string)$c->input('mode', ''), 'links' => (string)$c->input('links', ''), 'blocklist' => (string)$c->input('blocklist', '')];
        $errors = $this->moderation->save($input);
        if ($errors) {
            return $this->moderationSettings($c, $input, $errors, 422);
        }
        $c->session()?->flash(t('moderation_settings.saved'));
        return Response::redirect('/admin/comments/settings', 303);
    }

    /** GET /admin/notifications: which e-mails the signed-in user gets */
    public function notifications(Context $c): Response
    {
        return $this->view->page($c, 'admin/notifications', [
            'title' => t('notifications.title'),
            'prefs' => $this->notifier->preferences((int)$this->userId($c)),
            'mail' => $this->mailer->enabled() ? $c->config->mailDriver : null,
            'queue' => $this->mailer->enabled() && $this->mailer->queued() ? $this->mailer->queueCounts() : null,
            'email' => (string)($c->user()['email'] ?? ''),
        ]);
    }

    public function saveNotifications(Context $c): Response
    {
        $this->notifier->savePreferences((int)$this->userId($c), $c->input('comments') === '1', $c->input('moderation') === '1');
        $c->session()?->flash(t('notifications.saved'));
        return Response::redirect('/admin/notifications', 303);
    }

    /** @return list<int> the ids[] of a bulk form: digits only, each once */
    private static function ids(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            if (is_string($id) && ctype_digit($id) && strlen($id) < 19) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
    }

    private function moderate(Context $c, string $status, string $message): Response
    {
        $id = $c->param('id');
        if (!ctype_digit($id) || !$this->comments->setStatus((int)$id, $status)) {
            throw new HttpError(t('error.not_found'), 404);
        }
        $c->session()?->flash(t($message));
        return Response::redirect($this->back($c), 303);
    }

    /** where a moderation form returns to: the moderation list it came from (its status and page), or /admin */
    private function back(Context $c): string
    {
        $from = $c->input('back');
        if ($from === 'admin') {
            return '/admin#comments';
        }
        $page = (string)$c->input('page', '1');
        return '/admin/comments?status=' . $this->status($from) . (ctype_digit($page) && $page !== '1' ? "&page=$page" : '');
    }

    private function status(mixed $value): string
    {
        return is_string($value) && in_array($value, Comments::STATUSES, true) ? $value : Comments::PENDING;
    }

    /** GET /admin/profile: the signed-in user's public profile (/authors/{slug}) */
    public function profile(Context $c): Response
    {
        $author = $this->author($c);
        return $this->profileForm($c, $author, ['name' => $author->name, 'slug' => $author->slug, 'bio' => $author->bio, 'links' => implode("\n", $author->links)]);
    }

    /**
     * POST /admin/profile (multipart/form-data): name, slug, bio, links, and optionally a new avatar (square copies
     * of 64 and 256 pixels) or remove_avatar. Errors show the form again with the input (422, 413 for a large file).
     */
    public function saveProfile(Context $c): Response
    {
        $author = $this->author($c);
        $input = ['name' => (string)$c->input('name', ''), 'slug' => (string)$c->input('slug', ''), 'bio' => (string)$c->input('bio', ''),
            'links' => (string)$c->input('links', '')];
        $file = $c->file('avatar');
        $avatar = null;
        try {
            if ($file !== null && $file['data'] !== '') {
                $avatar = $this->uploads->storeAvatar($file, $author->id);
            }
        } catch (HttpError $e) {
            return $this->profileForm($c, $author, $input, ['avatar' => $e->getMessage()], $e->getCode());
        }
        try {
            $updated = $this->authors->update($author, $input);
        } catch (HttpError $e) {
            if ($avatar !== null) {
                $this->uploads->deleteAvatar($avatar); // nothing saved: not the picture either
            }
            return $this->profileForm($c, $author, $input, $e->errors(), 422);
        }
        if ($avatar !== null || $c->input('remove_avatar') !== null) {
            $old = $this->authors->setAvatar($updated, $avatar);
            if ($old !== null) {
                $this->uploads->deleteAvatar($old);
            }
        }
        $c->session()?->flash(t('profile.saved'));
        return Response::redirect('/admin/profile', 303);
    }

    private function author(Context $c): Author
    {
        return $this->authors->find($this->userId($c) ?? 0) ?? throw new HttpError(t('error.not_found'), 404);
    }

    private function profileForm(Context $c, Author $author, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->view->page($c, 'admin/profile', [
            'title' => t('profile.title'),
            'author' => $author,
            'values' => $values,
            'errors' => $errors,
            'maxUpload' => $this->uploads->maxBytes(),
        ], $status);
    }

    /** POST /admin/preview (from admin.js, with the X-CSRF-Token header): Markdown -> HTML for the live preview */
    public function preview(Context $c): Response
    {
        return Response::html(Markdown::toHtml((string)$c->input('body', '')));
    }

    /**
     * POST /admin/uploads (multipart/form-data: image, post, _token or X-CSRF-Token): stores an image. The editor's
     * script asks for JSON (201 with the Markdown to insert); the plain form is redirected back to the editor.
     */
    public function upload(Context $c): Response
    {
        $json = str_contains((string)$c->request->header('accept', ''), 'application/json');
        $postId = $this->postId($c);
        $back = $postId !== null ? "/admin/posts/$postId/edit" : '/admin/posts/new';
        try {
            $file = $c->file('image') ?? throw new HttpError(t('upload.missing'), 422);
            $u = $this->uploads->store($file, $postId, $this->userId($c));
        } catch (HttpError $e) {
            if ($json) {
                throw $e;
            }
            $c->session()?->flash($e->getMessage());
            return Response::redirect($back . '#images', 303);
        }
        $url = "/uploads/{$u['name']}";
        $markdown = "![{$u['original']}]($url)";
        if ($json) {
            return Response::json(['name' => $u['name'], 'url' => $url, 'markdown' => $markdown, 'alt' => $u['original'],
                'width' => $u['width'], 'height' => $u['height'], 'size' => $u['size'], 'type' => $u['mime'],
                'variants' => array_map(static fn (string $v): string => "/uploads/$v", $u['variants'])], 201)->header('Location', $url);
        }
        $c->session()?->flash(t('upload.done', markdown: $markdown));
        return Response::redirect($back . '#images', 303);
    }

    /** POST /admin/drafts (from admin.js, X-CSRF-Token header): autosaves the editor's fields; JSON with the time */
    public function autosave(Context $c): Response
    {
        $key = Drafts::key($this->postId($c));
        $savedAt = $this->drafts->save($this->userId($c) ?? 0, $key, $this->input($c));
        return Response::json(['saved' => true, 'saved_at' => str_replace(' ', 'T', $savedAt) . 'Z']);
    }

    /** POST /admin/drafts/discard: forgets the autosaved version, back to the editor */
    public function discardDraft(Context $c): Response
    {
        $postId = $this->postId($c);
        $this->drafts->delete($this->userId($c) ?? 0, Drafts::key($postId));
        $c->session()?->flash(t('autosave.discarded'));
        return Response::redirect($postId !== null ? "/admin/posts/$postId/edit" : '/admin/posts/new', 303);
    }

    /** the existing post of the `post` field, or null ("new" or empty); 404 for an unknown id */
    private function postId(Context $c): ?int
    {
        $id = (string)$c->input('post', '');
        if ($id === '' || $id === 'new') {
            return null;
        }
        if (!ctype_digit($id) || $this->posts->find((int)$id) === null) {
            throw new HttpError(t('error.not_found'), 404);
        }
        return (int)$id;
    }

    private function userId(Context $c): ?int
    {
        return $c->user()['id'] ?? null;
    }

    /**
     * The editor as it opens: with ?draft=restore the autosaved values replace the saved ones; otherwise a newer
     * autosaved version that differs is offered.
     */
    private function editor(Context $c, ?Post $post, array $values): Response
    {
        $draft = $this->drafts->find($this->userId($c) ?? 0, Drafts::key($post?->id));
        if ($draft !== null && ($post !== null && $draft['saved_at'] < $post->updatedAt || !Drafts::differs($draft, $values))) {
            $draft = null; // older than the saved post, or the same
        }
        $restored = false;
        if ($draft !== null && ($c->request->query['draft'] ?? '') === 'restore') {
            $values = ['title' => $draft['title'], 'slug' => $draft['slug'], 'tags' => $draft['tags'], 'body' => $draft['body'],
                'status' => $draft['status'], 'publish_at' => $draft['publish_at']];
            $restored = true;
        }
        return $this->form($c, $post, $values, [], 200, $draft, $restored);
    }

    private function post(Context $c): Post
    {
        $id = $c->param('id');
        return (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
    }

    /** the editor's fields; `status` (draft, scheduled, published), or the older `published` checkbox without it */
    private function input(Context $c): array
    {
        $status = $c->input('status');
        $published = $c->input('published') !== null;
        return [
            'title' => (string)$c->input('title', ''),
            'slug' => (string)$c->input('slug', ''),
            'tags' => (string)$c->input('tags', ''),
            'body' => (string)$c->input('body', ''),
            'status' => is_string($status) && $status !== '' ? $status : ($published ? Posts::PUBLISHED : Posts::DRAFT),
            'publish_at' => (string)$c->input('publish_at', ''),
        ];
    }

    private function form(Context $c, ?Post $post, array $values, array $errors = [], int $status = 200, ?array $draft = null, bool $restored = false): Response
    {
        return $this->view->page($c, 'admin/form', [
            'title' => $post !== null ? t('admin.edit_title', title: $post->title) : t('admin.new_post'),
            'post' => $post,
            'values' => $values,
            'errors' => $errors,
            'preview' => Markdown::toHtml((string)$values['body']),
            'images' => $post !== null ? array_values(array_filter($this->uploads->forPost($post->id), static fn (array $i): bool => $i['name'] !== $post->cover && !$i['gallery'])) : [],
            'gallery' => $post !== null ? $this->uploads->gallery($post->id) : [],
            'maxUpload' => $this->uploads->maxBytes(),
            'draft' => $draft,
            'restored' => $restored,
        ], $status);
    }

    // ---- gallery

    /**
     * POST /admin/posts/{id}/gallery (multipart/form-data: images[], several files at once): each image is checked
     * and stored like any upload (bytes, random names, resized copies) and added at the end of the gallery, its
     * name as alt text. One bad file does not stop the others; the messages come back as a flash.
     */
    public function galleryUpload(Context $c): Response
    {
        $post = $this->post($c);
        $files = $c->files('images');
        $back = "/admin/posts/{$post->id}/edit#gallery";
        if ($files === []) {
            $c->session()?->flash(t('upload.missing'));
            return Response::redirect($back, 303);
        }
        $room = Uploads::GALLERY_MAX - $this->uploads->galleryCount($post->id);
        if (count($files) > Uploads::GALLERY_BATCH || count($files) > $room) {
            throw new HttpError(t('gallery.too_many', n: min(Uploads::GALLERY_BATCH, max(0, $room))), 422);
        }
        $added = 0;
        $errors = [];
        foreach ($files as $file) {
            try {
                $u = $this->uploads->store($file, $post->id, $this->userId($c));
            } catch (HttpError $e) {
                $errors[] = Uploads::cleanAlt($file['name']) . ': ' . $e->getMessage();
                continue;
            }
            $this->uploads->addToGallery($post->id, $u['name'], $u['original']);
            $added++;
        }
        $message = t('gallery.added', n: $added) . ($errors ? ' ' . implode(' ', $errors) : '');
        $c->session()?->flash($message);
        return Response::redirect($back, 303);
    }

    /** POST /admin/posts/{id}/gallery/save: alt texts (alt[id]), the order (position[id]) and removals (remove[]) */
    public function gallerySave(Context $c): Response
    {
        $post = $this->post($c);
        $array = static fn (mixed $v): array => is_array($v) ? $v : [];
        $removed = $this->uploads->saveGallery($post->id, $array($c->input('alt')), $array($c->input('position')), $array($c->input('remove')));
        $c->session()?->flash(t('gallery.saved') . ($removed > 0 ? ' ' . t('gallery.removed', n: $removed) : ''));
        return Response::redirect("/admin/posts/{$post->id}/edit#gallery", 303);
    }

    // ---- bulk actions

    public const BULK_ACTIONS = ['publish', 'unpublish', 'delete', 'tag'];
    /** the most posts one bulk action changes */
    public const BULK_MAX = 200;

    /**
     * POST /admin/posts/bulk: ids[], action (publish, unpublish, delete, tag) and tag. Without `confirm` it answers
     * with a page that lists the posts and asks again (a form with the same fields, confirm=1 and the CSRF token);
     * with it the action is done. Both steps are POST forms with the session's CSRF token (App checks it).
     */
    public function bulk(Context $c): Response
    {
        $action = $c->input('action');
        if (!is_string($action) || !in_array($action, self::BULK_ACTIONS, true)) {
            throw new HttpError(t('bulk.bad_action'), 422);
        }
        $ids = self::ids($c->input('ids'));
        if (count($ids) > self::BULK_MAX) {
            throw new HttpError(t('bulk.too_many', n: self::BULK_MAX), 422);
        }
        $posts = $this->posts->findMany($ids);
        if ($posts === []) {
            $c->session()?->flash(t('bulk.none'));
            return Response::redirect('/admin', 303);
        }
        $tag = trim((string)(is_string($c->input('tag')) ? $c->input('tag') : ''));
        if ($action === 'tag' && !Posts::validTagName($tag)) {
            $c->session()?->flash(t('bulk.bad_tag'));
            return Response::redirect('/admin', 303);
        }
        if ($c->input('confirm') !== '1') {
            $n = count($posts);
            return $this->view->page($c, 'admin/bulk', [
                'title' => t('bulk.confirm_title'),
                'action' => $action,
                'formAction' => '/admin/posts/bulk',
                'cancel' => '/admin',
                'question' => t("bulk.confirm_$action", n: $n, tag: $tag),
                'button' => t("bulk.do_$action", n: $n),
                'danger' => $action === 'delete',
                'items' => array_map(fn (Post $p): string => $this->view->e($p->title) . ' ' . $this->view->partial('admin/status', ['post' => $p])
                    . ' <small class="muted">/posts/' . $this->view->e($p->slug) . '</small>', $posts),
                'ids' => array_map(static fn (Post $p): int => $p->id, $posts),
                'hidden' => ['tag' => $tag],
            ]);
        }
        $ids = array_map(static fn (Post $p): int => $p->id, $posts);
        $n = count($posts);
        switch ($action) {
            case 'publish':
                $this->posts->publishMany($ids);
                $message = t('bulk.done_publish', n: $n);
                break;
            case 'unpublish':
                $this->posts->unpublishMany($ids);
                $message = t('bulk.done_unpublish', n: $n);
                break;
            case 'delete':
                foreach ($posts as $post) {
                    $this->uploads->deleteForPost($post->id);
                    $this->posts->delete($post);
                    $this->drafts->deleteForPost($post->id);
                }
                $message = t('bulk.done_delete', n: $n);
                break;
            default:
                [$name] = $this->posts->addTag($ids, $tag);
                $message = t('bulk.done_tag', n: $n, tag: $name);
        }
        $c->session()?->flash($message);
        return Response::redirect('/admin', 303);
    }

    // ---- export and import

    /** GET /admin/transfer: the export button and the import form */
    public function transfer(Context $c, array $errors = [], ?array $result = null, int $status = 200): Response
    {
        return $this->view->page($c, 'admin/transfer', [
            'title' => t('transfer.title'),
            'counts' => $this->posts->statusCounts(),
            'maxImport' => $this->transfer->maxBytes(),
            'maxUpload' => $this->uploads->maxBytes(),
            'errors' => $errors,
            'result' => $result,
        ], $status);
    }

    /** POST /admin/export: every post as a ZIP download (Markdown with front matter, manifest.json, the images) */
    public function export(Context $c): Response
    {
        $zip = $this->transfer->export($this->siteTitle);
        $name = 'blog-export-' . gmdate('Ymd-His') . '.zip';
        return new Response($zip, 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name\"",
            'Cache-Control' => 'private, no-store']);
    }

    /**
     * POST /admin/import (multipart/form-data: archive): a ZIP of /admin/export. Errors show the page again with
     * the list (422; 413 when it is too large); otherwise the page lists the created and updated posts.
     */
    public function import(Context $c): Response
    {
        $file = $c->file('archive');
        if ($file === null || $file['data'] === '') {
            return $this->transfer($c, [t('import.missing')], null, 422);
        }
        try {
            $result = $this->transfer->import($file['data'], $this->userId($c));
        } catch (HttpError $e) {
            if ($e->getCode() === 413) {
                throw $e;
            }
            return $this->transfer($c, $e->data['errors'] ?? [$e->getMessage()], null, $e->getCode() ?: 422);
        }
        return $this->transfer($c, [], $result);
    }
}
