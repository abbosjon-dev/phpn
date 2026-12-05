# Authentication and security

Building blocks for `server.php` (`lib/Auth.php`, `lib/password.php`): password hashing, users, cookie sessions,
API tokens, CSRF protection, middleware and rate limiting. Everything is linked automatically when the program uses
`Phpn\Server` / models; nothing to install.

| Piece | API |
|---|---|
| Passwords | `password_hash()`, `password_verify()`, `password_needs_rehash()` — bcrypt, compatible with PHP |
| Users | `auth()->attempt($email, $password)`, `auth()->user()`, `auth()->id()`, `auth()->check()`, `auth()->logout()` |
| API tokens | `auth()->createToken($user)` → `"<id>\|<secret>"`; clients send `Authorization: Bearer <token>` |
| Sessions | `session()->put('k', $v)`, `session('k')`, `session()->flash()`, `session()->regenerate()` |
| CSRF | `{csrf}` in a form + the `'csrf'` middleware |
| Middleware | `'auth'`, `'auth:token'`, `'auth:session'`, `'guest'`, `'csrf'`, `'throttle:60,1'`, `'ability:x'`, `'cors'`, `'log'` |
| Rate limits | `'throttle:max,minutes'`, `RateLimiter::hit()` / `tooManyAttempts()` |

The complete example is `examples/tasks`: `/api/register`, `/api/login` (tokens for the app), `/login` (a session
login with CSRF for the web page), tasks private to each user, and an app Login page that keeps the token on the device.

## Quick start

A `User` model with `email` and `password` (a hash) columns — `App\Models\User` is the default (`Auth::$model`):

```php
<?php
// database/migrations/2026_01_01_000001_create_users_table.php
class CreateUsersTable extends Migration
{
    public function up(Db $db): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->timestamps();
        });
    }
}
```

```php
<?php
// app/Models/User.php
namespace App\Models;

use Phpn\Model;

class User extends Model
{
    const FILLABLE = ['name', 'email', 'password'];
    const HIDDEN = ['password'];          // never in JSON responses

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;
}
```

```php
<?php
// server.php
$server = new Server(db: 'app.db');

$server->group('/api', function (Server $s) {
    $s->post('/register', [AuthController::class, 'register']);
    $s->post('/login', [AuthController::class, 'login']);
}, middleware: ['throttle:10,1,login']);

$server->group('/api', function (Server $s) {
    $s->get('/me', [AuthController::class, 'me']);
    $s->post('/logout', [AuthController::class, 'logout']);
    $s->get('/notes', [NoteController::class, 'index']);
}, middleware: ['auth']);

$server->run();
```

```php
<?php
// app/Controllers/AuthController.php
class AuthController
{
    public function register(Request $r): Response
    {
        $data = $r->validate(name: 'required|max:100', email: 'required|email', password: 'required|min:8|max:72');
        if (User::where('email', $data['email'])->exists()) {
            abort(422, 'This email is already registered');
        }
        $user = User::create(['name' => $data['name'], 'email' => $data['email'],
            'password' => password_hash($data['password'], PASSWORD_DEFAULT)]);
        return Response::json(['user' => $user, 'token' => auth()->createToken($user, 'phone')], 201);
    }

    public function login(Request $r): Response
    {
        $data = $r->validate(email: 'required|email', password: 'required');
        $user = auth()->verify($data['email'], $data['password']) ?? abort(401, 'Wrong email or password');
        return Response::json(['user' => $user, 'token' => auth()->createToken($user, 'phone')]);
    }

    public function me(): array
    {
        return ['user' => auth()->user()];
    }

    public function logout(): bool
    {
        auth()->logout();   // a token request deletes its token; a session request ends the session
        return true;
    }
}
```

```bash
curl -X POST localhost:8080/api/login -d '{"email":"ann@example.com","password":"correct horse"}'
# {"user":{"id":1,"name":"Ann","email":"ann@example.com"},"token":"1|3f0c…"}
curl localhost:8080/api/me -H 'Authorization: Bearer 1|3f0c…'
```

## Passwords

