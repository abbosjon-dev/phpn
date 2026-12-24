<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\ActivityLog;
use Blog\Authors;
use Blog\Comments;
use Blog\Config;
use Blog\Database;
use Blog\Drafts;
use Blog\HttpCache;
use Blog\Locales;
use Blog\Mailer;
use Blog\Moderation;
use Blog\Notifier;
use Blog\Post;
use Blog\Posts;
use Blog\RateLimiter;
use Blog\Settings;
use Blog\Stats;
use Blog\Transfer;
use Blog\Translations;
use Blog\TwoFactor;
use Blog\Uploads;
use Blog\Users;
use Blog\View;
use Blog\Views;
use Phpn\Encrypter;
use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * The application: routes, and what applies to every request — language, sessions, the admin guard, CSRF checks,
 * error pages and security headers. handle() turns a Request into a Response, with or without a network.
 */
final class App
{
    public const LOCALES = Locales::ALL;
    /** the largest request body outside of uploads */
    private const MAX_BODY = 2 * 1048576;

    private Router $router;
    private Users $users;
    private Posts $posts;
    private View $view;
    private Settings $settings;
    private ActivityLog $activity;

    /** @param Encrypter $encrypter the application key (APP_KEY): 2FA secrets, the session cookie */
    public function __construct(public readonly Config $config, public readonly Database $db, private Encrypter $encrypter)
    {
        $posts = $this->posts = new Posts($db);
        $views = new Views($db, $config->viewFlushSeconds);
        $comments = new Comments($db);
        $limiter = new RateLimiter($db);
        $uploads = new Uploads($db, $config->uploadDir, $config->uploadMaxBytes);
        $twoFactor = new TwoFactor($db, $encrypter);
        $this->users = new Users($db);
        $this->view = new View($config);
        $authors = new Authors($db);
        $settings = new Settings($db);
        $this->settings = $settings;
        $moderation = new Moderation($settings, $db, $config->commentModeration);
        $mailer = new Mailer($db, $config);
        $notifier = new Notifier($db, $mailer, $encrypter, $config->title);
        $activity = $this->activity = new ActivityLog($db);
        $translations = new Translations($db);
        // the admin's header shows how many comments wait
        $this->view->pending = static fn (): int => $comments->counts()[Comments::PENDING];

        $site = new SiteController($posts, $comments, $limiter, $uploads, $this->view, $notifier, $authors, $views, $moderation, new HttpCache($db));
        $auth = new AuthController($this->users, $twoFactor, $limiter, $this->view, $activity);
        $admin = new AdminController($posts, $comments, $uploads, new Drafts($db), $this->view, $authors, new Stats($db), $views,
            new Transfer($posts, $uploads, $config->importMaxBytes), $moderation, $notifier, $mailer, $config->title, $activity, $translations, $settings);
        $security = new SecurityController($this->users, $twoFactor, $limiter, $this->view, $activity);
        $api = new ApiController($db, $posts, $comments, $uploads, $activity);
        $calendar = new CalendarController($posts, $this->view, $settings, $activity);
        $manage = new ManageController($this->users, $settings, $this->view, $activity);

        $r = $this->router = new Router();
        $r->get('/', $site->home(...));
        $r->get('/posts/{slug}', $site->show(...));
        $r->post('/posts/{slug}/comments', $site->comment(...));
        $r->get('/tags', $site->tags(...));
        $r->get('/tags/{tag}', $site->tag(...));
        $r->get('/tags/{tag}/feed.xml', $site->tagFeed(...));
        $r->get('/tag/{tag}/feed.xml', $site->tagFeed(...));
        $r->get('/authors/{slug}', $site->author(...));
        $r->get('/authors/{slug}/feed.xml', $site->authorFeed(...));
        $r->get('/search', $site->search(...));
        $r->get('/feed.xml', $site->feed(...));
        $r->get('/atom.xml', $site->atom(...));
        $r->get('/assets/{file}', $site->asset(...));
        $r->get('/robots.txt', $site->robots(...));
        $r->get('/sitemap.xml', $site->sitemap(...));
        $r->get('/sitemap-{n}.xml', $site->sitemapPart(...));
        $r->get('/og-image.png', $site->ogImage(...));
        $r->get('/uploads/{name}', $site->upload(...));
        $r->get('/unsubscribe', $site->unsubscribeForm(...));
        $r->post('/unsubscribe', $site->unsubscribe(...));

        $r->get('/login', $auth->form(...));
        $r->post('/login', $auth->login(...));
        $r->get('/login/2fa', $auth->twoFactorForm(...));
        $r->post('/login/2fa', $auth->twoFactor(...));
        $r->post('/logout', $auth->logout(...));

        $r->get('/admin', $admin->index(...));
        $r->get('/admin/posts/new', $admin->create(...));
        $r->post('/admin/posts', $admin->store(...));
        $r->post('/admin/posts/bulk', $admin->bulk(...)); // before /admin/posts/{id}
        $r->get('/admin/posts/{id}/edit', $admin->edit(...));
        $r->post('/admin/posts/{id}/gallery', $admin->galleryUpload(...));
        $r->post('/admin/posts/{id}/gallery/save', $admin->gallerySave(...));
        $r->post('/admin/posts/{id}', $admin->update(...));
        $r->post('/admin/posts/{id}/delete', $admin->destroy(...));
        $r->get('/admin/posts/{id}/preview', $site->preview(...));
        $r->get('/admin/stats', $admin->stats(...));
        $r->get('/admin/transfer', $admin->transfer(...));
        $r->post('/admin/export', $admin->export(...));
        $r->post('/admin/import', $admin->import(...));
        $r->get('/admin/comments', $admin->comments(...));
        $r->post('/admin/comments/bulk', $admin->bulkComments(...));
        $r->get('/admin/comments/settings', $admin->moderationSettings(...));
        $r->post('/admin/comments/settings', $admin->saveModerationSettings(...));
        $r->post('/admin/comments/{id}/reject', $admin->deleteComment(...));
        $r->get('/admin/notifications', $admin->notifications(...));
        $r->post('/admin/notifications', $admin->saveNotifications(...));
        $r->post('/admin/comments/{id}/approve', $admin->approveComment(...));
        $r->post('/admin/comments/{id}/spam', $admin->spamComment(...));
        $r->post('/admin/comments/{id}/delete', $admin->deleteComment(...));
        $r->post('/admin/preview', $admin->preview(...));
        $r->post('/admin/uploads', $admin->upload(...));
        $r->post('/admin/drafts', $admin->autosave(...));
        $r->post('/admin/drafts/discard', $admin->discardDraft(...));
        $r->get('/admin/profile', $admin->profile(...));
        $r->post('/admin/profile', $admin->saveProfile(...));
        $r->post('/admin/posts/{id}/translations/{locale}/confirm', $admin->confirmTranslation(...));
        $r->get('/admin/calendar', $calendar->show(...));
        $r->post('/admin/calendar/reschedule', $calendar->reschedule(...));
        $r->get('/admin/activity', $manage->activity(...));
        $r->get('/admin/activity.csv', $manage->activityCsv(...));
        $r->get('/admin/settings', $manage->settings(...));
        $r->post('/admin/settings', $manage->saveSettings(...));
        $r->post('/admin/settings/prune', $manage->prune(...));
        $r->get('/admin/users', $manage->users(...));
        $r->post('/admin/users/{id}/role', $manage->saveRole(...));
        $r->get('/admin/security', $security->show(...));
        $r->post('/admin/security/2fa/setup', $security->setup(...));
        $r->post('/admin/security/2fa/cancel', $security->cancel(...));
        $r->post('/admin/security/2fa/enable', $security->enable(...));
        $r->post('/admin/security/2fa/disable', $security->disable(...));
        $r->post('/admin/security/recovery-codes', $security->recoveryCodes(...));

        $r->get('/api/health', $api->health(...));
        $r->get('/api/posts', $api->index(...));
        $r->post('/api/posts', $api->store(...));
        $r->get('/api/posts/{slug}', $api->show(...));
        $r->put('/api/posts/{slug}', $api->update(...));
        $r->patch('/api/posts/{slug}', $api->update(...));
        $r->delete('/api/posts/{slug}', $api->destroy(...));
    }

