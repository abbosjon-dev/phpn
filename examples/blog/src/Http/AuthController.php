<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\ActivityLog;
use Blog\RateLimiter;
use Blog\TwoFactor;
use Blog\Users;
use Blog\View;
use Phpn\Http\Response;

/**
 * Login and logout of the admin. With two-factor authentication on, the password alone does not sign in: the
 * session remembers the user for five minutes (PENDING) and /login/2fa asks for a code from the authenticator app
 * or a recovery code; 5 wrong codes lock the account's code step for 5 minutes.
 */
final class AuthController
{
    private const PENDING = 'login_2fa';
    private const PENDING_SECONDS = 300;

    public function __construct(private Users $users, private TwoFactor $twoFactor, private RateLimiter $limiter, private View $view, private ActivityLog $activity)
    {
    }

    public function form(Context $c): Response
    {
        if ($c->user() !== null) {
            return Response::redirect('/admin', 303);
        }
        $c->startSession(); // the form's CSRF token lives in the session
        return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => '', 'error' => null]);
    }

    public function login(Context $c): Response
    {
        $email = trim((string)$c->input('email', ''));
        $bucket = 'login:' . $c->ip();
        if (!$this->limiter->hit($bucket, 5, 300)) {
            $this->failed($c, $email, 'rate_limited');
            return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => $email,
                'error' => t('login.too_many', n: max(1, (int)ceil($this->limiter->retryAfter($bucket) / 60)))], 429);
        }
        $user = $this->users->attempt($email, (string)$c->input('password', ''));
        if ($user === null) {
            $this->failed($c, $email, 'password');
            return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => $email, 'error' => t('login.failed')], 422);
        }
        $this->limiter->clear($bucket);
        $next = self::safeNext((string)$c->input('next', '/admin'));
        if ($this->twoFactor->enabled($user['id'])) {
            $session = $c->startSession();
            $session->regenerate(); // the session that knows the password step gets a token nobody saw before
            $session->set(self::PENDING, ['user' => $user['id'], 'until' => time() + self::PENDING_SECONDS, 'next' => $next]);
            return Response::redirect('/login/2fa', 303);
        }
        return $this->signIn($c, $user, $next);
    }

    /** GET /login/2fa: the code form, while a password step is pending */
    public function twoFactorForm(Context $c): Response
    {
        if ($this->pending($c) === null) {
            return Response::redirect('/login', 303);
        }
        return $this->view->page($c, 'login-2fa', ['title' => t('login.2fa_title'), 'error' => null]);
    }

    /** POST /login/2fa (code): a TOTP code or a recovery code */
    public function twoFactor(Context $c): Response
    {
        $pending = $this->pending($c);
        if ($pending === null) {
            $c->startSession()->flash(t('login.2fa_expired'));
            return Response::redirect('/login', 303);
        }
        $bucket = '2fa:' . $pending['user'];
        if (!$this->limiter->hit($bucket, 5, 300)) {
            $wait = max(1, $this->limiter->retryAfter($bucket));
            return $this->view->page($c, 'login-2fa', ['title' => t('login.2fa_title'),
                'error' => t('login.too_many', n: max(1, (int)ceil($wait / 60)))], 429)->header('Retry-After', (string)$wait);
        }
        if (!$this->twoFactor->verify($pending['user'], (string)$c->input('code', ''), time())) {
            $known = $this->users->find($pending['user']);
            $this->failed($c, (string)($known['email'] ?? ''), 'two_factor');
            return $this->view->page($c, 'login-2fa', ['title' => t('login.2fa_title'), 'error' => t('login.2fa_failed')], 422);
        }
        $this->limiter->clear($bucket);
        $user = $this->users->find($pending['user']);
        $c->session()?->forget(self::PENDING);
        if ($user === null) {
            return Response::redirect('/login', 303);
        }
        return $this->signIn($c, $user, $pending['next']);
    }

    /** @param array{id: int, email: string, name: string} $user */
    private function signIn(Context $c, array $user, string $next): Response
    {
        $session = $c->startSession();
        $session->forget(self::PENDING);
        $session->login($user['id']);
        $this->activity->record($c, 'login.succeeded', 'user', $user['id'], $user['email'], ['two_factor' => $this->twoFactor->enabled($user['id'])], $user);
        $session->flash(t('login.welcome', name: $user['name']));
        return Response::redirect($next, 303);
    }

    /** @return array{user: int, next: string}|null the password step of this session, while it is fresh */
    private function pending(Context $c): ?array
    {
        $p = $c->session()?->get(self::PENDING);
        if (!is_array($p) || !is_int($p['user'] ?? null) || (int)($p['until'] ?? 0) < time()) {
            if ($p !== null) {
                $c->session()?->forget(self::PENDING);
            }
            return null;
        }
        return ['user' => $p['user'], 'next' => self::safeNext((string)($p['next'] ?? '/admin'))];
    }

    /** a local path to go to after login (no other host) */
    private static function safeNext(string $next): string
    {
        return str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\') ? $next : '/admin';
    }

    /**
     * A failed login in the activity log: the address that was tried (the account as its subject when it exists) and why —
     * a wrong password (or an unknown address: the same answer), a wrong code, too many attempts.
     */
    private function failed(Context $c, string $email, string $reason): void
    {
        $email = mb_substr(mb_strtolower(trim($email)), 0, 190);
        $known = $email !== '' ? $this->users->findByEmail($email) : null;
        // nobody is signed in: the entry has no user (the account tried is its subject), the address tried as the actor
        $this->activity->record($c, 'login.failed', 'user', $known['id'] ?? null, $email !== '' ? $email : '—', ['reason' => $reason],
            ['id' => null, 'email' => $email !== '' ? $email : 'anonymous']);
    }

    public function logout(Context $c): Response
    {
        if ($c->user() !== null) {
            $this->activity->record($c, 'logout', 'user', $c->user()['id'], $c->user()['email']);
        }
        $c->session()?->destroy();
        return Response::redirect('/', 303);
    }
}