`password_hash()`, `password_verify()`, `password_needs_rehash()`, `password_get_info()` and `password_algos()` work as
in PHP and produce the same `$2y$` bcrypt hashes: a hash made by PHP verifies in phpn and the other way round
(bcrypt is the vendored public-domain `crypt_blowfish`, `runtime/third_party/crypt_blowfish.h`).

```php
$hash = password_hash($password, PASSWORD_DEFAULT);            // $2y$10$…, 60 characters
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
password_verify($password, $hash);                             // constant-time comparison
password_needs_rehash($hash, PASSWORD_DEFAULT);                // after a cost change
```

- `PASSWORD_DEFAULT` = `PASSWORD_BCRYPT` = `'2y'`, cost 10 (4–31).
- bcrypt uses only the first **72 bytes** of a password (as in PHP); limit input to `max:72`. A NUL byte is rejected.
- **Argon2 is not supported**: the runtime has no libsodium / libargon2. `password_hash($p, PASSWORD_ARGON2ID)` throws a
  `ValueError`, `password_verify()` returns false for `$argon2…` hashes (`password_get_info()` still describes them).
- `crypt()` supports the bcrypt formats only (`$2y$`, `$2a$`, `$2b$`); other salts return `"*0"`.
- Also available: `random_bytes()` / `random_int()` (the OS CSPRNG: `/dev/urandom`, `getentropy()` on the web,
  `arc4random` on Apple, `RtlGenRandom` on Windows), `bin2hex()`, `hash_hmac()` (md5, sha1, sha256), `hash_equals()`.

`auth()->verify()` / `attempt()` re-hash a password on login when `password_needs_rehash()` says so.

## The current user: `auth()`

A request is authenticated by, in order:

1. `Authorization: Bearer <token>` — a personal access token (a request with this header never uses the session);
2. the session cookie — after `auth()->login()` / `attempt()`.

| Method | Meaning |
|---|---|
| `auth()->user()` | the `User` model, or null (a guest) |
| `auth()->id()` / `check()` / `guest()` | the user's id / logged in / not logged in |
| `auth()->via()` | `'token'`, `'session'`, `'login'` (logged in during this request), `'test'` or null |
| `auth()->verify($email, $password)` | the user with these credentials, or null; does not log in |
| `auth()->attempt($email, $password)` | `verify()` + `login()` (session); false on wrong credentials |
| `auth()->login($user)` / `loginUsingId($id)` | log in to the session (the session id is regenerated) |
| `auth()->setUser($user)` | the user for this request only |
| `auth()->logout()` | delete the token that made the request; end the session (new id, data cleared) |
| `auth()->createToken($user, $name = 'api', $abilities = ['*'], $expiresInMinutes = null)` | a new API token (plain text, shown once) |
| `auth()->currentToken()` | the token row of a Bearer request (`id`, `name`, `abilities`, `last_used_at`, `expires_at` …) |
| `auth()->can('notes.write')` | session users: always; tokens: when the ability is listed (`'*'` — all) |
| `auth()->tokens($user)` / `revokeTokens($user)` | list (without hashes) / delete all tokens of a user |

Settings (static, e.g. at the top of `server.php`):

| Setting | Default | Meaning |
|---|---|---|
| `Auth::$model` | `'App\Models\User'` | the user model |
| `Auth::$username` / `Auth::$password` | `'email'` / `'password'` | the login column / the password-hash column |
| `Auth::$redirectTo` | null | `'auth'` sends browser pages (Accept: text/html) here instead of a 401 |
| `Auth::$home` | `'/'` | `'guest'` sends logged-in browser pages here |

## API tokens

`auth()->createToken($user, 'phone', ['notes.read'])` returns `"<id>|<40 hex>"`. The table `personal_access_tokens`
keeps only the **SHA-256** of the secret part (a database leak does not reveal usable tokens); a lookup compares with
`hash_equals()`. Columns: `id`, `tokenable_type` (the model class), `tokenable_id`, `name`, `token`, `abilities` (JSON),
`last_used_at` (written at most once a minute), `expires_at`, `created_at`. `Phpn\PersonalAccessToken::issue()` /
`find()` / `revoke()` / `forUser()` / `deleteForUser()` are the low-level calls.

