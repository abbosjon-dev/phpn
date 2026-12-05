<?php

namespace App\Controllers;

use App\Models\User;
use Phpn\Http\Request;
use Phpn\Http\Response;

class AuthController
{
    public function register(Request $r): Response
    {
        $data = $r->validate(name: 'required|max:100', email: 'required|email', password: 'required|min:8');
        if (User::where('email', $data['email'])->exists()) {
            abort(422, 'The email is already registered');
        }
        $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => password_hash($data['password'], PASSWORD_DEFAULT)]);
        return Response::json(['user' => $user, 'token' => auth()->createToken($user, 'register')], 201);
    }

    public function login(Request $r): array
    {
        $data = $r->validate(email: 'required|email', password: 'required');
        $user = auth()->verify($data['email'], $data['password']) ?? abort(401, 'Wrong email or password');
        return ['user' => $user, 'token' => auth()->createToken($user, (string)$r->input('device', 'api'), (array)$r->input('abilities', ['*']))];
    }

    public function me(): array
    {
        return ['user' => auth()->user(), 'via' => auth()->via(), 'id' => auth()->id()];
    }

    public function logout(): bool
    {
        auth()->logout();
        return true;
    }
}
