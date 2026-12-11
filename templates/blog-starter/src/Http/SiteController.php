<?php

declare(strict_types=1);

namespace App\Http;

use App\Assets;
use App\Posts;
use App\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/** The public pages, static files and the health check. */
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
