<?php
// phpn-test: server smtp_server.php — auth extras: mail, signed URLs, password reset, e-mail verification, TOTP 2FA, OAuth
// phpn-test: no-web (SMTP needs raw sockets, which WebAssembly has not)

use App\Models\User;
use Phpn\Crypt;
use Phpn\EmailVerification;
use Phpn\GitHubProvider;
use Phpn\GoogleProvider;
use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Mail;
use Phpn\MailError;
use Phpn\MailMessage;
use Phpn\Model;
use Phpn\OAuth;
use Phpn\Password;
use Phpn\RateLimiter;
use Phpn\SmtpClient;
use Phpn\Totp;
use Phpn\TwoFactor;
use Phpn\URL;
use Phpn\Web\Site;

Site::$testing = true;
putenv('APP_URL=https://app.test');
putenv('APP_NAME=Tasks');
putenv('MAIL_FROM=Tasks <no-reply@app.test>');
require 'server.php';

function show(string $label, Response $r, string ...$headers): void
{
    $h = '';
    foreach ($headers as $name) {
        $v = $r->headers[$name] ?? '-';
        $h .= " $name=" . (is_array($v) ? implode(' | ', $v) : $v);
    }
    echo "$label -> {$r->status}$h", $r->body !== '' ? ' ' . rtrim($r->body) : '', "\n";
}

function json(Response $r): array
{
    return json_decode($r->body, true) ?? [];
}

/** the first link in the last e-mail's text */
function mailLink(?MailMessage $m): string
{
    return $m !== null && preg_match('#https://app\.test(/\S+)#', $m->text, $mm) ? $mm[1] : '';
}

function req(string $method, string $path, ?array $data = null, array $headers = []): Response
{
    return Site::request($method, $path, $data, $headers);
}

Model::$now = 1767225600; // 2026-01-01 00:00:00 UTC
Mail::$now = Model::$now;
$ann = User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => password_hash('correct horse', PASSWORD_DEFAULT)]);
$bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => password_hash('battery staple', PASSWORD_DEFAULT)]);

echo "== mail (array driver)\n";
Mail::fake();
Mail::to('ann@example.com', 'Ann')->subject("Hello\r\nBcc: evil@x.test")->text("Line 1\n.dot line")->html('<p>Hi</p>')->send();
(new MailMessage(['bob@example.com' => 'Bob Ü'], 'Ünïcode subject', 'plain only'))->cc('carol@example.com')->send();
echo 'sent: ', count(Mail::sent()), ' to ann: ', count(Mail::sent('ann@example.com')), ' to carol: ', count(Mail::sent('carol@example.com')), "\n";
$m = Mail::sent()[0];
$mime = $m->toMime();
foreach (explode("\r\n", substr($mime, 0, (int)strpos($mime, "\r\n\r\n"))) as $line) {
    if (preg_match('/^(From|To|Subject|MIME-Version|Date|Content-Type):/', $line)) {
        echo '  ', preg_replace('/boundary="[^"]+"/', 'boundary="…"', $line), "\n";
    }
}
echo '  bodies: ', preg_match_all('/Content-Type: text\/(plain|html); charset=UTF-8/', $mime), ' parts, text=',
    str_contains($mime, base64_encode("Line 1\n.dot line")) ? 'base64 ok' : 'bad', "\n";
$mime2 = Mail::sent()[1]->toMime();
preg_match('/^Subject: (.*)$/m', $mime2, $sm);
preg_match('/^To: (.*)$/m', $mime2, $tm);
echo '  encoded: Subject: ', trim($sm[1]), ' | To: ', trim($tm[1]), ' | Cc: ', str_contains($mime2, "Cc: carol@example.com\r\n") ? 'yes' : 'no', "\n";
try {
    Mail::to("bad\r\naddress@x.test");
} catch (MailError $e) {
    echo 'bad address: ', $e->getMessage(), "\n";
}
try {
    (new MailMessage())->subject('x')->send();
} catch (MailError $e) {
    echo 'no recipients: ', $e->getMessage(), "\n";
}

echo "== mail (log driver)\n";
Mail::$driver = 'log';
Mail::$logPath = 'mail-test.log';
@unlink('mail-test.log');
Mail::to('ann@example.com')->subject('Logged')->text('in the log')->send();
$log = (string)file_get_contents('mail-test.log');
echo explode("\n", $log)[0], "\n", 'has subject: ', str_contains($log, 'Subject: Logged') ? 'yes' : 'no', "\n";
unlink('mail-test.log');

