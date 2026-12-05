<?php

namespace App\Controllers;

use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\OAuth;
use Phpn\Password;
use Phpn\TwoFactor;

class AccountController
{
    /** session login with a two-factor step */
    public function login(Request $r): mixed
    {
        if (auth()->attempt((string)$r->input('email'), (string)$r->input('password'))) {
            return ['ok' => true];
        }
        return auth()->twoFactorPending() !== null ? ['two_factor' => true] : Response::json(['error' => 'Wrong email or password'], 401);
    }

    public function challenge(Request $r): mixed
    {
        return auth()->twoFactorChallenge((string)$r->input('code')) ? ['ok' => true] : Response::json(['error' => 'Invalid code'], 422);
    }

    /** API tokens: users with 2FA send "code" too; the token then carries the '2fa' ability */
    public function apiLogin(Request $r): mixed
    {
        $user = auth()->verify((string)$r->input('email'), (string)$r->input('password')) ?? abort(401, 'Wrong email or password');
        $abilities = ['*'];
        if (TwoFactor::enabled($user)) {
            $code = $r->input('code');
            if ($code === null) {
                return ['two_factor' => true];
            }
            if (!TwoFactor::verify($user, (string)$code)) {
                abort(422, 'Invalid code');
            }
            $abilities[] = TwoFactor::VERIFIED;
        }
        return ['token' => auth()->createToken($user, 'test', $abilities)];
    }

    public function me(): array
    {
        return ['user' => auth()->user(), 'via' => auth()->via()];
    }

    public function enableTwoFactor(): array
    {
        return TwoFactor::enable(auth()->user());
    }

    public function confirmTwoFactor(Request $r): mixed
    {
        return TwoFactor::confirm(auth()->user(), (string)$r->input('code')) ? ['enabled' => true] : Response::json(['error' => 'Invalid code'], 422);
    }

    public function forgot(Request $r): Response
    {
        $s = Password::sendResetLink((string)$r->input('email'));
        return Response::json(['status' => $s], $s === Password::THROTTLED ? 429 : 200);
    }

    public function reset(Request $r): Response
    {
        $s = Password::reset((string)$r->input('email'), (string)$r->input('token'), (string)$r->input('password'));
        return Response::json(['status' => $s], $s === Password::PASSWORD_RESET ? 200 : ($s === Password::THROTTLED ? 429 : 422));
    }

    public function unsubscribe(Request $r): array
    {
        return ['unsubscribed' => (int)$r->query('id')];
    }

    public function oauthRedirect(string $provider): Response
    {
        return OAuth::redirect($provider);
    }

    public function oauthCallback(Request $r, string $provider): array
    {
        return ['user' => OAuth::login($provider, $r), 'via' => auth()->via()];
    }
}
