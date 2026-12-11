<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Assets;
use Blog\CommentMail;
use Blog\Comments;
use Blog\Feed;
use Blog\Post;
use Blog\Posts;
use Blog\RateLimiter;
use Blog\Search;
use Blog\Uploads;
use Blog\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** The public pages: posts, tags, search, comments, the RSS and Atom feeds and static files. */
final class SiteController
{
    public function __construct(
        private Posts $posts,
        private Comments $comments,
        private RateLimiter $limiter,
        private Uploads $uploads,
        private View $view,
        private CommentMail $mail,
    ) {
    }

    public function home(Context $c): Response
    {
        return $this->view->page($c, 'home', [
            'page' => $this->posts->paginate($c->page(), $c->config->perPage),
            'tags' => $this->posts->tagCloud(),
            'heading' => null,
        ]);
    }

    public function tag(Context $c): Response
    {
        $name = $this->posts->tagName($c->param('tag')) ?? throw new HttpError(t('error.not_found'), 404);
        return $this->view->page($c, 'home', [
            'title' => t('tag.title', tag: $name),
            'page' => $this->posts->paginate($c->page(), $c->config->perPage, $c->param('tag')),
            'tags' => $this->posts->tagCloud(),
            'heading' => t('tag.title', tag: $name),
        ]);
    }

    /** GET /search?q=: ranked results (FTS5, or LIKE), the words marked in the title and a snippet of the text */
    public function search(Context $c): Response
    {
        $q = trim(mb_substr((string)$c->input('q', ''), 0, 200));
        $page = $this->posts->search($q, $c->page(), $c->config->perPage);
        $words = Search::words($q);
        return $this->view->page($c, 'search', [
            'title' => $q !== '' ? t('search.title', q: $q) : t('search.heading'),
            'q' => $q,
            'page' => $page,
            'words' => $words,
        ]);
    }

    public function show(Context $c): Response
    {
        // signed-in admins also see drafts (the editor's "view" link)
        $post = $this->posts->findBySlug($c->param('slug'), $c->user() !== null) ?? throw new HttpError(t('error.not_found'), 404);
        return $this->postPage($c, $post);
    }

    /**
     * POST /posts/{slug}/comments: validation errors show the form again with the input; too many -> 429. With
     * COMMENT_MODERATION (the default) the comment waits for approval, except from a signed-in admin.
     */
    public function comment(Context $c): Response
    {
        $post = $this->posts->findBySlug($c->param('slug')) ?? throw new HttpError(t('error.not_found'), 404);
        $input = ['author' => (string)$c->input('author', ''), 'email' => (string)$c->input('email', ''), 'body' => (string)$c->input('body', '')];
        if ((string)$c->input('website', '') !== '') {
            return Response::redirect("/posts/{$post->slug}#comments", 303); // the hidden honeypot field: a bot
        }
        try {
            $data = $this->comments->validate($input);
        } catch (HttpError $e) {
            return $this->postPage($c, $post, $input, $e->errors(), 422);
        }
        // only valid comments count towards the limit, so a typo does not lock anyone out; signed-in admins have none
        $user = $c->user();
        $bucket = 'comment:' . $c->ip();
        if ($user === null && !$this->limiter->hit($bucket, $c->config->commentLimit, $c->config->commentWindow)) {
            $wait = max(1, $this->limiter->retryAfter($bucket));
            return $this->postPage($c, $post, $input, ['body' => t('comment.too_fast', n: $wait)], 429)->header('Retry-After', (string)$wait);
        }
        $status = $c->config->commentModeration && $user === null ? Comments::PENDING : Comments::APPROVED;
        $id = $this->comments->add($post, $data, $c->ip(), $status);
        $this->mail->send($post, $id, $data, $status, $c->baseUrl(), $user['id'] ?? null);
        if ($status === Comments::PENDING) {
            return Response::redirect("/posts/{$post->slug}?comment=held#comment-form", 303);
        }
        return Response::redirect("/posts/{$post->slug}#comment-$id", 303);
    }

    /** GET /feed.xml: RSS 2.0 of the 20 newest posts */
    public function feed(Context $c): Response
    {
        return $this->feedResponse($c, 'rss', 'application/rss+xml');
    }

    /** GET /atom.xml: the same posts as an Atom 1.0 feed */
    public function atom(Context $c): Response
    {
        return $this->feedResponse($c, 'atom', 'application/atom+xml');
    }

    /** the feed, with Last-Modified (the newest change of a listed post): readers that send If-Modified-Since get 304 */
    private function feedResponse(Context $c, string $format, string $type): Response
    {
        $posts = $this->posts->latest(Feed::SIZE);
        $updated = Feed::updated($posts);
        $headers = ['Content-Type' => "$type; charset=utf-8", 'Cache-Control' => 'public, max-age=300',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $updated) . ' GMT'];
        $since = $c->request->header('if-modified-since');
        if ($since !== null && ($t = strtotime($since)) !== false && $t >= $updated) {
            return new Response('', 304, $headers);
        }
        $xml = $format === 'atom' ? Feed::atom($c->config->title, $c->baseUrl(), $posts) : Feed::rss($c->config->title, $c->baseUrl(), $posts);
        return new Response($xml, 200, $headers);
    }

    public function asset(Context $c): Response
    {
        $name = $c->param('file');
        $body = Assets::get($name) ?? throw new HttpError(t('error.not_found'), 404);
        $etag = '"' . Assets::version($name) . '"';
        if ($c->request->header('if-none-match') === $etag) {
            return new Response('', 304, ['ETag' => $etag]);
        }
        return new Response($body, 200, ['Content-Type' => Assets::TYPES[$name], 'ETag' => $etag,
            'Cache-Control' => isset($c->request->query['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=3600']);
    }

    /**
     * GET /uploads/{name}: an uploaded image. Only names of the uploads table (32 hex digits + extension) are served,
     * with the type detected at upload time. Names are never reused, so browsers may keep the file for a year.
     */
    public function upload(Context $c): Response
    {
        $file = $this->uploads->find($c->param('name')) ?? throw new HttpError(t('error.not_found'), 404);
        $etag = '"' . substr($file['name'], 0, 32) . '"';
        $headers = ['Content-Type' => $file['mime'], 'ETag' => $etag, 'Cache-Control' => 'public, max-age=31536000, immutable',
            // should a browser ever render it as a document: no scripts, no plugins, nothing loaded
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Content-Disposition' => 'inline'];
        if ($c->request->header('if-none-match') === $etag) {
            return new Response('', 304, $headers);
        }
        return new Response((string)file_get_contents($file['path']), 200, $headers);
    }

    public function robots(Context $c): Response
    {
        return Response::text("User-agent: *\nDisallow: /admin\nDisallow: /login\n");
    }

    private function postPage(Context $c, Post $post, array $old = [], array $errors = [], int $status = 200): Response
    {
        return $this->view->page($c, 'post', [
            'title' => $post->title,
            'description' => $post->excerpt(160),
            'post' => $post,
            'body' => $this->uploads->responsive($post->html()), // uploaded images with their resized copies (srcset)
            'comments' => $this->comments->forPost($post->id),
            'old' => $old + ['author' => '', 'email' => '', 'body' => ''],
            'errors' => $errors,
            'held' => !$errors && ($c->request->query['comment'] ?? '') === 'held',
        ], $status);
    }
}