echo "== mail (smtp driver, fake server)\n";
$port = (int)getenv('PHPN_TEST_PORT');
function smtpDump(int $port): array
{
    $c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
    fgets($c);
    fwrite($c, "XDUMP\r\n");
    $line = (string)fgets($c);
    fwrite($c, "QUIT\r\n");
    fgets($c);
    fclose($c);
    return json_decode((string)base64_decode(substr(rtrim($line), 4)), true) ?? [];
}
Mail::$driver = 'smtp';
Mail::$smtp = ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => 'mailer', 'password' => 's3cret', 'timeout' => 5];
Mail::to('ann@example.com', 'Ann')->cc('carol@example.com')->bcc('audit@example.com')->subject('Over SMTP')->text("Hi Ann\n.\nstill here")->send();
$d = smtpDump($port);
echo 'auth: ', $d['auth'], ' from: ', $d['from'], ' rcpt: ', implode(' ', $d['rcpt']), "\n";
echo 'data: subject=', str_contains($d['data'], "Subject: Over SMTP\r\n") ? 'yes' : 'no', ' bcc hidden=', str_contains($d['data'], 'audit@') ? 'no' : 'yes',
    ' body=', base64_decode(preg_replace('/\s+/', '', explode("\r\n\r\n", $d['data'], 2)[1])) === "Hi Ann\n.\nstill here" ? 'ok' : 'bad', "\n";
try {
    Mail::to('nobody@refused.test')->subject('x')->text('x')->send();
} catch (MailError $e) {
    echo 'refused: ', $e->getMessage(), "\n";
}
Mail::$smtp['password'] = 'wrong';
try {
    Mail::to('ann@example.com')->subject('x')->text('x')->send();
} catch (MailError $e) {
    echo 'bad login: ', $e->getMessage(), "\n";
}
$client = new SmtpClient('127.0.0.1', $port, '', 'mailer', 's3cret', 5.0, 'login-only');
$client->send((new MailMessage('bob@example.com', 'AUTH LOGIN', 'x'))->from('app@app.test', 'App'));
echo 'auth login: ', smtpDump($port)['auth'], ' log: ', implode(' / ', array_slice(array_filter($client->log, fn ($l) => str_starts_with($l, 'C:')), 0, 4)), "\n";
Mail::$smtp['password'] = 's3cret';
Mail::$smtp['encryption'] = 'tls';
try {
    Mail::to('ann@example.com')->subject('x')->text('x')->send();
    echo "starttls: sent?\n";
} catch (MailError $e) {
    echo "starttls refused: MailError\n";
}
Mail::$smtp['port'] = 1;
Mail::$smtp['encryption'] = 'none';
try {
    Mail::to('ann@example.com')->subject('x')->text('x')->send();
} catch (MailError $e) {
    echo 'no server: ', str_starts_with($e->getMessage(), 'SMTP: cannot connect to 127.0.0.1:1') ? 'MailError' : $e->getMessage(), "\n";
}
Mail::$smtp = null;
Mail::fake();

echo "== signed URLs\n";
$u = URL::signedRoute('/unsubscribe', ['id' => 7]);
echo preg_replace('/signature=[0-9a-f]{64}/', 'signature=<sig>', $u), "\n";
$path = substr($u, strlen('https://app.test'));
show('valid', req('GET', $path));
show('changed id', req('GET', str_replace('id=7', 'id=8', $path)));
show('no signature', req('GET', '/unsubscribe?id=7'));
$t = signed_url('/unsubscribe?id=9', 30);
$tpath = substr($t, strlen('https://app.test'));
echo 'temporary: ', preg_replace('/signature=[0-9a-f]{64}/', 'signature=<sig>', $t), "\n";
show('before expiry', req('GET', $tpath));
Model::$now += 31 * 60;
show('after expiry', req('GET', $tpath));
show('expiry removed', req('GET', preg_replace('/&?expires=\d+/', '', $tpath)));

