<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\RateLimiter;
use Blog\Users;
use Blog\View;
use Phpn\Http\Response;

/** Login and logout of the admin. */
final class AuthController
{
    public function __construct(private Users $users, private RateLimiter $limiter, private View $view)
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
            return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => $email,
                'error' => t('login.too_many', n: max(1, (int)ceil($this->limiter->retryAfter($bucket) / 60)))], 429);
        }
        $user = $this->users->attempt($email, (string)$c->input('password', ''));
        if ($user === null) {
            return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => $email, 'error' => t('login.failed')], 422);
        }
        $this->limiter->clear($bucket);
        $c->startSession()->login($user['id']);
        $c->session()?->flash(t('login.welcome', name: $user['name']));
        $next = (string)$c->input('next', '/admin');
        return Response::redirect(str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/admin', 303);
    }

    public function logout(Context $c): Response
    {
        $c->session()?->destroy();
        return Response::redirect('/', 303);
    }
}
