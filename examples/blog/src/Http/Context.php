<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Config;
use Blog\Database;
use Blog\Locales;
use Blog\Multipart;
use Blog\Users;
use Phpn\Encrypter;
use Phpn\Http\Request;

/** One request: its input, route parameters, cookies, session and signed-in user. */
final class Context
{
    /** the cookie of the visitor CSRF token (forms for visitors without a session: comments) */
    public const VISITOR_COOKIE = 'blog_visitor';
    private const VISITOR_PURPOSE = 'blog_visitor';

    /** @var array<string, string> route parameters */
    public array $params = [];
    /** @var list<string> Set-Cookie values added by handlers */
    public array $cookies = [];
    /**
     * The language of the content: the address's prefix (/uz/...; App removes it from request->path) or the default
     * language. $prefix is that prefix ("" or "/uz"), $path the address as requested (with the prefix).
     */
    public string $contentLocale = Locales::DEFAULT;
    public string $prefix = '';
    public string $path = '/';
    private ?Session $session = null;
    private bool $sessionLoaded = false;
    /** @var array{id: int, email: string, name: string, role: string}|null */
    private ?array $user = null;
    private bool $userLoaded = false;
    /** @var array<string, string>|null */
    private ?array $requestCookies = null;
    private ?Multipart $multipart = null;

    public function __construct(
        public readonly Request $request,
        public readonly Config $config,
        private Database $db,
        private Users $users,
        private Encrypter $encrypter,
    ) {
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    /** a query, form (URL-encoded or multipart) or JSON value */
    public function input(string $key, mixed $default = null): mixed
    {
        if (Multipart::is((string)$this->request->header('content-type', '')) && !array_key_exists($key, $this->request->query)) {
            return $this->multipart()->fields[$key] ?? $default;
        }
        return $this->request->input($key, $default);
    }

    /** @return array{name: string, type: string, data: string}|null an uploaded file of a multipart/form-data form */
    public function file(string $field): ?array
    {
        return $this->multipart()->files[$field] ?? null;
    }

    /**
     * Every file of a multipart/form-data field (<input type="file" multiple name="images[]">: "images" finds them),
     * leaving out the empty part browsers send when no file was chosen.
     * @return list<array{name: string, type: string, data: string}>
     */
    public function files(string $field): array
    {
        $lists = $this->multipart()->fileLists;
        $all = [...($lists[$field] ?? []), ...($lists[$field . '[]'] ?? [])];
        return array_values(array_filter($all, static fn (array $f): bool => $f['data'] !== '' || $f['name'] !== ''));
    }

    private function multipart(): Multipart
    {
        return $this->multipart ??= Multipart::parse($this->request->body, (string)$this->request->header('content-type', ''));
    }

    /** a positive page number from ?page= */
    public function page(): int
    {
        $p = $this->request->query['page'] ?? '1';
        return is_string($p) && ctype_digit($p) ? max(1, min((int)$p, 100000)) : 1;
    }

    public function cookie(string $name): ?string
    {
        if ($this->requestCookies === null) {
            $this->requestCookies = [];
            foreach (explode(';', (string)$this->request->header('cookie', '')) as $pair) {
                $kv = explode('=', trim($pair), 2);
                if (count($kv) === 2) {
                    $this->requestCookies[$kv[0]] = rawurldecode($kv[1]);
                }
            }
        }
        return $this->requestCookies[$name] ?? null;
    }

    /** the existing session, or null (visitors who never logged in have none) */
    public function session(): ?Session
    {
        if (!$this->sessionLoaded) {
            $this->sessionLoaded = true;
            $this->session = Session::load($this->db, $this->encrypter, $this->cookie(Session::COOKIE));
        }
        return $this->session;
    }

    /** the session, started if there is none yet (login form, CSRF token) */
    public function startSession(): Session
    {
        return $this->session() ?? ($this->session = Session::start($this->db, $this->encrypter));
    }

    /** @return array{id: int, email: string, name: string, role: string}|null */
    public function user(): ?array
    {
        if (!$this->userLoaded) {
            $this->userLoaded = true;
            $id = $this->session()?->userId;
            $this->user = $id !== null ? $this->users->find($id) : null;
        }
        return $this->user;
    }

    /** whether the signed-in user is an admin (not an editor) */
    public function isAdmin(): bool
    {
        return ($this->user()['role'] ?? null) === Users::ADMIN;
    }

    /** a site path in the language of the content: url('/tags') is "/uz/tags" on an Uzbek page */
    public function url(string $path): string
    {
        return Locales::path($this->contentLocale, $path);
    }

    /** the CSRF token of the session (starting one) */
    public function csrf(): string
    {
        return $this->startSession()->csrf;
    }

    /** whether a form/API request carries the session's CSRF token (_token field or X-CSRF-Token header) */
    public function validCsrf(): bool
    {
        $token = $this->request->header('x-csrf-token') ?? $this->input('_token');
        return $this->session()?->validCsrf(is_string($token) ? $token : null) ?? false;
    }

    /**
     * The CSRF token of a form that visitors without a session send (the comment form): the session's token when
     * there is a session, otherwise a random value kept in a signed HttpOnly, SameSite=Lax cookie (set here when
     * missing). No session row is created for it.
     */
    public function formToken(): string
    {
        if ($this->session() !== null) {
            return $this->session()->csrf;
        }
        $token = $this->visitorToken();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $this->cookies[] = self::VISITOR_COOKIE . '=' . $this->encrypter->sign($token, self::VISITOR_PURPOSE)
                . '; Path=/; Max-Age=' . (30 * 86400) . '; HttpOnly; SameSite=Lax' . ($this->config->secureCookies ? '; Secure' : '');
            $this->requestCookies[self::VISITOR_COOKIE] = $this->encrypter->sign($token, self::VISITOR_PURPOSE); // same token for later forms of this page
        }
        return $token;
    }