    public function handle(Request $request): Response
    {
        $c = new Context($request, $this->config, $this->db, $this->users, $this->encrypter);
        $this->settings->refresh(); // another worker process may have changed them
        try {
            $response = $this->dispatch($c);
        } catch (HttpError $e) {
            $response = $this->error($c, $e->getCode() ?: 400, $e->getMessage(), $e->data);
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
            $response = $this->error($c, 500, t('error.server'));
        }
        return $this->finish($c, $response);
    }

    private function dispatch(Context $c): Response
    {
        $req = $c->request;
        // /uz/...: the Uzbek version of a public page; the prefix is taken off the path before routing
        $c->path = $req->path;
        [$prefixed, $rest] = Locales::split($req->path);
        if ($prefixed !== null && $c->path === Locales::prefix($prefixed) . '/' && in_array($req->method, ['GET', 'HEAD'], true)) {
            return Response::redirect(Locales::prefix($prefixed) . ($req->query ? '?' . http_build_query($req->query) : ''), 301); // /uz/ -> /uz
        }
        if ($prefixed !== null) {
            $c->contentLocale = $prefixed;
            $c->prefix = Locales::prefix($prefixed);
            $req->path = $rest;
            locale($prefixed);
            if (!Locales::localizable($rest)) {
                throw new HttpError(t('error.not_found'), 404);
            }
        }
        $this->chooseLocale($c);
        if ($c->isApi() && $req->method === 'OPTIONS') {
            return new Response('', 204, ['Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type', 'Access-Control-Max-Age' => '86400']);
        }
        [$handler, $params, $allowed] = $this->router->match($req->method, $req->path);
        if ($handler === null) {
            if ($allowed) {
                return $this->error($c, 405, t('error.method'))->header('Allow', implode(', ', $allowed));
            }
            if ($req->path !== '/' && str_ends_with($req->path, '/')) {
                return Response::redirect($c->prefix . rtrim($req->path, '/'), 301);
            }
            throw new HttpError(t('error.not_found'), 404);
        }
        $c->params = array_map('rawurldecode', $params);
        if (!str_starts_with($req->path, '/assets/') && !str_starts_with($req->path, '/uploads/')) {
            $this->publishDue();
        }

        // the server reads whole bodies; refuse to work on very large ones (uploads may be as large as UPLOAD_MAX_MB;
        // the editor's form carries the cover image, a gallery upload several images, an import IMPORT_MAX_MB)
        $upload = in_array($req->path, ['/admin/uploads', '/admin/profile', '/admin/posts'], true) || preg_match('#^/admin/posts/\d+$#', $req->path) === 1;
        $gallery = preg_match('#^/admin/posts/\d+/gallery$#', $req->path) === 1;
        $import = $req->path === '/admin/import';
        $limit = match (true) {
            $import => $this->config->importMaxBytes + 65536,
            $gallery => $this->config->uploadMaxBytes * Uploads::GALLERY_BATCH + 65536,
            $upload => $this->config->uploadMaxBytes + 65536,
            default => self::MAX_BODY,
        };
        if ((int)$req->header('content-length', '0') > $limit || strlen($req->body) > $limit) {
            throw new HttpError(match (true) {
                $import => t('import.too_large', n: Uploads::megabytes($this->config->importMaxBytes)),
                $gallery => t('gallery.too_large', n: Uploads::megabytes($this->config->uploadMaxBytes * Uploads::GALLERY_BATCH)),
                $upload => t('upload.too_large', n: Uploads::megabytes($this->config->uploadMaxBytes)),
                default => t('error.too_large'),
            }, 413);
        }

        $admin = $req->path === '/admin' || str_starts_with($req->path, '/admin/');
        if ($admin && $c->user() === null) {
            if ($req->method === 'GET') {
                return Response::redirect('/login?next=' . rawurlencode($req->path), 303);
            }
            throw new HttpError(t('error.login_required'), 401);
        }
        // the site's settings, the users and the activity log are for admins; editors write posts and moderate
        if ($admin && preg_match('#^/admin/(settings|users|activity)(/|\.csv$|$)#', $req->path) === 1 && !$c->isAdmin()) {
            throw new HttpError(t('error.forbidden'), 403);
        }
        // forms that change something carry the session's CSRF token; the comment form, open to visitors without a
        // session, carries the token of a signed visitor cookie instead (Context::formToken()); the API authenticates
        // with a Bearer token instead of cookies
        $protected = !$c->isApi() && !in_array($req->method, ['GET', 'HEAD'], true);
        $commentForm = $req->method === 'POST' && preg_match('#^/posts/[^/]+/comments$#', $req->path) === 1;
        // unsubscribing is authorized by the signed token in its link (mail programs post it without a form: RFC 8058)
        $unsubscribe = $req->path === '/unsubscribe';
        if ($protected && !$unsubscribe && !($commentForm ? $c->validFormToken() : $c->validCsrf())) {
            throw new HttpError(t('error.csrf'), 419);
        }
        return $handler($c);
    }

