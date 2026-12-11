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
| Password reset | `Password::sendResetLink($email)`, `Password::reset($email, $token, $password)` |
| Signed URLs | `URL::signedRoute($path, $params, $minutes)`, `signed_url($path, $minutes)`, the `'signed'` middleware |
| E-mail verification | `EmailVerification::routes($server)`, `EmailVerification::send($user)`, the `'verified'` middleware |
| OAuth 2 login | `OAuth::redirect('github')`, `OAuth::login('github')` / `OAuth::callback('github')` (GitHub, Google, your own) |
| Two-factor (TOTP) | `TwoFactor::enable($user)` / `confirm()` / `verify()`, `auth()->twoFactorChallenge($code)`, the `'2fa'` middleware |
| Mail | `Mail::to($email)->subject(...)->text(...)->send()` — see [Mail](mail.md) |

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

- `PASSWORD_DEFAULT` = `PASSWORD_BCRYPT` = `'2y'`, cost 12 as in PHP 8.4+ (4–31).
- bcrypt uses only the first **72 bytes** of a password (as in PHP); limit input to `max:72`. A NUL byte is rejected.
- **Argon2 is not supported**: the runtime has no libsodium / libargon2. `password_hash($p, PASSWORD_ARGON2ID)` throws a
  `ValueError`, `password_verify()` returns false for `$argon2…` hashes (`password_get_info()` still describes them).
- `crypt()` supports the bcrypt formats only (`$2y$`, `$2a$`, `$2b$`); other salts return `"*0"`.
- Also available: `random_bytes()` / `random_int()` (the OS CSPRNG: `/dev/urandom`, `getentropy()` on the web,
  `arc4random` on Apple, `RtlGenRandom` on Windows), `bin2hex()`, `hash_hmac()` (md5, sha1, sha256, sha384, sha512),
  `hash_equals()`, and encryption → [Encryption and the application key](security.md).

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

