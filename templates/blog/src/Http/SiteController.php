<?php

declare(strict_types=1);

namespace App\Http;

use App\Assets;
use App\Feed;
use App\Post;
use App\Posts;
use App\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** The public pages, the RSS and Atom feeds, the sitemap and robots.txt, static files and the health check. */
final class SiteController
{
    public function __construct(private Posts $posts, private View $view)
    {
    }

    public function home(Context $c): Response
    {
        return $this->view->page($c, 'home', ['posts' => $this->posts->latest(), 'canonical' => '/']);
    }

    public function show(Context $c): Response
    {
        // a signed-in admin also sees drafts (the editor's "View" link)
        $post = $this->posts->findBySlug($c->param('slug'), drafts: $c->user() !== null)
            ?? throw new HttpError(t('error.not_found'), 404);
        // a view: not by a signed-in user (the author) nor by a bot (crawlers, link previews, scripts)
        $agent = (string)$c->request->header('user-agent', '');
        if ($post->published && $c->user() === null && $agent !== '' && !preg_match('/bot|crawl|spider|preview|curl|wget|python|http/i', $agent)) {
            $this->posts->addView($post);
        }
        return $this->postPage($c, $post);
    }

    /** /admin/posts/{id}/preview: a draft or scheduled post as readers will see it (signed-in users only: App guards /admin) */
    public function preview(Context $c): Response
    {
        $id = $c->param('id');
        $post = (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
        return $this->postPage($c, $post);
    }

    private function postPage(Context $c, Post $post): Response
    {
        return $this->view->page($c, 'post', ['title' => $post->title, 'post' => $post,
            // for search engines and link previews (templates/layout.php); drafts are not indexed
            'description' => $post->excerpt(160), 'canonical' => "/posts/{$post->slug}", 'type' => 'article', 'noindex' => !$post->published]);
    }

    /** /feed.xml: RSS 2.0 of the 20 newest posts */
    public function feed(Context $c): Response
    {
        $posts = $this->posts->latest(20);
        return self::cached($c, Feed::rss($c->config->title, $c->baseUrl(), $posts), 'application/rss+xml; charset=utf-8', Feed::updated($posts));
    }

    /** /atom.xml: the same posts as an Atom feed */
    public function atom(Context $c): Response
    {
        $posts = $this->posts->latest(20);
        return self::cached($c, Feed::atom($c->config->title, $c->baseUrl(), $posts), 'application/atom+xml; charset=utf-8', Feed::updated($posts));
    }

    /**
     * /sitemap.xml: the home page and every published post, for search engines; with more than Feed::SITEMAP_MAX
     * posts an index of /sitemap-1.xml, /sitemap-2.xml, ...
     */
    public function sitemap(Context $c): Response
    {
        if ($this->posts->publishedCount() < Feed::SITEMAP_MAX) {
            $posts = $this->posts->latest(Feed::SITEMAP_MAX);
            return self::cached($c, Feed::sitemap($c->baseUrl(), $posts), 'application/xml; charset=utf-8', Feed::updated($posts));
        }
        $parts = $this->posts->sliceUpdates(Feed::SITEMAP_MAX);
        return self::cached($c, Feed::sitemapIndex($c->baseUrl(), $parts), 'application/xml; charset=utf-8', (int)strtotime(max($parts) . ' UTC'));
    }

    /** /sitemap-{n}.xml: a part of the sitemap index (404 while the sitemap is one file) */
    public function sitemapPart(Context $c): Response
    {
        $n = $c->param('n');
        $posts = ctype_digit($n) && $n[0] !== '0' && strlen($n) < 7 && $this->posts->publishedCount() >= Feed::SITEMAP_MAX
            ? $this->posts->publishedSlice(((int)$n - 1) * Feed::SITEMAP_MAX, Feed::SITEMAP_MAX) : [];
        if ($posts === []) {
            throw new HttpError(t('error.not_found'), 404);
        }
        return self::cached($c, Feed::sitemap($c->baseUrl(), $posts, $n === '1'), 'application/xml; charset=utf-8', Feed::updated($posts));
    }

    /**
     * HTTP caching of the feeds and the sitemap: an ETag (a hash of the document, so it changes as soon as a post
     * does) and Last-Modified; If-None-Match (or, without it, If-Modified-Since) answers 304 without a body.
     * Cache-Control: no-cache makes readers revalidate every time, so a changed post is never served stale.
     */
    private static function cached(Context $c, string $body, string $type, int $modified): Response
    {
        $etag = '"' . substr(hash('sha256', $body), 0, 32) . '"';
        $headers = ['Content-Type' => $type, 'ETag' => $etag, 'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT', 'Cache-Control' => 'public, no-cache'];
        $match = $c->request->header('if-none-match');
        $since = $c->request->header('if-modified-since');
        $fresh = $match !== null
            ? in_array(trim($match), ['*'], true) || in_array($etag, array_map(static fn (string $t): string => preg_replace('~^W/~', '', trim($t)) ?? '', explode(',', $match)), true)
            : $since !== null && ($t = strtotime($since)) !== false && $t >= $modified;
        return $fresh ? new Response('', 304, $headers) : new Response($body, 200, $headers);
    }

    /** /robots.txt: keep crawlers out of the admin, point them to the sitemap */
    public function robots(Context $c): Response
    {
        return Response::text("User-agent: *\nDisallow: /admin\nDisallow: /login\n\nSitemap: {$c->baseUrl()}/sitemap.xml\n");
    }

    public function asset(Context $c): Response
    {
        $name = $c->param('file');
        $body = Assets::get($name) ?? throw new HttpError(t('error.not_found'), 404);
        return new Response($body, 200, ['Content-Type' => Assets::TYPES[$name],
            'Cache-Control' => isset($c->request->query['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=3600']);
    }

    public function health(Context $c): Response
    {
        return Response::json(['status' => 'ok', 'posts' => $this->posts->count()]);
    }
}
