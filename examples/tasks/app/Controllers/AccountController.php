<?php

namespace App\Controllers;

use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Password;
use Phpn\TwoFactor;

/**
 * Account security (docs/server/auth.md): forgotten passwords (an e-mailed link — MAIL_DRIVER, docs/server/mail.md)
 * and two-factor authentication with an authenticator app (TOTP).
 */
class AccountController
{
    // POST /api/forgot-password  {"email": "..."}  -> {"status": "passwords.sent"} (the same answer for unknown addresses)
    public function forgot(Request $r): Response
    {
        $status = Password::sendResetLink(strtolower(trim((string)$r->input('email', ''))));
        return Response::json(['status' => $status], $status === Password::THROTTLED ? 429 : 200);
    }

    // POST /api/reset-password  {"email": "...", "token": "...", "password": "..."}
    public function reset(Request $r): Response
    {
        $status = Password::reset(strtolower(trim((string)$r->input('email', ''))), (string)$r->input('token', ''), (string)$r->input('password', ''));
        return Response::json(['status' => $status], match ($status) {
            Password::PASSWORD_RESET => 200,
            Password::THROTTLED => 429,
            default => 422,
        });
    }

    // POST /api/two-factor  -> {"secret": "...", "uri": "otpauth://...", "recovery_codes": [...]} — shown once; on after confirm
    public function enableTwoFactor(): array
    {
        return TwoFactor::enable(auth()->user());
    }

    // POST /api/two-factor/confirm  {"code": "123456"}
    public function confirmTwoFactor(Request $r): Response
    {
        return TwoFactor::confirm(auth()->user(), (string)$r->input('code', ''))
            ? Response::json(['enabled' => true]) : Response::json(['error' => 'Invalid code'], 422);
    }

    // DELETE /api/two-factor
    public function disableTwoFactor(): bool
    {
        TwoFactor::disable(auth()->user());
        return true;
    }

    // web: GET /forgot-password, POST /forgot-password
    public function forgotForm(): Response
    {
        return view('web/Forgot', ['status' => session('status', '')]);
    }

    public function sendLink(Request $r): Response
    {
        $status = Password::sendResetLink(strtolower(trim((string)$r->input('email', ''))));
        session()->flash('status', $status === Password::THROTTLED ? 'Please wait a minute before asking again.'
            : 'If this address has an account, a link to reset the password is on its way.');
        return Response::redirect('/forgot-password');
    }

    // web: GET /reset-password?token=...&email=... (the link in the e-mail), POST /reset-password
    public function resetForm(Request $r): Response
    {
        return view('web/Reset', ['token' => (string)$r->query('token', ''), 'email' => (string)$r->query('email', ''), 'error' => session('error', '')]);
    }

    public function resetPassword(Request $r): Response
    {
        $email = strtolower(trim((string)$r->input('email', '')));
        $token = (string)$r->input('token', '');
        $status = Password::reset($email, $token, (string)$r->input('password', ''));
        if ($status === Password::PASSWORD_RESET) {
            session()->flash('error', 'Your password was changed. Sign in with the new one.');
            return Response::redirect('/login');
        }
        session()->flash('error', $status === Password::INVALID_PASSWORD ? 'The password needs at least 8 characters.' : 'This link is invalid or has expired.');
        return Response::redirect('/reset-password?' . http_build_query(['token' => $token, 'email' => $email]));
    }

    // web: GET /two-factor (after the password, for users with 2FA), POST /two-factor
    public function challengeForm(): Response
    {
        if (auth()->twoFactorPending() === null) {
            return Response::redirect('/login');
        }
        return view('web/TwoFactor', ['error' => session('error', '')]);
    }

    public function challenge(Request $r): Response
    {
        if (auth()->twoFactorChallenge((string)$r->input('code', ''))) {
            return Response::redirect('/');
        }
        session()->flash('error', 'Invalid code');
        return Response::redirect(auth()->twoFactorPending() !== null ? '/two-factor' : '/login');
    }
}
