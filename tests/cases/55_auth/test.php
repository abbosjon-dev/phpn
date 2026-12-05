<?php
// phpn-test: auth — tokens (Bearer), sessions (cookie, flash, regenerate), CSRF, middleware (auth, guest, ability, alias), throttle

use App\Models\User;
use Phpn\Http\Response;
use Phpn\PersonalAccessToken;
use Phpn\RateLimiter;
use Phpn\Session;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function show(string $label, Response $r, string ...$headers): void
{
    $h = '';
    foreach ($headers as $name) {
        $v = $r->headers[$name] ?? '-';
        $v = is_array($v) ? implode(' | ', $v) : $v;
        if ($name === 'Retry-After' && $v !== '-') {
            $v = (int)$v >= 1 && (int)$v <= 60 ? '1..60' : "bad($v)";
        }
        $h .= " $name=" . preg_replace('/=[0-9a-f]{40}\.[0-9a-f]{64}/', '=<id>.<sig>', $v);
    }
    echo "$label -> {$r->status}$h", $r->body !== '' && !str_starts_with($r->body, '<') ? ' ' . rtrim($r->body) : '', "\n";
}

function json(Response $r): array
{
    return json_decode($r->body, true) ?? [];
}

function bearer(string $token): array
{
    return ['Authorization' => "Bearer $token"];
}

