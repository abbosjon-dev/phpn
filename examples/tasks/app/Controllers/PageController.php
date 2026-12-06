<?php

namespace App\Controllers;

use App\Models\Task;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** web pages: views/web/*.tpl — the signed-in user's tasks (session cookie), otherwise the shared guest list */
class PageController
{
    public function home(): Response
    {
        $tasks = Task::ownedBy(auth()->id())->latest()->get(); // a Phpn\Collection: the open count needs no second query
        return view('web/Home', [
            'tasks' => $tasks,
            'remaining' => $tasks->where('done', false)->count(),
            'user' => auth()->user()?->name ?? '',
        ]);
    }

    // GET /login — the form carries the CSRF token ({csrf}); the 'csrf' middleware checks it on POST
    public function loginForm(): Response
    {
        return view('web/Login', ['error' => session('error', ''), 'email' => session('email', '')]);
    }

    // POST /login — a session login (new session id), then back to the list
    public function login(Request $r): Response
    {
        $email = strtolower(trim((string)$r->input('email', '')));
        if (auth()->attempt($email, (string)$r->input('password', ''))) {
            return Response::redirect('/');
        }
        if (auth()->twoFactorPending() !== null) {
            return Response::redirect('/two-factor'); // the password was right; the account has two-factor authentication on
        }
        session()->flash('error', 'Wrong email or password');
        session()->flash('email', $email);
        return Response::redirect('/login');
    }

    public function logout(): Response
    {
        auth()->logout();
        return Response::redirect('/');
    }
}
