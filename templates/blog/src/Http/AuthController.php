<?php

declare(strict_types=1);

namespace App\Http;

use App\Users;
use App\View;
use Phpn\Http\Response;

/** Logging the admin in and out. */
final class AuthController
{
    public function __construct(private Users $users, private View $view)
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
        $user = $this->users->attempt($email, (string)$c->input('password', ''));
        if ($user === null) {
            return $this->view->page($c, 'login', ['title' => t('login.title'), 'email' => $email, 'error' => t('login.failed')], 422);
        }
        $session = $c->startSession();
        $session->login($user['id']);
        $session->flash(t('login.welcome', name: $user['name']));
        return Response::redirect('/admin', 303);
    }

    public function logout(Context $c): Response
    {
        $c->session()?->destroy();
        return Response::redirect('/', 303);
    }
}
