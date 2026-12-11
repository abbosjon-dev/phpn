<?php

declare(strict_types=1);

namespace App\Http;

use App\Config;
use App\Database;
use App\Users;
use Phpn\Encrypter;
use Phpn\Http\Request;

/** One request: its input, route parameters, cookies, session and signed-in user. */
final class Context
{
    /** @var array<string, string> route parameters */
    public array $params = [];
    /** @var list<string> Set-Cookie values added while handling the request */
    public array $cookies = [];
    private ?Session $session = null;
    private bool $sessionLoaded = false;
    /** @var array{id: int, email: string, name: string}|null */
    private ?array $user = null;
    private bool $userLoaded = false;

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

    /** a query or form value */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->request->input($key, $default);
    }

    public function cookie(string $name): ?string
    {
        foreach (explode(';', (string)$this->request->header('cookie', '')) as $pair) {
            $kv = explode('=', trim($pair), 2);
            if (count($kv) === 2 && $kv[0] === $name) {
                return rawurldecode($kv[1]);
            }
        }
        return null;
    }

    /** the session of the request's cookie, or null (visitors who never opened the login form have none) */
    public function session(): ?Session
    {
        if (!$this->sessionLoaded) {
            $this->sessionLoaded = true;
            $this->session = Session::load($this->db, $this->encrypter, $this->cookie(Session::COOKIE));
        }
        return $this->session;
    }

    /** the session, started when there is none yet */
    public function startSession(): Session
    {
        return $this->session() ?? ($this->session = Session::start($this->db, $this->encrypter));
    }

    /** @return array{id: int, email: string, name: string}|null the signed-in admin */
    public function user(): ?array
    {
        if (!$this->userLoaded) {
            $this->userLoaded = true;
            $id = $this->session()?->userId;
            $this->user = $id !== null ? $this->users->find($id) : null;
        }
        return $this->user;
    }

    /** the session's CSRF token (starts a session) */
    public function csrf(): string
    {
        return $this->startSession()->csrf;
    }

    /** the site's absolute address, from the Host header (absolute links in the feeds; https with SECURE_COOKIES=1) */
    public function baseUrl(): string
    {
        $host = (string)$this->request->header('host', 'localhost');
        return ($this->config->secureCookies ? 'https' : 'http') . '://' . (preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host) ? $host : 'localhost');
    }

    /** whether the form carries the session's CSRF token (the _token field) */
    public function validCsrf(): bool
    {
        $token = $this->input('_token');
        return $this->session()?->validCsrf(is_string($token) ? $token : null) ?? false;
    }
}