Clients send `Authorization: Bearer <token>`. In a phpn app: `http($server)->withToken($token)` — `http()` keeps one
client per address, so every later `http($server)` request (and a `Phpn\Sync` client for that address) sends it.
Keep the token in the app's data directory (the working directory: the Android/iOS sandbox, IndexedDB on the web);
see `examples/tasks/app/Stores/AuthStore.php`.

## Sessions: `session()`

Cookie sessions for browser pages. The cookie `phpn_session` holds a random 160-bit id and its HMAC-SHA256 signature;
the data (JSON) is stored on the server, in the table `sessions` of the default database (`id` = SHA-256 of the session
id, `user_id`, `payload`, `last_activity`). A session starts on first use; after the response it is saved and the
cookie is sent (`HttpOnly; SameSite=Lax; Path=/`, plus `Secure` on HTTPS). A request that never touches the session
gets no cookie.

| Method | Meaning |
|---|---|
| `session('key', $default)` / `session()->get(...)` | a value |
| `session()->put('key', $value)` / `put([...])` | set (values must be JSON-encodable) |
| `has()`, `forget('a', 'b')`, `pull('key')`, `all()` | |
| `session()->flash('status', 'Saved')` | a value for this request and the next one (messages after a redirect) |
| `session()->reflash()` | keep the flashed values one more request |
| `session()->regenerate()` | new id, same data (done by `login()`: prevents session fixation) |
| `session()->invalidate()` | clear the data, new id (done by `logout()`) |
| `session()->token()` / `csrf_token()` | the CSRF token |
| `Session::gc()` / `Session::destroyForUser($id)` | delete expired sessions / all sessions of a user |

| Setting | Default | |
|---|---|---|
| `Session::$lifetime` | 120 | idle minutes |
| `Session::$driver` | `'database'` | or `'memory'` (one process: tests, `workers: 1`) |
| `Session::$cookie`, `$path`, `$sameSite` | `phpn_session`, `/`, `Lax` | |
| `Session::$secure` | null | null — `Secure` only on HTTPS requests (see `Security::$trustProxies`) |

**The signing key** is `APP_KEY` from the environment (a long random string, or `base64:…`). Without it a key is
generated once and stored in the table `phpn_secrets`, so all worker processes and restarts share it. Set `APP_KEY`
in production.

## CSRF

Pages that change data through HTML forms with a session cookie need a CSRF token:

```smarty
<form method="post" action="/login">
  {csrf}                              {* = <input type="hidden" name="_token" value="…"> (csrf_field()) *}
  …
</form>
```

```php
$server->group('', function (Server $s) {
    $s->get('/login', [PageController::class, 'loginForm'], middleware: 'guest');
    $s->post('/login', [PageController::class, 'login'], middleware: ['guest', 'throttle:10,1,login']);
    $s->post('/logout', [PageController::class, 'logout']);
}, middleware: ['csrf']);
```

The `'csrf'` middleware checks `POST`/`PUT`/`PATCH`/`DELETE` requests: the `_token` field or the `X-CSRF-TOKEN` /
`X-XSRF-TOKEN` header must equal the session's token (constant-time), otherwise **419** `{"error": "CSRF token mismatch"}`.
Requests with an `Authorization` header are not checked (browsers never add that header by themselves, so token
APIs are not exposed to CSRF). `Csrf::$except = ['/webhooks/*']` skips paths.

## Middleware

Global — `$server->middleware(...)`; per group — `group(..., middleware: [...])`; per route — the `middleware:`
parameter of `get()` / `post()` / `put()` / `patch()` / `delete()` / `route()`. A string, a list, classes with a
static `handle(Request $r, callable $next)`, or closures. They run in order: global, group, route.