echo "== password reset\n";
RateLimiter::flush();
Mail::fake();
show('forgot (ann)', req('POST', '/forgot-password', ['email' => 'ann@example.com']));
show('forgot (unknown)', req('POST', '/forgot-password', ['email' => 'zed@example.com']));
show('forgot (ann again)', req('POST', '/forgot-password', ['email' => 'ann@example.com']));
echo 'mails: ', count(Mail::sent()), ' to ann: ', count(Mail::sent('ann@example.com')), ' subject: ', Mail::last()?->subject, "\n";
$link = mailLink(Mail::last('ann@example.com'));
echo 'link: ', preg_replace('/token=[0-9a-f]{40}/', 'token=<40 hex>', $link), "\n";
parse_str((string)parse_url($link, PHP_URL_QUERY), $lq);
$row = db()->sql('SELECT * FROM password_reset_tokens')[0];
echo 'stored: email=', $row['email'], ' hash=', strlen($row['token']), ' plain stored=', $row['token'] === $lq['token'] ? 'yes' : 'no', "\n";
// a session of ann that the reset ends
show('login (session)', req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'correct horse']));
show('me', req('GET', '/api/me'));
show('wrong token', req('POST', '/reset-password', ['email' => 'ann@example.com', 'token' => str_repeat('0', 40), 'password' => 'new password 1']));
show('token of another email', req('POST', '/reset-password', ['email' => 'bob@example.com', 'token' => $lq['token'], 'password' => 'new password 1']));
show('short password', req('POST', '/reset-password', ['email' => 'ann@example.com', 'token' => $lq['token'], 'password' => 'short']));
show('reset', req('POST', '/reset-password', ['email' => $lq['email'], 'token' => $lq['token'], 'password' => 'new password 1']));
show('token used again', req('POST', '/reset-password', ['email' => 'ann@example.com', 'token' => $lq['token'], 'password' => 'new password 2']));
show('me (session ended)', req('GET', '/api/me'));
show('old password', req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'correct horse']));
show('new password', req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'new password 1']));
// expiry
RateLimiter::flush();
$tok = Password::createToken($bob);
Model::$now += 61 * 60;
show('expired token', req('POST', '/reset-password', ['email' => 'bob@example.com', 'token' => $tok, 'password' => 'new password 3']));
echo 'deleted expired: ', Password::deleteExpired(), "\n";
// throttle: 5 failed attempts
RateLimiter::flush();
$tok = Password::createToken($bob);
for ($i = 0; $i < 5; $i++) {
    Password::reset('bob@example.com', str_repeat('1', 40), 'whatever123');
}
echo 'after 5 failures: ', Password::reset('bob@example.com', $tok, 'whatever123'), "\n";
RateLimiter::flush();
echo 'after the window: ', Password::reset('bob@example.com', $tok, 'whatever123'), "\n";
Site::$cookies = [];

echo "== e-mail verification\n";
RateLimiter::flush();
Mail::fake();
$tok = json(req('POST', '/api/login', ['email' => 'bob@example.com', 'password' => 'whatever123']))['token'];
$bh = ['Authorization' => "Bearer $tok"];
show('verified route (unverified)', req('GET', '/api/verified', null, $bh));
show('send link', req('POST', '/email/verification-notification', null, $bh));
$link = mailLink(Mail::last('bob@example.com'));
echo 'link: ', preg_replace(['/signature=[0-9a-f]{64}/', '#/[0-9a-f]{40}\?#'], ['signature=<sig>', '/<sha1>?'], $link), "\n";
show('tampered hash', req('GET', preg_replace('#/[0-9a-f]{40}\?#', '/' . sha1('x') . '?', $link)));
show('other user id', req('GET', str_replace('/verify/2/', '/verify/1/', $link)));
show('open link', req('GET', $link));
show('open again', req('GET', $link));
echo 'column set: ', User::find(2)->email_verified_at === Model::$now ? 'yes' : 'no', "\n";
show('verified route', req('GET', '/api/verified', null, $bh));
show('send link again', req('POST', '/email/verification-notification', null, $bh));
EmailVerification::$redirectTo = '/home';
$link = mailLink(Mail::last('bob@example.com'));
show('page request, redirect', req('GET', substr(URL::signedRoute('/email/verify/2/' . sha1('bob@example.com'), [], 60), strlen('https://app.test')), null, ['Accept' => 'text/html']), 'Location');
Model::$now += 2 * 3600;
$u = substr(EmailVerification::url($ann), strlen('https://app.test'));
Model::$now += 3601;
show('expired link', req('GET', $u));