    /**
     * Scheduled posts whose time has come go live before the request is answered (no cron job needed; `blog
     * schedule:run` does the same from cron), each with an entry in the activity log.
     */
    private function publishDue(): void
    {
        try {
            foreach ($this->posts->publishDue() as $p) {
                $this->activity->system('scheduler', 'post.published', 'post', $p['id'], $p['title'], ['scheduled_for' => Post::iso($p['publish_at'])]);
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'scheduled posts: ' . $e->getMessage() . "\n"); // e.g. not migrated yet: answer the request anyway
        }
    }

    /**
     * The language of the interface: an address's prefix (/uz/...) decides it; otherwise ?lang=uz switches it
     * (remembered in a cookie), then the cookie, then Accept-Language.
     */
    private function chooseLocale(Context $c): void
    {
        if ($c->prefix !== '') {
            return; // set from the prefix
        }
        $asked = $c->request->query['lang'] ?? null;
        if (is_string($asked) && in_array($asked, self::LOCALES, true)) {
            locale($asked);
            $c->cookies[] = "blog_lang=$asked; Path=/; Max-Age=31536000; SameSite=Lax";
            return;
        }
        $cookie = $c->cookie('blog_lang');
        if ($cookie !== null && in_array($cookie, self::LOCALES, true)) {
            locale($cookie);
            return;
        }
        $accept = strtolower((string)$c->request->header('accept-language', ''));
        locale(str_starts_with($accept, 'uz') ? 'uz' : 'en');
    }

