<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Assets;
use Blog\Comments;
use Blog\Feed;
use Blog\Post;
use Blog\Posts;
use Blog\RateLimiter;
use Blog\Uploads;
use Blog\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** The public pages: posts, tags, search, comments, RSS and static files. */
final class SiteController
{
    public function __construct(
        private Posts $posts,
        private Comments $comments,
        private RateLimiter $limiter,
        private Uploads $uploads,
        private View $view,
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

    public function search(Context $c): Response
    {
        $q = trim(mb_substr((string)$c->input('q', ''), 0, 200));
        $page = $this->posts->search($q, $c->page(), $c->config->perPage);
        return $this->view->page($c, 'search', ['title' => $q !== '' ? t('search.title', q: $q) : t('search.heading'), 'q' => $q, 'page' => $page]);
    }

    public function show(Context $c): Response
    {
        // signed-in admins also see drafts (the editor's "view" link)
        $post = $this->posts->findBySlug($c->param('slug'), $c->user() !== null) ?? throw new HttpError(t('error.not_found'), 404);
        return $this->postPage($c, $post);
    }

    /** POST /posts/{slug}/comments: validation errors show the form again with the input; too many -> 429 */
    public function comment(Context $c): Response
    {
        $post = $this->posts->findBySlug($c->param('slug')) ?? throw new HttpError(t('error.not_found'), 404);
        $input = ['author' => (string)$c->input('author', ''), 'email' => (string)$c->input('email', ''), 'body' => (string)$c->input('body', '')];
        if ((string)$c->input('website', '') !== '') {
            return Response::redirect("/posts/{$post->slug}#comments", 303); // the hidden honeypot field: a bot
        }
        try {
            $this->comments->validate($input);
        } catch (HttpError $e) {
            return $this->postPage($c, $post, $input, $e->errors(), 422);
        }
        // only valid comments count towards the limit, so a typo does not lock anyone out
        $bucket = 'comment:' . $c->ip();
        if (!$this->limiter->hit($bucket, $c->config->commentLimit, $c->config->commentWindow)) {
            $wait = max(1, $this->limiter->retryAfter($bucket));
            return $this->postPage($c, $post, $input, ['body' => t('comment.too_fast', n: $wait)], 429)->header('Retry-After', (string)$wait);
        }
        $id = $this->comments->add($post, $input, $c->ip());
        return Response::redirect("/posts/{$post->slug}#comment-$id", 303);
    }

    public function feed(Context $c): Response
    {
        $xml = Feed::rss($c->config->title, $c->baseUrl(), $this->posts->latest(20));
        return new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8', 'Cache-Control' => 'public, max-age=300']);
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
        ], $status);
    }
}
