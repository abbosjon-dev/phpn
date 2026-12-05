<?php

use App\Controllers\AccountController as A;
use Phpn\EmailVerification;
use Phpn\Server;

$server = new Server(db: 'sqlite::memory:', log: false);

$server->post('/login', [A::class, 'login']);
$server->post('/two-factor-challenge', [A::class, 'challenge']);
$server->post('/api/login', [A::class, 'apiLogin']);
$server->get('/api/me', [A::class, 'me'], middleware: 'auth');
$server->get('/api/secure', fn () => ['secure' => true], middleware: ['auth', '2fa']);
$server->get('/api/verified', fn () => ['verified' => true], middleware: ['auth', 'verified']);
$server->post('/user/two-factor', [A::class, 'enableTwoFactor'], middleware: 'auth');
$server->post('/user/two-factor/confirm', [A::class, 'confirmTwoFactor'], middleware: 'auth');
$server->post('/forgot-password', [A::class, 'forgot']);
$server->post('/reset-password', [A::class, 'reset']);
$server->get('/unsubscribe', [A::class, 'unsubscribe'], middleware: 'signed');
EmailVerification::routes($server);
$server->get('/auth/{provider}', [A::class, 'oauthRedirect']);
$server->get('/auth/{provider}/callback', [A::class, 'oauthCallback']);

$server->run();