| Name | Meaning |
|---|---|
| `auth` | logged in (token or session), else **401** `{"error": "Unauthenticated"}` + `WWW-Authenticate: Bearer` (or a redirect to `Auth::$redirectTo` for browser pages) |
| `auth:token` / `auth:session` | only that way of logging in |
| `guest` | only for guests (login/register pages): logged-in users are redirected to `Auth::$home` (pages) or get 403 |
| `csrf` | see [CSRF](#csrf) |
| `throttle:60,1` | at most 60 requests per 1 minute per user (logged in) or IP; **429** + `Retry-After` |
| `throttle:5,1,login` | a separate named counter (routes sharing a name share the counter) |
| `ability:notes.write` | the token must have these abilities (comma-separated): 401 / 403 |
| `cors`, `log` | `Phpn\Web\Cors`, `Phpn\Web\Log` |

Your own names: `Middleware::alias('admin', fn (Request $r, callable $next) => auth()->user()?->is_admin ? $next($r) : abort(403))`;
arguments after a colon are passed after `$next` (`'role:editor'` → `fn ($r, $next, $role)`).

## Rate limiting

`throttle` answers with `X-RateLimit-Limit` / `X-RateLimit-Remaining`, and when the limit is reached with **429**
`{"error": "Too many requests"}`, `Retry-After` (seconds) and `X-RateLimit-Reset`. Every request counts, failed
ones too (a wrong password still uses an attempt). Fixed windows; the key is the user id or the client IP.

```php
use Phpn\RateLimiter;

$key = 'reset-password:' . $email;
if (RateLimiter::tooManyAttempts($key, 3)) {
    abort(429, 'Try again in ' . RateLimiter::availableIn($key) . ' s');
}
RateLimiter::hit($key, 3600);           // window: one hour
RateLimiter::attempts($key); RateLimiter::remaining($key, 3); RateLimiter::clear($key); RateLimiter::flush();
```

`RateLimiter::$store = 'memory'` (default) counts in the process; with `new Server(workers: 4)` every worker counts
separately — use `'database'` (table `rate_limits`) to share the counters.

## Tables

Created on first use when missing (the same columns may also come from your migrations):
`sessions`, `personal_access_tokens`, `rate_limits` (database store only), `phpn_secrets` (only without `APP_KEY`).

## Testing

`phpn test` server tests keep cookies between requests like a browser (`Site::$cookies`), so a session login works
across `get()` / `post()` calls:

```php
test('my notes', function () {
    actingAs(User::find(1));                 // every following request is made as this user
    expect(get('/api/notes'))->toHaveStatus(200);
    actingAs(null);
    expect(get('/api/notes'))->toHaveStatus(401);
});

test('token login', function () {
    $token = json_decode(post('/api/login', ['email' => 'ann@example.com', 'password' => 'secret12'])->body, true)['token'];
    expect(get('/api/me', ['Authorization' => "Bearer $token"]))->toHaveStatus(200);
    clearCookies();                          // forget the session cookie
});
```

## Security notes

- **HTTPS**: tokens and session cookies are bearer credentials; serve over TLS (a reverse proxy in front of phpn).
  Behind your own proxy set `Security::$trustProxies = true` so `X-Forwarded-Proto` marks cookies `Secure` and
  `X-Forwarded-For` gives the client IP for `throttle`. Never enable it without a proxy that overwrites those headers.
- **APP_KEY**: set it in production (`openssl rand -hex 32`); changing it logs every session out.
- **Passwords**: bcrypt cost 10 takes ~50 ms per hash — throttle login and register routes (`throttle:10,1,login`).
  Unknown emails take as long as wrong passwords (a dummy hash is verified), so response times do not reveal accounts.
- **Tokens** are stored hashed and compared in constant time; `logout()` deletes the token used; give tokens
  `$expiresInMinutes` and narrow `$abilities` where possible. On devices keep them in the app's private data directory.
- **Sessions**: ids are random (160 bit), signed, stored hashed, regenerated on login and logout; cookies are `HttpOnly`
  and `SameSite=Lax`. Use the `csrf` middleware for every form that changes data.
- **Output**: templates escape `{$x}` by default; `nofilter` / `|raw` only for trusted HTML.
- **Responses**: list secret columns in the model's `HIDDEN` (`password`); return 404 for other users' rows
  (see `TaskController::own()` in `examples/tasks`), so ids of foreign records are not revealed.
- Not included: password reset e-mails, e-mail verification, OAuth / social login, two-factor authentication.