echo "== TOTP (RFC 6238 test vectors)\n";
$seed = Totp::base32Encode('12345678901234567890');
$seed32 = Totp::base32Encode('12345678901234567890123456789012');
echo 'base32: ', implode(' ', array_map(fn ($s) => Totp::base32Encode($s), ['f', 'fo', 'foo', 'foob', 'fooba', 'foobar'])), ' / ', Totp::base32Decode('MZXW6YTBOI======'), "\n";
foreach ([59, 1111111109, 1111111111, 1234567890, 2000000000, 20000000000] as $time) {
    echo "  $time: sha1=", Totp::code($seed, $time, 8), ' sha256=', Totp::code($seed32, $time, 8, 30, 'sha256'), "\n";
}
echo 'hotp (RFC 4226): ', implode(' ', array_map(fn ($c) => Totp::hotp('12345678901234567890', $c), range(0, 9))), "\n";
$s = 'JBSWY3DPEHPK3PXP';
$now = 1767225600;
$code = Totp::code($s, $now);
echo 'verify now: ', Totp::verify($s, $code, 1, $now), ' -30s: ', Totp::verify($s, Totp::code($s, $now - 30), 1, $now) ?? 'null',
    ' -60s: ', Totp::verify($s, Totp::code($s, $now - 60), 1, $now) ?? 'null', ' replay: ', Totp::verify($s, $code, 1, $now, intdiv($now, 30)) ?? 'null',
    ' spaces: ', Totp::verify($s, substr($code, 0, 3) . ' ' . substr($code, 3), 1, $now) !== null ? 'ok' : 'null', ' junk: ', Totp::verify($s, 'abcdef', 1, $now) ?? 'null', "\n";
echo 'uri: ', Totp::uri($s, 'ann@example.com', 'Tasks App'), "\n";
echo 'secret: ', strlen(Totp::secret()), ' chars, base32=', preg_match('/^[A-Z2-7]{32}$/', Totp::secret()) ? 'yes' : 'no', "\n";
$enc = Crypt::encrypt('JBSWY3DPEHPK3PXP');
$bad = substr($enc, 0, 20) . ($enc[20] === 'A' ? 'B' : 'A') . substr($enc, 21);
echo 'crypt: ', Crypt::decrypt($enc), ' tampered=', var_export(Crypt::decrypt($bad), true), ' fresh nonce=', Crypt::encrypt('x') !== Crypt::encrypt('x') ? 'yes' : 'no',
    ' format=', substr($enc, 0, 3), ' other context=', var_export(Crypt::decrypt(Crypt::encrypt('x', 'a'), 'b'), true), "\n";
// a payload of the earlier format (v1: HMAC-SHA-256 in counter mode) still decrypts, and asks to be rotated
$key = Phpn\Security::key();
$nonce = str_repeat("\1", 16);
$ks = hash_hmac('sha256', $nonce . '0', hash_hmac('sha256', 'phpn-crypt-enc', $key, true), true);
$ct = '';
foreach (str_split('legacy secret') as $i => $ch) {
    $ct .= chr(ord($ch) ^ ord($ks[$i]));
}
$v1 = 'v1.' . base64_encode($nonce . $ct . hash_hmac('sha256', $nonce . $ct, hash_hmac('sha256', 'phpn-crypt-mac', $key, true), true));
echo 'v1: ', Crypt::decrypt($v1), ' needs rotation=', var_export(Crypt::encrypter()->needsRotation($v1), true),
    ', rotated=', Crypt::decrypt(Crypt::encrypter()->rotate($v1)), ', signed=', Crypt::unsign(Crypt::sign('7', 'p'), 'p'), "\n";

echo "== two-factor login\n";
RateLimiter::flush();
Site::$cookies = [];
Model::$now = 1767225600;
\Phpn\Auth::$actingAs = $ann;
$setup = json(req('POST', '/user/two-factor'));
echo 'setup: secret=', strlen($setup['secret']), ' uri=', preg_replace('/secret=[A-Z2-7]+/', 'secret=<secret>', $setup['uri']), ' codes=', count($setup['recovery_codes']),
    ' format=', preg_match('/^[0-9a-f]{5}-[0-9a-f]{5}$/', $setup['recovery_codes'][0]) ? 'ok' : 'bad', "\n";
$secret = $setup['secret'];
$row = db()->sql('SELECT * FROM two_factor_auth')[0];
echo 'stored: secret encrypted=', str_starts_with($row['secret'], 'v2:') && !str_contains($row['secret'], $secret) ? 'yes' : 'no',
    ' codes hashed=', str_contains($row['recovery_codes'], $setup['recovery_codes'][0]) ? 'no' : 'yes', "\n";
