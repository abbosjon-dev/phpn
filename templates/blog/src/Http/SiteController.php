<?php

declare(strict_types=1);

namespace App\Http;

use App\Assets;
use App\Feed;
use App\Posts;
use App\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** The public pages, the RSS and Atom feeds, static files and the health check. */
final class SiteController
{
    public function __construct(private Posts $posts, private View $view)
    {
    }

    public function home(Context $c): Response
    {
        return $this->view->page($c, 'home', ['posts' => $this->posts->latest()]);
    }

    public function show(Context $c): Response
    {
        // a signed-in admin also sees drafts (the editor's "View" link)
        $post = $this->posts->findBySlug($c->param('slug'), drafts: $c->user() !== null)
            ?? throw new HttpError(t('error.not_found'), 404);
        return $this->view->page($c, 'post', ['title' => $post->title, 'post' => $post]);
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
