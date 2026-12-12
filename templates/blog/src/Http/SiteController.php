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
        $xml = Feed::rss($c->config->title, $c->baseUrl(), $this->posts->latest(20));
        return new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }

    /** /atom.xml: the same posts as an Atom feed */
    public function atom(Context $c): Response
    {
        $xml = Feed::atom($c->config->title, $c->baseUrl(), $this->posts->latest(20));
        return new Response($xml, 200, ['Content-Type' => 'application/atom+xml; charset=utf-8']);
    }

    /** /sitemap.xml: the home page and every published post, for search engines */
    public function sitemap(Context $c): Response
    {
        $xml = Feed::sitemap($c->baseUrl(), $this->posts->latest(50000));
        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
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
