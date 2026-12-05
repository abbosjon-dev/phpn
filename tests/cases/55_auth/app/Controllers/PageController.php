<?php

namespace App\Controllers;

use Phpn\Http\Request;
use Phpn\Http\Response;

class PageController
{
    public function loginForm(): Response
    {
        return view('web/Login', ['error' => session('error', ''), 'email' => session('email', '')]);
    }

    public function login(Request $r): Response
    {
        if (auth()->attempt((string)$r->input('email', ''), (string)$r->input('password', ''))) {
            session()->flash('status', 'Welcome back');
            return Response::redirect('/dashboard');
        }
        session()->flash('error', 'Wrong email or password');
        session()->flash('email', (string)$r->input('email', ''));
        return Response::redirect('/login');
    }

    public function dashboard(): string
    {
        return 'Hello ' . auth()->user()->name . ' (' . auth()->via() . ') ' . session('status', '-');
    }

    public function logout(): Response
    {
        auth()->logout();
        return Response::redirect('/login');
    }

    public function counter(): array
    {
        $n = session('n', 0) + 1;
        session()->put('n', $n);
        return ['n' => $n, 'all' => session()->all()];
    }
}