echo 'enabled before confirm: ', var_export(TwoFactor::enabled($ann), true), "\n";
show('confirm (wrong)', req('POST', '/user/two-factor/confirm', ['code' => '000000']));
show('confirm', req('POST', '/user/two-factor/confirm', ['code' => Totp::code($secret, Model::$now)]));
\Phpn\Auth::$actingAs = null;
echo 'enabled: ', var_export(TwoFactor::enabled($ann), true), "\n";
show('login (password ok)', req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'new password 1']));
show('me (pending)', req('GET', '/api/me'));
show('challenge (wrong)', req('POST', '/two-factor-challenge', ['code' => '123456']));
show('challenge (replayed confirm code)', req('POST', '/two-factor-challenge', ['code' => Totp::code($secret, Model::$now)]));
Model::$now += 30;
show('challenge', req('POST', '/two-factor-challenge', ['code' => Totp::code($secret, Model::$now)]));
show('me', req('GET', '/api/me'));
show('secure (session)', req('GET', '/api/secure'));
show('challenge again', req('POST', '/two-factor-challenge', ['code' => Totp::code($secret, Model::$now)]));
// recovery code
Site::$cookies = [];
req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'new password 1']);
show('challenge (recovery code)', req('POST', '/two-factor-challenge', ['code' => strtoupper($setup['recovery_codes'][2])]));
echo 'recovery codes left: ', TwoFactor::remainingRecoveryCodes($ann), "\n";
Site::$cookies = [];
req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'new password 1']);
show('recovery code reused', req('POST', '/two-factor-challenge', ['code' => $setup['recovery_codes'][2]]));
Site::$cookies = [];
req('POST', '/login', ['email' => 'ann@example.com', 'password' => 'new password 1']);
// throttle: 5 wrong codes per minute
RateLimiter::flush();
for ($i = 0; $i < 5; $i++) {
    req('POST', '/two-factor-challenge', ['code' => '000000']);
}
Model::$now += 30;
show('right code after 5 wrong', req('POST', '/two-factor-challenge', ['code' => Totp::code($secret, Model::$now)]));
RateLimiter::flush();
show('right code (throttle cleared)', req('POST', '/two-factor-challenge', ['code' => Totp::code($secret, Model::$now)]));
// API tokens
Site::$cookies = [];
show('api login (no code)', req('POST', '/api/login', ['email' => 'ann@example.com', 'password' => 'new password 1']));
Model::$now += 30;
$tok = json(req('POST', '/api/login', ['email' => 'ann@example.com', 'password' => 'new password 1', 'code' => Totp::code($secret, Model::$now)]))['token'];
show('secure (2fa token)', req('GET', '/api/secure', null, ['Authorization' => "Bearer $tok"]));
$plain = auth()->createToken($ann, 'old', ['*']);
show('secure (token without 2fa)', req('GET', '/api/secure', null, ['Authorization' => "Bearer $plain"]));
show('secure (bob, no 2fa)', req('GET', '/api/secure', null, $bh));
TwoFactor::disable($ann);
show('secure (2fa disabled)', req('GET', '/api/secure', null, ['Authorization' => "Bearer $plain"]));

