<?php

namespace App\Stores;

use Phpn\Net\FetchError;
use Phpn\Store;
use Phpn\View\Form;

/** The reader app's state: posts and the open post, loaded from the blog server's JSON API (server.php, /api) */
class BlogStore extends Store
{
    /** the blog server; BLOG_SERVER overrides it (Settings sheet on the home page changes it at run time) */
    public string $server = 'http://127.0.0.1:8080';
    /** @var list<array> post summaries: id, title, slug, excerpt, date, tags */
    public array $posts = [];
    public int $page = 0;
    public int $lastPage = 1;
    public bool $loading = false;
    public string $error = '';
    /** the open post: summary + body, html, comments */
    public array $post = [];
    public string $slug = '';

    public function __construct()
    {
        $this->server = getenv('BLOG_SERVER') ?: $this->server;
        $this->refresh();
    }

    /** the first page again (pull to refresh, a new server address) */
    public function refresh(): void
    {
        $this->posts = [];
        $this->page = 0;
        $this->lastPage = 1;
        $this->more();
    }

    /** the next page of posts, appended to the list */
    public function more(): void
    {
        if ($this->loading || $this->page >= $this->lastPage) {
            return;
        }
        $this->loading = true;
        http($this->server)->async()->get('/api/posts', ['page' => $this->page + 1], cache: true)
            ->then(function (array $d) {
                $this->posts = array_merge($this->posts, $d['data']);
                $this->page = $d['page'];
                $this->lastPage = $d['lastPage'];
                $this->error = '';
            })
            ->catch(fn (FetchError $e) => $this->error = self::message($e))
            ->finally(fn () => $this->loading = false);
    }

    /** the post with this slug once loaded (null meanwhile: the request is started on the first call) */
    public function post(string $slug): ?array
    {
        if ($this->slug !== $slug) {
            $this->slug = $slug;
            $this->post = [];
            $this->load($slug);
        }
        return $this->post ?: null;
    }

    public function load(string $slug): void
    {
        http($this->server)->async()->get('/api/posts/' . rawurlencode($slug), cache: true)
            ->then(function (array $d) {
                $this->post = $d;
                $this->error = '';
            })
            ->catch(fn (FetchError $e) => $this->error = self::message($e));
    }

    /** POST a comment; the form shows the server's 422 errors */
    public function comment(string $slug, array $data, Form $form): void
    {
        http($this->server)->async()->post('/api/posts/' . rawurlencode($slug) . '/comments', $data)
            ->then(function ($c) use ($slug, $form) {
                $form->reset();
                toast('Comment posted');
                $this->load($slug);
            })
            ->catch(function (FetchError $e) use ($form) {
                if ($e->status === 422) {
                    $form->serverErrors($e->fields());
                } else {
                    toast(self::message($e));
                }
            });
    }

    private static function message(FetchError $e): string
    {
        return $e->offline() ? 'Cannot reach the blog server. Start it with: phpn run server.php' : $e->getMessage();
    }
}
