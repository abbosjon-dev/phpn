<?php

declare(strict_types=1);

namespace App\Http;

use App\Config;
use App\Database;
use App\Posts;
use App\Users;
use App\View;
use Phpn\Encrypter;
use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * The application: the routes, and what applies to every request — the language, the session, the admin guard,
 * CSRF checks, error pages and security headers. handle() turns a Request into a Response (tests call it directly).
 */
final class App
{
    /** the language for visitors whose browser asks for none of lang/*.json */
    public const DEFAULT_LOCALE = '__APP_LOCALE__';

    private Router $router;
    private Users $users;
    private Posts $posts;
    private View $view;

    /** @param Encrypter $encrypter the application key (APP_KEY): signs the session cookie */
    public function __construct(public readonly Config $config, public readonly Database $db, private Encrypter $encrypter)
    {
        $posts = $this->posts = new Posts($db);
        $this->users = new Users($db);
        $this->view = new View($config);
        $site = new SiteController($posts, $this->view);
        $auth = new AuthController($this->users, $this->view);
        $admin = new AdminController($posts, $this->view);

        $r = $this->router = new Router();
        $r->get('/', $site->home(...));
        $r->get('/posts/{slug}', $site->show(...));
        $r->get('/feed.xml', $site->feed(...));
        $r->get('/atom.xml', $site->atom(...));
        $r->get('/sitemap.xml', $site->sitemap(...));
        $r->get('/sitemap-{n}.xml', $site->sitemapPart(...));
        $r->get('/robots.txt', $site->robots(...));
        $r->get('/assets/{file}', $site->asset(...));
        $r->get('/health', $site->health(...));

        $r->get('/login', $auth->form(...));
        $r->post('/login', $auth->login(...));
        $r->post('/logout', $auth->logout(...));

        $r->get('/admin', $admin->index(...));
        $r->get('/admin/posts/new', $admin->create(...));
        $r->post('/admin/posts', $admin->store(...));
        $r->post('/admin/posts/bulk', $admin->bulk(...)); // before /admin/posts/{id}
        $r->get('/admin/posts/{id}/edit', $admin->edit(...));
        $r->post('/admin/posts/{id}', $admin->update(...));
        $r->post('/admin/posts/{id}/delete', $admin->destroy(...));
        $r->get('/admin/posts/{id}/preview', $site->preview(...));
        $r->get('/admin/stats', $admin->stats(...));
    }

    /** @return list<string> the languages of lang/*.json, compiled in */
    public static function locales(): array
    {
        return \Phpn\I18n::locales();
    }

    public function handle(Request $request): Response
    {
        $c = new Context($request, $this->config, $this->db, $this->users, $this->encrypter);
        try {
            $response = $this->dispatch($c);
        } catch (HttpError $e) {
            $response = $this->error($c, $e->getCode() ?: 400, $e->getMessage());
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
            $response = $this->error($c, 500, t('error.server'));
        }
        return $this->finish($c, $response);
    }

    private function dispatch(Context $c): Response
    {
        $req = $c->request;
        $this->chooseLocale($c);
        [$handler, $params, $otherMethod] = $this->router->match($req->method, $req->path);
        if ($handler === null) {
            throw new HttpError(t($otherMethod ? 'error.method' : 'error.not_found'), $otherMethod ? 405 : 404);
        }
        $c->params = $params;
        // scheduled posts whose time has come go live now: no cron job needed
        $this->posts->publishDue();

        if (($req->path === '/admin' || str_starts_with($req->path, '/admin/')) && $c->user() === null) {
            if ($req->method === 'GET') {
                return Response::redirect('/login', 303);
            }
            throw new HttpError(t('error.login_required'), 401);
        }
        // every form that changes something carries the session's CSRF token
        if (!in_array($req->method, ['GET', 'HEAD'], true) && !$c->validCsrf()) {
            throw new HttpError(t('error.csrf'), 419);
        }
        return $handler($c);
    }

    /** ?lang=uz switches the language (remembered in a cookie); otherwise the cookie, then Accept-Language */
    private function chooseLocale(Context $c): void
    {
        $locales = self::locales();
        $asked = $c->request->query['lang'] ?? null;
        if (is_string($asked) && in_array($asked, $locales, true)) {
            locale($asked);
            $c->cookies[] = "lang=$asked; Path=/; Max-Age=31536000; SameSite=Lax";
            return;
        }
        $cookie = $c->cookie('lang');
        if ($cookie !== null && in_array($cookie, $locales, true)) {
            locale($cookie);
            return;
        }
        $accept = substr(strtolower((string)$c->request->header('accept-language', '')), 0, 2);
        locale(in_array($accept, $locales, true) ? $accept : self::defaultLocale());
    }

    public static function defaultLocale(): string
    {
        $locales = self::locales();
        return in_array(self::DEFAULT_LOCALE, $locales, true) ? self::DEFAULT_LOCALE : ($locales[0] ?? 'en');
    }

    private function error(Context $c, int $status, string $message): Response
    {
        return $this->view->page($c, 'error', ['title' => t('error.title', status: $status), 'status' => $status, 'message' => $message], $status);
    }

    /** the session cookie and security headers */
    private function finish(Context $c, Response $response): Response
    {
        $session = $c->session();
        if ($session !== null) {
            $session->save();
            if ($session->sendCookie) {
                $c->cookies[] = $session->cookie($this->config->secureCookies);
            }
            $response->header('Cache-Control', 'private, no-store');
        }
        if ($c->cookies) {
            $response->headers['Set-Cookie'] = $c->cookies; // several Set-Cookie lines: an array
        }
        if (str_starts_with($response->headers['Content-Type'] ?? '', 'text/html')) {
            $response->header('Content-Security-Policy', "default-src 'self'; img-src 'self' https: data:; frame-ancestors 'none'; form-action 'self'");
            $response->header('X-Frame-Options', 'DENY');
        }
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