**The signing key** is `APP_KEY` from the environment (`base64:…` from `phpn key:generate`, or a long random string).
Without it a key is generated once and stored in the table `phpn_secrets`, so all worker processes and restarts share
it. Set `APP_KEY` in production. Keys listed in `APP_PREVIOUS_KEYS` still verify cookies and signed URLs while you
rotate the key ([Encryption and the application key](security.md#key-rotation)). Other cookies:
`Cookie::attachSigned($res, 'name', $value)` / `Cookie::getSigned($req, 'name')` and `Cookie::attachEncrypted()` /
`getEncrypted()`.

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
| `signed` | the URL must carry a valid, unexpired signature ([Signed URLs](#signed-urls)): 403 |
| `verified` | the user's e-mail address is verified ([E-mail verification](#e-mail-verification)): 401 / 403 |
| `2fa` | users with two-factor on must have passed it ([Two-factor](#two-factor-authentication-totp)): 403 |
| `cors`, `log` | `Phpn\Web\Cors`, `Phpn\Web\Log` |

Your own names: `Middleware::alias('admin', fn (Request $r, callable $next) => auth()->user()?->is_admin ? $next($r) : abort(403))`
or `$server->alias('admin', EnsureAdmin::class)` for a middleware class (`phpn make:middleware`);
arguments after a colon are passed after `$next` (`'role:editor'` → `fn ($r, $next, $role)`). Middleware groups,
`routes/web.php` / `routes/api.php` and the order things run in: [Routing and middleware](routing.md#middleware).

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
`sessions`, `personal_access_tokens`, `rate_limits` (database store only), `phpn_secrets` (only without `APP_KEY`),
`password_reset_tokens` (`email`, `token` — SHA-256, `created_at`), `two_factor_auth` (`user_id`, `secret` — encrypted,
`recovery_codes` — SHA-256 hashes, `confirmed_at`, `last_step`, `created_at`), `oauth_identities` (`user_id`, `provider`,
`provider_user_id`, `email`, `created_at`). E-mail verification needs your `users` table to have a nullable integer
`email_verified_at` column.

## Password reset

```php
use Phpn\Password;

$server->post('/forgot-password', function (Request $r) {
    $status = Password::sendResetLink((string)$r->input('email'));
    return Response::json(['status' => $status], $status === Password::THROTTLED ? 429 : 200);
}, middleware: 'throttle:5,1,forgot');

$server->post('/reset-password', function (Request $r) {
    $status = Password::reset((string)$r->input('email'), (string)$r->input('token'), (string)$r->input('password'));
    return Response::json(['status' => $status], $status === Password::PASSWORD_RESET ? 200 : 422);
}, middleware: 'throttle:10,1,reset');
```

`sendResetLink()` mails a link `APP_URL/reset-password?token=…&email=…` (`Password::$resetPath`) to a registered
address. The page at that link posts the token, the e-mail and the new password to `reset()`.

| Status | Constant | When |
|---|---|---|
| `passwords.sent` | `RESET_LINK_SENT` | always for `sendResetLink()` — also for unknown addresses (no account enumeration) |
| `passwords.throttled` | `THROTTLED` | a link for this address was sent less than `Password::$throttle` (60) seconds ago; or `$maxAttempts` (5) wrong tokens in 15 minutes |
| `passwords.token` | `INVALID_TOKEN` | wrong, used, expired token — or no such user (the same answer) |
| `passwords.password` | `INVALID_PASSWORD` | shorter than `Password::$minLength` (8) or longer than 72 bytes |
| `passwords.reset` | `PASSWORD_RESET` | done: the password is changed, the token deleted |

- Tokens are 160-bit random, stored as SHA-256 in `password_reset_tokens` (one per address; a new link replaces the old
  one), compared with `hash_equals()`, valid `Password::$expires` (60) minutes and only once.
- After a reset every session of the user ends and their API tokens are deleted (`Password::$logoutEverywhere = false`
  keeps them).
- Your own e-mail: `Password::$sendUsing = fn (Model $user, string $token, string $url) => Mail::to($user->email)->…->send();`
- Lower level: `Password::createToken($user)`, `tokenExists($user, $token)`, `deleteToken($user)`, `deleteExpired()`.

## Signed URLs

Links that cannot be changed: HMAC-SHA256 with the application key over the path and every query parameter.

```php
use Phpn\URL;

$link = URL::signedRoute('/unsubscribe', ['list' => 'news', 'user' => 7]);    // never expires
$link = URL::signedRoute('/download/42', [], 30);                            // valid 30 minutes (adds ?expires=)
$link = signed_url('/invite?team=3', 60 * 24);                               // the helper (minutes)

$server->get('/unsubscribe', [ListController::class, 'unsubscribe'], middleware: 'signed');
URL::hasValidSignature($request);       // the same check in code; URL::check($r): null | 'invalid' | 'expired'
```

The result is absolute when `APP_URL` is set (`https://app.example.com/unsubscribe?list=news&user=7&signature=…`); the
host is not part of the signature. The middleware answers **403** `{"error": "Invalid signature"}` or
`{"error": "Link expired"}`. Changing `APP_KEY` invalidates every signed link.

## E-mail verification

```php
use Phpn\EmailVerification;

EmailVerification::routes($server);
//   GET  /email/verify/{id}/{hash}         the signed link from the e-mail (valid EmailVerification::$expires = 60 minutes)
//   POST /email/verification-notification  send the link again (logged in; throttle 6 per minute)

// after registration:
EmailVerification::send($user);

$server->get('/billing', [BillingController::class, 'show'], middleware: ['auth', 'verified']);
```

The link is a [signed URL](#signed-urls) with the user id and a SHA-1 of the e-mail address (it stops working when the
address changes). Opening it sets `users.email_verified_at` (an integer, Unix time) and answers
`{"status": "verified"}` (or `"already-verified"`); browser pages are redirected to `EmailVerification::$redirectTo`
(`?verified=1`) when set. The link works without being logged in (e.g. opened on a phone), but not while logged in as
another user. `verified` answers **403** `{"error": "Your email address is not verified"}` (or redirects browser pages
to `EmailVerification::$notice`).

`EmailVerification::verified($user)`, `markVerified($user)`, `url($user)`, `verify($request)` are the building blocks;
`EmailVerification::$sendUsing = fn (Model $user, string $url) => …` replaces the e-mail.

## OAuth 2 login

"Sign in with GitHub / Google": the authorization code flow with **PKCE** (S256) and a **state** parameter, both kept in
the session. The `OAuth` class is linked when the program uses `Phpn\OAuth` (it brings the `http()` client).

```php
use Phpn\OAuth;

$server->get('/auth/{provider}', fn (Request $r) => OAuth::redirect($r->params['provider']));
$server->get('/auth/{provider}/callback', [SocialController::class, 'callback']);

class SocialController
{
    public function callback(Request $r, string $provider): Response
    {
        OAuth::login($provider, $r);    // the local user, logged in (or waiting for the 2FA code)
        return Response::redirect('/');
    }
}
```

Credentials come from the environment: `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`, `GITHUB_REDIRECT_URI` (default
`/auth/github/callback`, made absolute with `APP_URL`; register exactly that URL with the provider), the same with
`GOOGLE_`. Or in code: `OAuth::register('github', new GitHubProvider($id, $secret, '/auth/github/callback'))`.

| Call | Meaning |
|---|---|
| `OAuth::redirect($name)` | 302 to the provider (`OAuth::authorizationUrl($name)` — just the URL) |
| `OAuth::callback($name, $r = null)` | checks the state (once, `OAuth::$lifetime` = 10 minutes), exchanges the code with the PKCE verifier, returns an `OAuthUser` (`provider`, `id`, `name`, `email`, `emailVerified`, `avatar`, `token`, `raw`) |
| `OAuth::login($name, $r = null)` | `callback()` + `findOrCreateUser()` + session login (`loginOrChallenge()`: users with 2FA get the code step) |
| `OAuth::findOrCreateUser($oauthUser)` | the linked user; else the logged-in user (adds a login method); else the user with the same e-mail **if the provider verified it**; else a new user (random password, `email_verified_at` set when verified) |
| `OAuth::identities($user)`, `OAuth::unlink($user, 'github')` | linked providers |

An e-mail that belongs to an account but is not verified by the provider is never linked automatically:
**409** "An account with this e-mail already exists" (log in with the password, then start the OAuth login to link).
Errors (cancelled login, bad state, refused code) throw `HttpError` 400 / 401 — JSON errors unless you catch them.

Other providers: `new OAuthProvider(name: 'gitlab', authorizeUrl: '…/oauth/authorize', tokenUrl: '…/oauth/token',
userUrl: '…/api/v4/user', scopes: ['read_user'], mapUser: fn (array $d) => ['id' => $d['id'], 'name' => $d['name'],
'email' => $d['email'], 'email_verified' => true])`, then `OAuth::register('gitlab', $provider)`.

**Tests without the network**: `OAuth::fake($server)` sends every provider request to an in-process `Phpn\Http\Server`
(a fake provider with `/login/oauth/access_token`, `/user` … routes), or `OAuth::fake(fn ($method, $url, $headers, $body) => [200, [], '{…}'])`;
`OAuth::fake(null)` turns it off. See `tests/cases/58_auth_extra/test.php`.

## Two-factor authentication (TOTP)

Time-based one-time codes (RFC 6238, the 6-digit codes of Google Authenticator, Aegis, 1Password …).

```php
use Phpn\TwoFactor;

// 1. setup (logged in): show the QR code of $setup['uri'] and the recovery codes once
$setup = TwoFactor::enable(auth()->user());     // ['secret' => 'JBSW…', 'uri' => 'otpauth://totp/…', 'recovery_codes' => [...8]]
// 2. the user types a code from the app: 2FA is on from now
TwoFactor::confirm(auth()->user(), $code);      // false — wrong code (stays off)

TwoFactor::enabled($user);  TwoFactor::disable($user);  TwoFactor::regenerateRecoveryCodes($user);  TwoFactor::remainingRecoveryCodes($user);
```

**Session login**: `auth()->attempt()` returns false for a user with 2FA on even when the password is right; instead the
session holds a pending login (`auth()->twoFactorPending()` returns the user, valid `TwoFactor::$challengeMinutes` = 5).
The login page then asks for the code:

```php
public function login(Request $r): Response
{
    if (auth()->attempt($r->input('email'), $r->input('password'))) {
        return Response::redirect('/');
    }
    return Response::redirect(auth()->twoFactorPending() ? '/two-factor' : '/login?error=1');
}

public function challenge(Request $r): Response
{
    return auth()->twoFactorChallenge((string)$r->input('code'))   // a TOTP code or a recovery code
        ? Response::redirect('/') : Response::redirect('/two-factor?error=1');
}
```

`auth()->loginOrChallenge($user)` does the same for other login paths (OAuth uses it); `auth()->login($user)` always
logs in directly.

**API tokens**: `auth()->verify()` only checks the password. For a user with 2FA, ask for the code and give the token
the ability `TwoFactor::VERIFIED` (`'2fa'`) after `TwoFactor::verify($user, $code)`:

```php
$abilities = ['*'];
if (TwoFactor::enabled($user)) {
    if ($r->input('code') === null) {
        return ['two_factor' => true];               // the app asks for the code and sends the login again with it
    }
    if (!TwoFactor::verify($user, (string)$r->input('code'))) {
        abort(422, 'Invalid code');
    }
    $abilities[] = TwoFactor::VERIFIED;
}
return ['token' => auth()->createToken($user, 'phone', $abilities)];
```

The `2fa` middleware lets through: users without 2FA, session logins (they passed the challenge), and tokens whose
abilities **literally** list `'2fa'` (`'*'` is not enough — so tokens made before 2FA was turned on stop working on
those routes: **403** `{"error": "Two-factor authentication required", "two_factor": true}`). Put it next to `auth`
on routes that need it (or on every route of an app that offers 2FA).

Details:

- Secrets are 160-bit, base32; stored encrypted with the application key (`Phpn\Crypt`: XChaCha20-Poly1305, bound to
  the column → [Encryption](security.md)). Secrets of the earlier `v1.` format still decrypt. Changing `APP_KEY`
  without keeping the old one in `APP_PREVIOUS_KEYS` makes stored secrets unreadable (users must set 2FA up again).
- Codes are checked for the current 30-second step ±`TwoFactor::$window` (1) with `hash_equals()`; each step works
  **once** (`last_step` — a code seen by someone else cannot be replayed, also not for `confirm()`).
- 8 recovery codes (`a1b2c-d3e4f`), stored as SHA-256, each usable once.
- Wrong codes: `TwoFactor::$maxAttempts` (5) per user per minute, then every code fails until the minute is over.
- `Phpn\Totp` is the plain algorithm: `Totp::secret()`, `Totp::uri($secret, $account, $issuer)`, `Totp::code($secret, $time)`,
  `Totp::verify($secret, $code, $window, $time, $afterStep)`, `Totp::hotp($key, $counter)`, `Totp::base32Encode()` /
  `base32Decode()` (checked against the RFC 6238 and RFC 4226 test vectors, SHA-1 and SHA-256).
- The issuer shown in apps is `TwoFactor::$issuer`, else `APP_NAME`.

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
- **APP_KEY**: set it in production (`phpn key:generate --show`); changing it logs every session out unless the old key
  stays in `APP_PREVIOUS_KEYS` for a while ([key rotation](security.md#key-rotation)).
- **Passwords**: bcrypt cost 12 (the default) takes ~200 ms per hash — throttle login and register routes (`throttle:10,1,login`).
  Unknown emails take as long as wrong passwords (a dummy hash is verified), so response times do not reveal accounts.
- **Tokens** are stored hashed and compared in constant time; `logout()` deletes the token used; give tokens
  `$expiresInMinutes` and narrow `$abilities` where possible. On devices keep them in the app's private data directory.
- **Sessions**: ids are random (160 bit), signed, stored hashed, regenerated on login and logout; cookies are `HttpOnly`
  and `SameSite=Lax`. Use the `csrf` middleware for every form that changes data.
- **Output**: templates escape `{$x}` by default; `nofilter` / `|raw` only for trusted HTML.
- **Responses**: list secret columns in the model's `HIDDEN` (`password`); return 404 for other users' rows
  (see `TaskController::own()` in `examples/tasks`), so ids of foreign records are not revealed.
- **Password reset** answers the same for known and unknown addresses; sending the e-mail takes longer than not sending
  it, so a very careful app sends it from a background job. Reset links are single-use and short-lived; a reset logs
  the user out everywhere.
- **Signed URLs and e-mail verification** depend on `APP_KEY`; keep links short-lived (`$expires`) when they grant access.
- **OAuth**: the state (CSRF for the callback) and the PKCE verifier are random per login, kept in the session and
  usable once; accounts are linked by e-mail only when the provider marks the address verified. Keep the client secret
  in the environment.
- **Two-factor**: secrets are encrypted at rest, codes are single-use and throttled, recovery codes are hashed. TOTP
  does not protect against real-time phishing; WebAuthn / passkeys are not included.
- Not included: "remember me" cookies, WebAuthn / passkeys, SMS codes.