echo "== OAuth\n";
// an in-process fake provider: GitHub-like and Google-like endpoints (no network)
$codes = [];
$fake = new \Phpn\Http\Server();
$authorize = function (Request $r) use (&$codes) {
    $code = 'code-' . (count($codes) + 1);
    $codes[$code] = ['challenge' => $r->query('code_challenge'), 'user' => $r->query('login_as', 'octo')];
    return Response::redirect($r->query('redirect_uri') . '?code=' . $code . '&state=' . $r->query('state'));
};
$fake->get('/login/oauth/authorize', $authorize);
$fake->get('/auth', $authorize);
$fake->post('/login/oauth/access_token', function (Request $r) use (&$codes) {
    parse_str($r->body, $f);
    $c = $codes[$f['code'] ?? ''] ?? null;
    unset($codes[$f['code'] ?? '']);
    $pkce = $c !== null && rtrim(strtr(base64_encode(hash('sha256', (string)($f['code_verifier'] ?? ''), true)), '+/', '-_'), '=') === $c['challenge'];
    if ($c === null || !$pkce || ($f['client_secret'] ?? '') !== 'gh-secret') {
        return Response::json(['error' => 'bad_verification_code', 'error_description' => $pkce ? 'bad code' : 'PKCE check failed'], 400);
    }
    return Response::json(['access_token' => 'tok-' . $c['user'], 'token_type' => 'bearer']);
});
$fake->get('/user', function (Request $r) {
    $who = substr((string)$r->header('authorization'), strlen('Bearer tok-'));
    return ['octo' => ['id' => 583231, 'login' => 'octocat', 'name' => 'The Octocat', 'email' => null, 'avatar_url' => 'https://a.test/o.png'],
        'bob' => ['id' => 99, 'login' => 'bobby', 'name' => 'Bob GH', 'email' => 'bob@example.com']][$who] ?? Response::json(['message' => 'Bad credentials'], 401);
});
$fake->get('/user/emails', function (Request $r) {
    $who = substr((string)$r->header('authorization'), strlen('Bearer tok-'));
    return $who === 'octo' ? [['email' => 'octo@github.test', 'primary' => true, 'verified' => true]] : [['email' => 'bob@example.com', 'primary' => true, 'verified' => true]];
});
$fake->post('/token', fn (Request $r) => Response::json(['access_token' => 'g-token']));
$fake->get('/userinfo', fn () => ['sub' => 'g-1', 'name' => 'Ann G', 'email' => 'ann@example.com', 'email_verified' => false]);
OAuth::fake($fake);
OAuth::register('github', new GitHubProvider('gh-client', 'gh-secret', '/auth/github/callback', 'http://github.test', 'http://api.github.test'));
OAuth::register('google', new GoogleProvider('g-client', 'g-secret', '/auth/google/callback', 'http://google.test/auth', 'http://google.test/token', 'http://google.test/userinfo'));

function oauthFlow(\Phpn\Http\Server $fake, string $provider, string $loginAs = 'octo'): Response
{
    $r = req('GET', "/auth/$provider");
    $loc = (string)$r->headers['Location'];
    $u = parse_url($loc);
    parse_str((string)$u['query'], $q);
    $q['login_as'] = $loginAs;
    // the browser at the provider: it redirects back with a code
    $back = $fake->handle(new Request('GET', (string)$u['path'], $q, [], '', '127.0.0.1:1'));
    return req('GET', substr((string)$back->headers['Location'], strlen('https://app.test')));
}

Site::$cookies = [];
$r = req('GET', '/auth/github');
$loc = (string)$r->headers['Location'];
parse_str((string)parse_url($loc, PHP_URL_QUERY), $q);
echo 'redirect: ', $r->status, ' ', explode("?", $loc)[0], "\n";
echo '  params: ', implode(', ', array_map(fn ($k) => $k . '=' . (in_array($k, ['state', 'code_challenge'], true) ? '<' . strlen($q[$k]) . ' chars>' : $q[$k]), array_keys($q))), "\n";
show('callback with a wrong state', req('GET', '/auth/github/callback?code=x&state=' . str_repeat('0', 40)));
show('callback after the state was used', req('GET', '/auth/github/callback?code=x&state=' . $q['state']));
Site::$cookies = [];
show('login (new user)', oauthFlow($fake, 'github'));
show('me', req('GET', '/api/me'));
echo 'identities: ', json_encode(OAuth::identities(User::find(3))), ' verified: ', User::find(3)->email_verified_at !== null ? 'yes' : 'no', "\n";
Site::$cookies = [];
show('login again (same user)', oauthFlow($fake, 'github'));
echo 'users: ', User::count(), "\n";
Site::$cookies = [];
show('login (verified e-mail of bob: linked)', oauthFlow($fake, 'github', 'bob'));
echo 'bob identities: ', json_encode(OAuth::identities($bob)), "\n";
Site::$cookies = [];
show('google (unverified e-mail of ann)', oauthFlow($fake, 'google'));
show('denied by the user', (function () {
    $r = req('GET', '/auth/github');
    parse_str((string)parse_url((string)$r->headers['Location'], PHP_URL_QUERY), $q);
    return req('GET', '/auth/github/callback?error=access_denied&state=' . $q['state']);
})());
OAuth::register('github', new GitHubProvider('gh-client', 'wrong-secret', '/auth/github/callback', 'http://github.test', 'http://api.github.test'));
show('token exchange refused', oauthFlow($fake, 'github'));
echo "done\n";
