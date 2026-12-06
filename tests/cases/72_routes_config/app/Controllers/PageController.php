<?php

namespace App\Controllers;

use Phpn\Http\Request;

class PageController
{
    public function home(): string
    {
        return '<h1>' . config('app.name') . '</h1> <a href="' . route('about') . '">about</a>';
    }

    public function contact(Request $r): string
    {
        return "contact via {$r->method}";
    }

    public function user(int $user): array
    {
        return ['user' => $user, 'url' => route('admin.users.show', $user)];
    }

    public function report(int $year, int $month): array
    {
        return ['year' => $year, 'month' => $month];
    }
}