echo "== API tokens\n";
$r = Site::request('POST', '/api/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'correct horse']);
echo 'register -> ', $r->status, ' user=', json_encode(json($r)['user']), ' token=', preg_match('/^\d+\|[0-9a-f]{40}$/', json($r)['token']) ? 'ok' : 'bad', "\n";
show('register again', Site::request('POST', '/api/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'correct horse']));
show('register invalid', Site::request('POST', '/api/register', ['name' => 'Bob', 'email' => 'bob', 'password' => 'short']));
Site::request('POST', '/api/register', ['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'battery staple']);
show('register throttled', Site::request('POST', '/api/register', ['name' => 'Cy', 'email' => 'cy@example.com', 'password' => 'whatever1']), 'Retry-After', 'X-RateLimit-Remaining');

show('me without token', Site::request('GET', '/api/me'), 'WWW-Authenticate');
show('me with a bad token', Site::request('GET', '/api/me', null, bearer('1|' . str_repeat('0', 40))));
show('login wrong password', Site::request('POST', '/api/login', ['email' => 'ann@example.com', 'password' => 'nope']));
show('login unknown email', Site::request('POST', '/api/login', ['email' => 'zed@example.com', 'password' => 'nope']));
$ann = json(Site::request('POST', '/api/login', ['email' => 'ann@example.com', 'password' => 'correct horse', 'device' => 'phone']))['token'];
$bob = json(Site::request('POST', '/api/login', ['email' => 'bob@example.com', 'password' => 'battery staple']))['token'];
show('me (ann)', Site::request('GET', '/api/me', null, bearer($ann)), 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Set-Cookie');
show('ann adds a note', Site::request('POST', '/api/notes', ['text' => 'ann secret'], bearer($ann)));
show('bob adds a note', Site::request('POST', '/api/notes', ['text' => 'bob note'], bearer($bob)));
show('ann lists notes', Site::request('GET', '/api/notes', null, bearer($ann)));
show('bob lists notes', Site::request('GET', '/api/notes', null, bearer($bob)));
show('admin route (bob)', Site::request('GET', '/api/admin', null, bearer($bob)));
User::find(2)->update(['name' => 'Bob']);
db()->sql('UPDATE users SET is_admin = 1 WHERE id = 2');
show('admin route (bob, admin)', Site::request('GET', '/api/admin', null, bearer($bob)));

// abilities: a read-only token
$ro = json(Site::request('POST', '/api/login', ['email' => 'ann@example.com', 'password' => 'correct horse', 'abilities' => ['notes.read']]))['token'];
show('read-only token lists', Site::request('GET', '/api/notes', null, bearer($ro)));
show('read-only token writes', Site::request('POST', '/api/notes', ['text' => 'x'], bearer($ro)));

// the database keeps only hashes
$row = db()->sql('SELECT * FROM personal_access_tokens WHERE id = ?', [(int)explode('|', $ann)[0]])[0];
echo 'stored: name=', $row['name'], ' hash=', strlen($row['token']), ' plain stored=', str_contains(json_encode($row), explode('|', $ann)[1]) ? 'yes' : 'no',
    ' last_used=', $row['last_used_at'] !== null ? 'set' : 'null', "\n";
echo 'tokens of ann: ', count(auth()->tokens(User::find(1))), "\n";
$users = db()->sql('SELECT password FROM users ORDER BY id');
echo 'password hashes: ', implode(' ', array_map(fn ($u) => substr($u['password'], 0, 7) . (password_verify('correct horse', $u['password']) ? '+' : '-'), $users)), "\n";

// logout revokes the token that made the request
show('logout (ann)', Site::request('POST', '/api/logout', null, bearer($ann)));
show('me after logout', Site::request('GET', '/api/me', null, bearer($ann)));
show('read-only still works', Site::request('GET', '/api/me', null, bearer($ro)));
// expired tokens
$exp = PersonalAccessToken::issue(User::find(1), 'short', ['*'], -1);
show('expired token', Site::request('GET', '/api/me', null, bearer($exp)));

echo "== throttle\n";
RateLimiter::flush();
for ($i = 1; $i <= 5; $i++) {
    $r = Site::request('POST', '/api/login', ['email' => 'bob@example.com', 'password' => 'wrong']);
}
show('5th login (bob, wrong)', $r, 'X-RateLimit-Remaining');
show('6th login', Site::request('POST', '/api/login', ['email' => 'bob@example.com', 'password' => 'battery staple']), 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining');
RateLimiter::clear('throttle:login:ip:127.0.0.1');
echo 'after clear: ', Site::request('POST', '/api/login', ['email' => 'bob@example.com', 'password' => 'battery staple'])->status, "\n";
// the limiter API
RateLimiter::flush();
foreach ([1, 2, 3] as $i) {
    RateLimiter::hit('upload:7', 30);
}
echo 'attempts=', RateLimiter::attempts('upload:7'), ' too many(3)=', var_export(RateLimiter::tooManyAttempts('upload:7', 3), true),
    ' remaining(5)=', RateLimiter::remaining('upload:7', 5), ' in<=30=', var_export(RateLimiter::availableIn('upload:7') <= 30, true), "\n";
RateLimiter::$store = 'database';
RateLimiter::hit('db:key');
RateLimiter::hit('db:key');
echo 'database store: ', RateLimiter::attempts('db:key'), ' rows=', count(db()->sql('SELECT * FROM rate_limits')), "\n";
RateLimiter::$store = 'memory';

echo "== sessions + CSRF\n";
Site::$cookies = [];
$r = Site::request('GET', '/login');
echo 'login page -> ', $r->status, ' form token=', preg_match('/name="_token" value="([0-9a-f]{40})"/', $r->body, $m) ? 'yes' : 'no', "\n";
$csrf = $m[1];
$cookie = (string)$r->headers['Set-Cookie'];
echo 'cookie: ', preg_replace('/=[0-9a-f]{40}\.[0-9a-f]{64}/', '=<id>.<sig>', $cookie), "\n";
$sid = Site::$cookies['phpn_session'];
show('post without token', Site::request('POST', '/login', ['email' => 'ann@example.com', 'password' => 'correct horse']));
show('post with a wrong token', Site::request('POST', '/login', ['email' => 'ann@example.com', 'password' => 'x', '_token' => str_repeat('a', 40)]));
show('wrong password', Site::request('POST', '/login', ['email' => 'ann@example.com', 'password' => 'x', '_token' => $csrf]), 'Location');
$r = Site::request('GET', '/login');
echo 'flash shown: ', preg_match('/class="error">([^<]+)</', $r->body, $m) ? $m[1] : '-', ' / email kept: ', str_contains($r->body, 'value="ann@example.com"') ? 'yes' : 'no', "\n";
$r = Site::request('GET', '/login');
echo 'flash gone: ', str_contains($r->body, 'class="error"') ? 'no' : 'yes', "\n";
show('login (header token)', Site::request('POST', '/login', ['email' => 'ann@example.com', 'password' => 'correct horse'], ['X-CSRF-TOKEN' => $csrf]), 'Location');
echo 'session id changed: ', Site::$cookies['phpn_session'] !== $sid ? 'yes' : 'no', "\n";
show('dashboard', Site::request('GET', '/dashboard'));
show('dashboard again (flash gone)', Site::request('GET', '/dashboard'));
show('login page while logged in', Site::request('GET', '/login', null, ['Accept' => 'text/html']), 'Location');
show('login page while logged in (json)', Site::request('GET', '/login'));
show('me by session', Site::request('GET', '/api/me'));
show('old session id', Site::request('GET', '/dashboard', null, ['Cookie' => "phpn_session=$sid"]));
$forged = substr(Site::$cookies['phpn_session'], 0, 41) . str_repeat('0', 64);
show('forged signature', Site::request('GET', '/dashboard', null, ['Cookie' => "phpn_session=$forged"]));
show('a token request ignores the session', Site::request('GET', '/dashboard', null, ['Authorization' => 'Bearer 1|nope']));
show('old csrf token after login', Site::request('POST', '/logout', ['_token' => $csrf]));
// login regenerated the session and its CSRF token: the new one is in the session data
$token2 = '';
foreach (db()->sql('SELECT payload FROM sessions') as $s) {
    $p = json_decode($s['payload'], true);
    if (($p['_auth_id'] ?? null) === 1) {
        $token2 = $p['_token'];
    }
}
show('logout', Site::request('POST', '/logout', ['_token' => $token2]), 'Location', 'Set-Cookie');
echo 'a new session after logout: ', isset(Site::$cookies['phpn_session']) && Site::$cookies['phpn_session'] !== $sid ? 'yes' : 'no', "\n";
show('dashboard after logout (page)', Site::request('GET', '/dashboard', null, ['Accept' => 'text/html']), 'Location');
show('dashboard after logout (json)', Site::request('GET', '/dashboard'));
echo 'sessions left: ', count(db()->sql('SELECT id FROM sessions WHERE user_id IS NOT NULL')), "\n";

// a plain session value; a guest without a session gets no cookie
Site::$cookies = [];
show('home (no session use)', Site::request('GET', '/'), 'Set-Cookie');
foreach ([1, 2, 3] as $i) {
    $r = Site::request('GET', '/counter');
}
show('counter', $r);
echo 'stored ids are hashed: ', count(db()->sql('SELECT id FROM sessions WHERE id = ?', [explode('.', Site::$cookies['phpn_session'])[0]])) === 0 ? 'yes' : 'no', "\n";
echo 'gc: ', Session::gc(), "\n";
echo 'destroy for user 1: ', Session::destroyForUser(1), "\n";

// the memory driver (one process)
Session::$driver = 'memory';
Site::$cookies = [];
foreach ([1, 2] as $i) {
    $r = Site::request('GET', '/counter');
}
show('counter (memory driver)', $r, 'Set-Cookie');
Session::$driver = 'database';

echo "== actingAs\n";
Site::$cookies = [];
\Phpn\Auth::$actingAs = User::find(2);
show('me (actingAs)', Site::request('GET', '/api/me'));
\Phpn\Auth::$actingAs = null;
show('me (guest)', Site::request('GET', '/api/me'));