    private function error(Context $c, int $status, string $message, array $data = []): Response
    {
        if ($c->isApi() || str_contains((string)$c->request->header('accept', ''), 'application/json')) {
            $response = Response::json(['error' => $message] + $data, $status);
            return $status === 401 ? $response->header('WWW-Authenticate', 'Bearer') : $response;
        }
        return $this->view->page($c, 'error', ['title' => t('error.title', status: $status), 'status' => $status, 'message' => $message,
            'seo' => ['noindex' => true]], $status);
    }

    /** session cookie, CORS for the API, security headers */
    private function finish(Context $c, Response $response): Response
    {
        $session = $c->session();
        if ($session !== null) {
            try {
                $session->save();
            } catch (\Throwable $e) {
                fwrite(STDERR, 'session: ' . $e->getMessage() . "\n");
            }
            if ($session->sendCookie) {
                $c->cookies[] = $session->cookie($this->config->secureCookies);
            }
        }
        if ($c->cookies) {
            $response->headers['Set-Cookie'] = $c->cookies; // several Set-Cookie lines: an array
        }
        if ($c->isApi()) {
            $response->header('Access-Control-Allow-Origin', '*');
        } elseif (str_starts_with($response->headers['Content-Type'] ?? '', 'text/html')) {
            $response->header('Content-Security-Policy', "default-src 'self'; img-src 'self' https: data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'");
            $response->header('X-Frame-Options', 'DENY');
            $response->header('Referrer-Policy', 'same-origin');
            if ($session !== null) {
                $response->header('Cache-Control', 'private, no-store');
            }
        }
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
