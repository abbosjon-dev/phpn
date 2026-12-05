<?php
// phpn test  — account security: forgotten password (e-mailed link), two-factor authentication (TOTP) for the API and the web page

require __DIR__ . '/../server.php';

use Phpn\Mail;
use Phpn\Model;
use Phpn\RateLimiter;
use Phpn\Totp;

/** registers a user; returns the Authorization header with their token */
function member(string $name, string $password): array
{
    $r = post('/api/register', ['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => $password]);
    return ['Authorization' => 'Bearer ' . json_decode($r->body, true)['token']];
}

/** the CSRF token of the form on $path */
function formToken(string $path): string
{
    preg_match('/name="_token" value="([0-9a-f]+)"/', get($path)->body, $m);
    return $m[1] ?? '';
}

test('a forgotten password is reset with the e-mailed link', function () {
    Mail::fake();
    RateLimiter::flush();
    member('Eve', 'first password');
    expect(post('/api/forgot-password', ['email' => 'eve@example.com']))->toHaveStatus(200)->toHaveJson(['status' => 'passwords.sent']);
    expect(post('/api/forgot-password', ['email' => 'nobody@example.com']))->toHaveStatus(200)->toHaveJson(['status' => 'passwords.sent']);
    expect(Mail::sent())->toHaveCount(1);
    expect(Mail::last('eve@example.com')->subject)->toBe('Reset your password');
    expect(preg_match('/token=([0-9a-f]{40})/', Mail::last()->text, $m))->toBe(1);
    expect(post('/api/reset-password', ['email' => 'eve@example.com', 'token' => str_repeat('0', 40), 'password' => 'second password']))
        ->toHaveStatus(422)->toHaveJson(['status' => 'passwords.token']);
    expect(post('/api/reset-password', ['email' => 'eve@example.com', 'token' => $m[1], 'password' => 'second password']))
        ->toHaveStatus(200)->toHaveJson(['status' => 'passwords.reset']);
    expect(post('/api/reset-password', ['email' => 'eve@example.com', 'token' => $m[1], 'password' => 'third password']))->toHaveStatus(422);
    expect(post('/api/login', ['email' => 'eve@example.com', 'password' => 'first password']))->toHaveStatus(401);
    expect(post('/api/login', ['email' => 'eve@example.com', 'password' => 'second password']))->toHaveStatus(200);
});

test('the web pages: forgot password form, reset form', function () {
    Mail::fake();
    RateLimiter::flush();
    clearCookies();
    expect(get('/login')->body)->toContain('/forgot-password');
    $r = post('/forgot-password', ['email' => 'eve@example.com', '_token' => formToken('/forgot-password')]);
    expect($r->headers['Location'])->toBe('/forgot-password');
    expect(get('/forgot-password')->body)->toContain('a link to reset the password is on its way');
    preg_match('#(/reset-password\?token=[0-9a-f]{40}&email=[^\s]+)#', Mail::last()->text, $m);
    $form = get(str_replace('%40', '@', $m[1]));
    expect($form)->toHaveStatus(200);
    expect($form->body)->toContain('name="token"');
    preg_match('/name="token" value="([0-9a-f]{40})"/', $form->body, $t);
    preg_match('/name="_token" value="([0-9a-f]+)"/', $form->body, $c);
    $r = post('/reset-password', ['email' => 'eve@example.com', 'token' => $t[1], 'password' => 'web password', '_token' => $c[1]]);
    expect($r->headers['Location'])->toBe('/login');
    expect(post('/api/login', ['email' => 'eve@example.com', 'password' => 'web password']))->toHaveStatus(200);
});

test('two-factor authentication: setup, API login with a code, web login with the second step', function () {
    RateLimiter::flush();
    clearCookies();
    Model::$now = 1767225600;
    $auth = member('Finn', 'finn password');
    $setup = json_decode(post('/api/two-factor', null, $auth)->body, true);
    expect($setup['uri'])->toMatch('#^otpauth://totp/#');
    expect($setup['recovery_codes'])->toHaveCount(8);
    expect(post('/api/two-factor/confirm', ['code' => '000000'], $auth))->toHaveStatus(422);
    expect(post('/api/two-factor/confirm', ['code' => Totp::code($setup['secret'], Model::$now)], $auth))->toHaveStatus(200)->toHaveJson(['enabled' => true]);

    // the app: the password alone is not enough
    expect(post('/api/login', ['email' => 'finn@example.com', 'password' => 'finn password']))->toHaveStatus(200)->toHaveJson(['two_factor' => true]);
    Model::$now += 30;
    $r = post('/api/login', ['email' => 'finn@example.com', 'password' => 'finn password', 'code' => Totp::code($setup['secret'], Model::$now)]);
    expect($r)->toHaveStatus(200)->toHaveJson(['user' => ['name' => 'Finn']]);
    expect(post('/api/login', ['email' => 'finn@example.com', 'password' => 'finn password', 'code' => Totp::code($setup['secret'], Model::$now)]))
        ->toHaveStatus(422); // a code works once

    // the web page: password, then the code
    $r = post('/login', ['email' => 'finn@example.com', 'password' => 'finn password', '_token' => formToken('/login')]);
    expect($r->headers['Location'])->toBe('/two-factor');
    expect(get('/api/me'))->toHaveStatus(401);
    $r = post('/two-factor', ['code' => '111111', '_token' => formToken('/two-factor')]);
    expect($r->headers['Location'])->toBe('/two-factor');
    Model::$now += 30;
    $r = post('/two-factor', ['code' => Totp::code($setup['secret'], Model::$now), '_token' => formToken('/two-factor')]);
    expect($r->headers['Location'])->toBe('/');
    expect(get('/api/me'))->toHaveStatus(200)->toHaveJson(['user' => ['name' => 'Finn']]);

    // turning it off needs a 2FA-checked login (the first token was made before 2FA was on)
    expect(delete('/api/two-factor', $auth))->toHaveStatus(403);
    expect(delete('/api/two-factor'))->toHaveStatus(204); // the session passed the code
    clearCookies();
    expect(post('/api/login', ['email' => 'finn@example.com', 'password' => 'finn password']))->toHaveJson(['user' => ['name' => 'Finn']]);
    Model::$now = 0;
});
