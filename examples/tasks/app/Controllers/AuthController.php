<?php

namespace App\Controllers;

use App\Models\User;
use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * Accounts for the app: POST /api/register and /api/login answer with an API token ("<id>|<secret>"); the app keeps it
 * and sends "Authorization: Bearer <token>". POST /api/logout deletes the token that made the request.
 */
class AuthController
{
    // POST /api/register  {"name": "...", "email": "...", "password": "..."}  -> 201 {"user": {...}, "token": "..."}
    public function register(Request $r): Response
    {
        $data = $r->validate(name: 'required|string|max:100', email: 'required|email|max:200', password: 'required|string|min:8|max:72');
        if (User::where('email', strtolower($data['email']))->exists()) {
            abort(422, 'This email is already registered');
        }
        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => password_hash($data['password'], PASSWORD_DEFAULT),
        ]);
        return Response::json(['user' => $user, 'token' => auth()->createToken($user, (string)$r->input('device', 'app'))], 201);
    }

    // POST /api/login  {"email": "...", "password": "...", "device": "phone"}  -> {"user": {...}, "token": "..."}
    public function login(Request $r): Response
    {
        $data = $r->validate(email: 'required|email', password: 'required|string');
        $user = auth()->verify(strtolower($data['email']), $data['password']) ?? abort(401, 'Wrong email or password');
        return Response::json(['user' => $user, 'token' => auth()->createToken($user, (string)$r->input('device', 'app'))]);
    }

    // GET /api/me
    public function me(): array
    {
        return ['user' => auth()->user()];
    }

    // POST /api/logout  -> 204
    public function logout(): bool
    {
        auth()->logout();
        return true;
    }
}