    /** whether the request carries the token of formToken(): the session's, or the visitor cookie's */
    public function validFormToken(): bool
    {
        if ($this->validCsrf()) {
            return true;
        }
        $sent = $this->input('_token');
        $token = $this->visitorToken();
        return $token !== null && is_string($sent) && hash_equals($token, $sent);
    }

    /** the token in the visitor cookie, when its signature is right */
    private function visitorToken(): ?string
    {
        $cookie = $this->cookie(self::VISITOR_COOKIE);
        $token = $cookie !== null ? $this->encrypter->unsign($cookie, self::VISITOR_PURPOSE) : null;
        return $token !== null && preg_match('/^[a-f0-9]{64}$/', $token) ? $token : null;
    }

    /** the client address (behind a trusted proxy: Fly-Client-IP or the first X-Forwarded-For entry) */
    public function ip(): string
    {
        if ($this->config->trustProxy) {
            $forwarded = $this->request->header('fly-client-ip') ?? trim(explode(',', (string)$this->request->header('x-forwarded-for', ''))[0]);
            if ($forwarded !== '') {
                return $forwarded;
            }
        }
        $remote = $this->request->remote;
        return preg_match('/^\[?([^\]]+?)\]?:\d+$/', $remote, $m) ? $m[1] : $remote;
    }

    /** absolute base URL: APP_URL, otherwise from the Host header */
    public function baseUrl(): string
    {
        if ($this->config->appUrl !== '') {
            return $this->config->appUrl;
        }
        $host = (string)$this->request->header('host', 'localhost');
        if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host) && !preg_match('/^\[[0-9a-f:]+\](:\d+)?$/i', $host)) {
            $host = 'localhost';
        }
        $https = $this->config->trustProxy && $this->request->header('x-forwarded-proto') === 'https';
        return ($https ? 'https' : 'http') . "://$host";
    }

    public function isApi(): bool
    {
        return $this->request->path === '/api' || str_starts_with($this->request->path, '/api/');
    }
}
