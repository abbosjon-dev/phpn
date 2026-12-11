<?php
// phpn: authentication and security building blocks for servers (Phpn\Server).
//
//   session()->put('cart', [1, 2]);  session('cart');  session()->flash('status', 'Saved');   — cookie sessions
//   auth()->attempt($email, $password);  auth()->user();  auth()->id();  auth()->logout();    — users (App\Models\User)
//   $token = auth()->createToken($user, 'phone');   Authorization: Bearer <token>                — API tokens
//   $server->get('/me', [MeController::class, 'show'], middleware: ['auth', 'throttle:60,1']);   — middleware
//   <form method="post">{csrf}...</form>  +  $server->middleware('csrf')                       — CSRF
//   password reset, signed URLs, e-mail verification, two-factor: lib/AuthExtra.php; e-mail: lib/Mail.php
//   encryption, signed cookies, APP_KEY rotation: lib/Crypt.php (Crypt, Encrypter, AppKey); Cookie::attachSigned()
//
// Storage: the default database (db()). Tables are created on first use when missing:
//   sessions (id, user_id, payload, last_activity), personal_access_tokens (...), rate_limits (...), phpn_secrets (...).
// Docs: docs/server/auth.md

namespace Phpn;

use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Web\Site;

/** the request being handled (set by Phpn\Server::handle()) */
final class RequestContext
{
    public static ?Request $request = null;

    /** a new request: session, auth and CSRF state start empty */
    public static function begin(Request $r): void
    {
        self::$request = $r;
        Session::reset();
        Auth::reset();
    }

    /** the client address (no port); X-Forwarded-For only when Security::$trustProxies is true */
    public static function ip(?Request $r = null): string
    {
        $r ??= self::$request;
        if ($r === null) {
            return '';
        }
        if (Security::$trustProxies && ($f = $r->header('x-forwarded-for')) !== null && $f !== '') {
            return trim(explode(',', $f)[0]);
        }
        $a = $r->remote;
        if (str_starts_with($a, '[')) {
            return substr($a, 1, (int)strpos($a, ']') - 1); // [::1]:port
        }
        return substr_count($a, ':') === 1 ? substr($a, 0, (int)strpos($a, ':')) : $a;
    }

    /** whether the request came over HTTPS (directly or, with Security::$trustProxies, through a proxy) */
    public static function secure(?Request $r = null): bool
    {
        $r ??= self::$request;
        return $r !== null && Security::$trustProxies && strtolower((string)$r->header('x-forwarded-proto', '')) === 'https';
    }

    /** a browser page request (Accept: text/html, no Authorization header) — redirects instead of JSON errors */
    public static function wantsHtml(?Request $r = null): bool
    {
        $r ??= self::$request;
        return $r !== null && $r->header('authorization') === null && str_contains((string)$r->header('accept', ''), 'text/html');
    }
}

/** secrets: the application key (APP_KEY) used to sign session cookies; APP_PREVIOUS_KEYS are still accepted */
final class Security
{
    /** trust X-Forwarded-For / X-Forwarded-Proto (only behind your own reverse proxy) */
    public static bool $trustProxies = false;
    private static string $key = '';

    /**
     * the key: APP_KEY from the environment (a long random string; "base64:..." is decoded), otherwise one generated
     * once and kept in the database (table phpn_secrets) so every worker process and restart shares it
     */
    public static function key(): string
    {
        if (self::$key !== '') {
            return self::$key;
        }
        $env = trim((string)getenv('APP_KEY'));
        if ($env !== '') {
            return self::$key = AppKey::decode($env);
        }
        $db = \db();
        if (!Schema::hasTable('phpn_secrets')) {
            Schema::create('phpn_secrets', function (Blueprint $t) {
                $t->string('name', 64)->primary();
                $t->string('value', 255);
            });
        }
        $row = $db->sql('SELECT "value" FROM "phpn_secrets" WHERE "name" = ?', ['app_key'])[0] ?? null;
        if ($row === null) {
            $db->sql('INSERT INTO "phpn_secrets" ("name", "value") VALUES (?, ?)', ['app_key', bin2hex(random_bytes(32))]);
            $row = $db->sql('SELECT "value" FROM "phpn_secrets" WHERE "name" = ?', ['app_key'])[0];
        }
        return self::$key = (string)hex2bin((string)$row['value']);
    }

    /** sets the key (e.g. in tests); '' — read it again from APP_KEY / the database */
    public static function setKey(string $key): void
    {
        self::$key = $key;
    }

    /** HMAC-SHA256 of $data with the application key (hex) */
    public static function sign(string $data): string
    {
        return hash_hmac('sha256', $data, self::key());
    }

    /** whether $signature is sign($data) with APP_KEY or one of APP_PREVIOUS_KEYS (sessions survive a key rotation) */
    public static function verify(string $data, string $signature): bool
    {
        $ok = false;
        foreach (self::keys() as $key) {
            $ok = $ok || hash_equals(hash_hmac('sha256', $data, $key), $signature);
        }
        return $ok;
    }

    /** @return list<string> the raw keys: the current one, then APP_PREVIOUS_KEYS (newest first) */
    public static function keys(): array
    {
        return array_merge([self::key()], array_map(fn (string $k) => AppKey::decode($k), AppKey::previous()));
    }

    /** a random string of $bytes * 2 hex characters */
    public static function randomHex(int $bytes = 20): string
    {
        return bin2hex(random_bytes($bytes));
    }
}

/**
 * Cookie session: the cookie holds a random id plus its HMAC signature; the data lives on the server
 * (table "sessions" in the default database, or memory with Session::$driver = 'memory').
 * Started on first use (session()); saved and the cookie set after the response.
 */
final class Session
{
    /** cookie name */
    public static string $cookie = 'phpn_session';
    /** idle lifetime in minutes */
    public static int $lifetime = 120;
    /** 'database' (default; shared by worker processes) or 'memory' (this process only — tests, one worker) */
    public static string $driver = 'database';
    public static string $table = 'sessions';
    /** null — Secure only on HTTPS requests (see Security::$trustProxies); true / false — always / never */
    public static ?bool $secure = null;
    public static string $sameSite = 'Lax';
    public static string $path = '/';

    /** @var array<string, array{0: string, 1: int, 2: ?int}> memory driver: hash -> [payload, last activity, user id] */
    private static array $memory = [];
    private static ?Session $current = null;
    private static bool $tableReady = false;

    private string $id = '';
    private array $data = [];
    private bool $isNew = true;
    private bool $dirty = false;
    private bool $invalidated = false;
    /** an old id to delete on save (regenerate()) */
    private string $oldId = '';
    /** @var list<string> keys flashed by the previous request (removed after this one) */
    private array $flashOld = [];
    /** @var list<string> keys flashed by this request */
    private array $flashNew = [];

    /** the session of the current request (started on first call) */
    public static function current(): Session
    {
        if (self::$current === null) {
            self::$current = new Session();
            self::$current->start();
        }
        return self::$current;
    }

    /** whether the current request has used its session */
    public static function started(): bool
    {
        return self::$current !== null;
    }

    /** @internal a new request */
    public static function reset(): void
    {
        self::$current = null;
    }

    private function start(): void
    {
        $r = RequestContext::$request;
        $raw = $r === null ? null : (Cookie::parse((string)$r->header('cookie', ''))[self::$cookie] ?? null);
        if ($raw !== null && preg_match('/^([0-9a-f]{40})\.([0-9a-f]{64})$/', $raw, $m) && Security::verify($m[1], $m[2])) {
            $row = self::readRow(hash('sha256', $m[1]));
            if ($row !== null && $row[1] >= time() - self::$lifetime * 60) {
                $this->id = $m[1];
                $this->data = is_array($d = json_decode($row[0], true)) ? $d : [];
                $this->isNew = false;
            }
        }
        if ($this->id === '') {
            $this->id = Security::randomHex(20);
        }
        $this->flashOld = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        return isset($this->data[$key]);
    }

    /** put('cart', [1, 2]) or put(['a' => 1, 'b' => 2]); values must be JSON-encodable */
    public function put(string|array $key, mixed $value = null): static
    {
        foreach (is_array($key) ? $key : [$key => $value] as $k => $v) {
            $this->data[(string)$k] = $v;
        }
        $this->dirty = true;
        return $this;
    }

    public function forget(string ...$keys): static
    {
        foreach ($keys as $k) {
            unset($this->data[$k]);
        }
        $this->dirty = true;
        return $this;
    }

    /** get and forget */
    public function pull(string $key, mixed $default = null): mixed
    {
        $v = $this->get($key, $default);
        $this->forget($key);
        return $v;
    }

    /** all values (without internal keys starting with "_") */
    public function all(): array
    {
        return array_filter($this->data, fn ($k) => !str_starts_with((string)$k, '_'), ARRAY_FILTER_USE_KEY);
    }

    /** a value for this request and the next one only (e.g. a status message after a redirect) */
    public function flash(string $key, mixed $value): static
    {
        $this->put($key, $value);
        $this->flashNew[] = $key;
        return $this;
    }

    /** keep this request's flashed values for one more request */
    public function reflash(): static
    {
        $this->flashNew = array_values(array_unique(array_merge($this->flashNew, $this->flashOld)));
        $this->flashOld = [];
        $this->dirty = true;
        return $this;
    }

    /** new id, same data (call after login — prevents session fixation); the old id stops working */
    public function regenerate(): static
    {
        if (!$this->isNew) {
            $this->oldId = $this->id;
        }
        $this->id = Security::randomHex(20);
        $this->isNew = true;
        $this->dirty = true;
        $this->data['_token'] = Security::randomHex(20); // a new CSRF token too
        return $this;
    }

    /** remove all data, new id (logout) */
    public function invalidate(): static
    {
        $this->data = [];
        $this->flashOld = $this->flashNew = [];
        $this->invalidated = true;
        return $this->regenerate();
    }

    /** the CSRF token of this session (created on first use) */
    public function token(): string
    {
        if (!isset($this->data['_token']) || !is_string($this->data['_token'])) {
            $this->put('_token', Security::randomHex(20));
        }
        return $this->data['_token'];
    }

    /** @internal saves the session and adds its cookie to the response */
    public static function finish(Response $res): Response
    {
        $s = self::$current;
        if ($s === null) {
            return $res;
        }
        if ($s->oldId !== '') {
            self::destroyRow(hash('sha256', $s->oldId));
        }
        foreach ($s->flashOld as $k) {
            if (!in_array($k, $s->flashNew, true)) {
                unset($s->data[$k]);
            }
        }
        $empty = $s->data === [] && $s->flashNew === [];
        if ($empty && ($s->isNew || $s->invalidated)) {
            if (!$s->isNew || $s->invalidated) {
                self::destroyRow(hash('sha256', $s->id));
            }
            if ($s->invalidated || $s->oldId !== '') {
                Cookie::attach($res, self::$cookie, '', -1, self::cookieOptions());
            }
            return $res;
        }
        $data = $s->data;
        if ($s->flashNew) {
            $data['_flash'] = $s->flashNew;
        }
        $uid = $data['_auth_id'] ?? null;
        self::writeRow(hash('sha256', $s->id), (string)json_encode($data, JSON_UNESCAPED_UNICODE), is_int($uid) ? $uid : null);
        Cookie::attach($res, self::$cookie, $s->id . '.' . Security::sign($s->id), self::$lifetime * 60, self::cookieOptions());
        return $res;
    }

    private static function cookieOptions(): array
    {
        return ['path' => self::$path, 'secure' => self::$secure ?? RequestContext::secure(), 'httponly' => true, 'samesite' => self::$sameSite];
    }

    /** @return ?array{0: string, 1: int} [payload, last activity] */
    private static function readRow(string $hash): ?array
    {
        if (self::$driver === 'memory') {
            $m = self::$memory[$hash] ?? null;
            return $m === null ? null : [$m[0], $m[1]];
        }
        self::table();
        $row = \db()->sql('SELECT "payload", "last_activity" FROM "' . self::$table . '" WHERE "id" = ?', [$hash])[0] ?? null;
        return $row === null ? null : [(string)$row['payload'], (int)$row['last_activity']];
    }

    private static function writeRow(string $hash, string $payload, ?int $userId): void
    {
        if (self::$driver === 'memory') {
            self::$memory[$hash] = [$payload, time(), $userId];
            return;
        }
        self::table();
        $db = \db();
        $t = self::$table;
        $n = $db->pdo->prepare("UPDATE \"$t\" SET \"payload\" = ?, \"last_activity\" = ?, \"user_id\" = ? WHERE \"id\" = ?");
        $n->execute([$payload, time(), $userId, $hash]);
        if ($n->rowCount() === 0) {
            $db->sql("INSERT INTO \"$t\" (\"id\", \"payload\", \"last_activity\", \"user_id\") VALUES (?, ?, ?, ?)", [$hash, $payload, time(), $userId]);
        }
        if (random_int(1, 50) === 1) {
            self::gc();
        }
    }

    private static function destroyRow(string $hash): void
    {
        if (self::$driver === 'memory') {
            unset(self::$memory[$hash]);
            return;
        }
        self::table();
        \db()->sql('DELETE FROM "' . self::$table . '" WHERE "id" = ?', [$hash]);
    }

    /** deletes expired sessions (also run now and then by the server) */
    public static function gc(): int
    {
        $limit = time() - self::$lifetime * 60;
        if (self::$driver === 'memory') {
            $n = 0;
            foreach (self::$memory as $h => $m) {
                if ($m[1] < $limit) {
                    unset(self::$memory[$h]);
                    $n++;
                }
            }
            return $n;
        }
        self::table();
        $st = \db()->pdo->prepare('DELETE FROM "' . self::$table . '" WHERE "last_activity" < ?');
        $st->execute([$limit]);
        return $st->rowCount();
    }

    /** removes every session of a user (e.g. after a password change); returns how many */
    public static function destroyForUser(int $userId): int
    {
        if (self::$driver === 'memory') {
            $n = 0;
            foreach (self::$memory as $h => $m) {
                if ($m[2] === $userId) {
                    unset(self::$memory[$h]);
                    $n++;
                }
            }
            return $n;
        }
        self::table();
        $st = \db()->pdo->prepare('DELETE FROM "' . self::$table . '" WHERE "user_id" = ?');
        $st->execute([$userId]);
        return $st->rowCount();
    }

    /** creates the sessions table when missing (the same columns may come from a migration) */
    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable(self::$table)) {
            Schema::create(self::$table, function (Blueprint $t) {
                $t->string('id', 64)->primary();
                $t->integer('user_id')->nullable()->index();
                $t->text('payload');
                $t->integer('last_activity')->index();
            });
        }
        self::$tableReady = true;
    }

    /** @internal tests: forget the cached table check (after the database was replaced) */
    public static function forgetTables(): void
    {
        self::$tableReady = false;
        PersonalAccessToken::$tableReady = false;
        RateLimiter::$tableReady = false;
        Password::$tableReady = false;
        TwoFactor::$tableReady = false;
    }
}

/** cookies: parse the Cookie header, add Set-Cookie headers */
final class Cookie
{
    /** "a=1; b=2" -> ['a' => '1', 'b' => '2'] */
    public static function parse(string $header): array
    {
        $out = [];
        foreach (explode(';', $header) as $part) {
            $p = strpos($part, '=');
            if ($p !== false) {
                $out[trim(substr($part, 0, $p))] = rawurldecode(trim(substr($part, $p + 1)));
            }
        }
        return $out;
    }

    /** a cookie value from the current request */
    public static function get(string $name, ?string $default = null): ?string
    {
        $r = RequestContext::$request;
        return $r === null ? $default : (self::parse((string)$r->header('cookie', ''))[$name] ?? $default);
    }

    /** Set-Cookie on $res; $seconds < 0 deletes the cookie, 0 — until the browser closes */
    public static function attach(Response $res, string $name, string $value, int $seconds = 0, array $o = []): Response
    {
        $c = $name . '=' . rawurlencode($value) . '; Path=' . ($o['path'] ?? '/');
        if ($seconds !== 0) {
            $c .= '; Max-Age=' . max(0, $seconds);
        }
        if ($o['domain'] ?? '') {
            $c .= '; Domain=' . $o['domain'];
        }
        if ($o['secure'] ?? false) {
            $c .= '; Secure';
        }
        if ($o['httponly'] ?? true) {
            $c .= '; HttpOnly';
        }
        if (($o['samesite'] ?? 'Lax') !== '') {
            $c .= '; SameSite=' . ($o['samesite'] ?? 'Lax');
        }
        $have = $res->headers['Set-Cookie'] ?? null;
        $res->headers['Set-Cookie'] = $have === null ? $c : array_merge((array)$have, [$c]);
        return $res;
    }

    /** a cookie the client can read but not change: "value.<signature>" (Crypt::sign(), purpose "cookie:<name>") */
    public static function attachSigned(Response $res, string $name, string $value, int $seconds = 0, array $o = []): Response
    {
        return self::attach($res, $name, Crypt::sign($value, "cookie:$name"), $seconds, $o);
    }

    /** the value of a signed cookie, or $default when it is missing or was changed */
    public static function getSigned(string $name, ?string $default = null): ?string
    {
        $raw = self::get($name);
        return $raw === null ? $default : (Crypt::unsign($raw, "cookie:$name") ?? $default);
    }

    /** a cookie the client can neither read nor change (Crypt::encrypt(), context "cookie:<name>") */
    public static function attachEncrypted(Response $res, string $name, string $value, int $seconds = 0, array $o = []): Response
    {
        return self::attach($res, $name, Crypt::encrypt($value, "cookie:$name"), $seconds, $o);
    }

    /** the value of an encrypted cookie, or $default when it is missing, was changed or another key made it */
    public static function getEncrypted(string $name, ?string $default = null): ?string
    {
        $raw = self::get($name);
        return $raw === null ? $default : (Crypt::decrypt($raw, "cookie:$name") ?? $default);
    }
}

/**
 * Personal access tokens (table personal_access_tokens): the client gets "<id>|<40 hex>",
 * the database keeps only the SHA-256 of the secret part.
 */
final class PersonalAccessToken
{
    public static string $table = 'personal_access_tokens';
    /** @internal */
    public static bool $tableReady = false;

    /** creates a token for $user; returns the plain text token (shown once) */
    public static function issue(Model $user, string $name = 'api', array $abilities = ['*'], ?int $expiresInMinutes = null): string
    {
        self::table();
        $secret = Security::randomHex(20);
        $row = \db()->from(self::$table)->create([
            'tokenable_type' => get_class($user),
            'tokenable_id' => $user->id,
            'name' => $name,
            'token' => hash('sha256', $secret),
            'abilities' => json_encode(array_values($abilities)),
            'expires_at' => $expiresInMinutes === null ? null : time() + $expiresInMinutes * 60,
            'created_at' => time(),
        ]);
        return $row['id'] . '|' . $secret;
    }

    /** the token row for a plain text token (null: unknown, wrong secret or expired) */
    public static function find(string $plain): ?array
    {
        self::table();
        if (!preg_match('/^(\d+)\|([0-9a-f]{40})$/', $plain, $m)) {
            return null;
        }
        $row = \db()->from(self::$table)->find((int)$m[1]);
        if ($row === null || !hash_equals((string)$row['token'], hash('sha256', $m[2]))) {
            return null;
        }
        if ($row['expires_at'] !== null && (int)$row['expires_at'] <= time()) {
            return null;
        }
        $row['abilities'] = is_array($a = json_decode((string)$row['abilities'], true)) ? $a : [];
        return $row;
    }

    /** the tokens of a user (without the hashes) */
    public static function forUser(Model $user): array
    {
        self::table();
        $rows = \db()->from(self::$table)->where('tokenable_type', get_class($user))->where('tokenable_id', $user->id)->oldest()->all();
        foreach ($rows as $i => $row) {
            unset($rows[$i]['token']);
            $rows[$i]['abilities'] = json_decode((string)$row['abilities'], true) ?? [];
        }
        return $rows;
    }

    public static function revoke(int $id): bool
    {
        self::table();
        return \db()->from(self::$table)->delete($id) > 0;
    }

    /** deletes every token of a user; returns how many */
    public static function deleteForUser(Model $user): int
    {
        self::table();
        return \db()->from(self::$table)->where('tokenable_type', get_class($user))->where('tokenable_id', $user->id)->delete();
    }

    /** @internal last_used_at, written at most once a minute */
    public static function touch(array $row): void
    {
        if ($row['last_used_at'] === null || (int)$row['last_used_at'] < time() - 60) {
            \db()->from(self::$table)->update((int)$row['id'], ['last_used_at' => time()]);
        }
    }

    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable(self::$table)) {
            Schema::create(self::$table, function (Blueprint $t) {
                $t->id();
                $t->string('tokenable_type', 255);
                $t->integer('tokenable_id')->index();
                $t->string('name', 255);
                $t->string('token', 64)->unique();
                $t->text('abilities')->nullable();
                $t->integer('last_used_at')->nullable();
                $t->integer('expires_at')->nullable();
                $t->integer('created_at')->nullable();
            });
        }
        self::$tableReady = true;
    }
}

/**
 * The authenticated user of the current request (auth()):
 *   1. Authorization: Bearer <token> — a personal access token (auth()->createToken())
 *   2. the session (auth()->login() / attempt())
 * Users are App\Models\User (Auth::$model) with "email" and "password" (a password_hash()) columns.
 */
final class Auth
{
    /** the user model class */
    public static string $model = 'App\\Models\\User';
    /** the login column and the password-hash column of the users table */
    public static string $username = 'email';
    public static string $password = 'password';
    /** 'auth' middleware: where browser page requests go when not logged in (null — 401 JSON) */
    public static ?string $redirectTo = null;
    /** 'guest' middleware: where browser page requests of logged-in users go */
    public static string $home = '/';
    /** tests: actingAs($user) — this user for every following request (null — off) */
    public static ?Model $actingAs = null;

    private static ?Auth $instance = null;
    private ?Model $user = null;
    private bool $resolved = false;
    /** 'token' | 'session' | 'login' (set during this request) | 'test' */
    private ?string $via = null;
    private ?array $token = null;

    /** the auth state of the current request */
    public static function instance(): Auth
    {
        return self::$instance ??= new Auth();
    }

    /** @internal a new request */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /** the logged-in user (null — guest) */
    public function user(): ?Model
    {
        if (!$this->resolved) {
            $this->resolved = true;
            $this->resolve();
        }
        return $this->user;
    }

    private function resolve(): void
    {
        if (self::$actingAs !== null) {
            [$this->user, $this->via] = [self::$actingAs, 'test'];
            return;
        }
        $r = RequestContext::$request;
        $bearer = $r === null ? null : \Phpn\Web\bearer($r);
        if ($bearer !== null) {
            $row = PersonalAccessToken::find($bearer);
            if ($row !== null && $row['tokenable_type'] === self::$model && ($u = self::findUser((int)$row['tokenable_id'])) !== null) {
                PersonalAccessToken::touch($row);
                [$this->user, $this->via, $this->token] = [$u, 'token', $row];
            }
            return; // a request with a token is never authenticated by the session
        }
        if (Session::started() || ($r !== null && Cookie::get(Session::$cookie) !== null)) {
            $id = Session::current()->get('_auth_id');
            if (is_int($id) && ($u = self::findUser($id)) !== null) {
                [$this->user, $this->via] = [$u, 'session'];
            }
        }
    }

    /** the user's id (null — guest) */
    public function id(): ?int
    {
        return $this->user()?->id;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return $this->user() === null;
    }

    /** how this request was authenticated: 'token', 'session', 'login', 'test' or null */
    public function via(): ?string
    {
        $this->user();
        return $this->via;
    }

    /** the user with these credentials (null — wrong email or password); does not log in */
    public function verify(string $login, string $password): ?Model
    {
        $cls = self::$model;
        $user = class_exists($cls) ? $cls::where(self::$username, $login)->first() : throw new \RuntimeException("Auth::\$model: class $cls not found (app/Models/User.php)");
        $col = self::$password;
        $hash = $user === null ? '' : (string)$user->$col;
        // a dummy hash for unknown users: the answer takes as long as for a wrong password (PHP 8.4+ default cost 12)
        $ok = password_verify($password, $hash !== '' ? $hash : '$2y$12$1GibrbKQjE/vSZO7ZMf/XuGErI30aYnk4ae9e2NmVJCl735eNejIO');
        if (!$ok || $user === null || $hash === '') {
            return null;
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $user->$col = password_hash($password, PASSWORD_DEFAULT);
            $user->save();
        }
        return $user;
    }

    /**
     * checks the credentials and logs the user in to the session; false — wrong email or password, or the user has
     * two-factor authentication on: then the login waits for the code (twoFactorPending() / twoFactorChallenge())
     */
    public function attempt(string $email, string $password): bool
    {
        $user = $this->verify($email, $password);
        if ($user === null) {
            return false;
        }
        return $this->loginOrChallenge($user);
    }

    /** login(), unless $user has two-factor authentication on: then a pending login is kept in the session (false) */
    public function loginOrChallenge(Model $user): bool
    {
        if (!TwoFactor::enabled($user)) {
            $this->login($user);
            return true;
        }
        Session::current()->regenerate()->forget('_auth_id')->put('_2fa', ['id' => $user->id, 'at' => time()]);
        [$this->user, $this->via, $this->resolved, $this->token] = [null, null, true, null];
        return false;
    }

    /** the user whose login waits for a two-factor code (password already checked), or null */
    public function twoFactorPending(): ?Model
    {
        if (!Session::started() && Cookie::get(Session::$cookie) === null) {
            return null;
        }
        $p = Session::current()->get('_2fa');
        if (!is_array($p) || !is_int($p['id'] ?? null) || (int)($p['at'] ?? 0) < time() - TwoFactor::$challengeMinutes * 60) {
            return null;
        }
        return self::findUser($p['id']);
    }

    /** completes a pending login with a TOTP or recovery code; false — wrong code, nothing pending or expired */
    public function twoFactorChallenge(string $code): bool
    {
        $user = $this->twoFactorPending();
        if ($user === null || !TwoFactor::verify($user, $code)) {
            return false;
        }
        Session::current()->forget('_2fa');
        $this->login($user);
        return true;
    }

    /** the login name (e-mail) of $user */
    public static function loginOf(Model $user): string
    {
        $col = self::$username;
        return (string)$user->$col;
    }

    /** logs $user in to the session (new session id against fixation) */
    public function login(Model $user): void
    {
        Session::current()->regenerate()->put('_auth_id', $user->id);
        [$this->user, $this->via, $this->resolved, $this->token] = [$user, 'login', true, null];
    }

    /** login() by id; false — no such user */
    public function loginUsingId(int $id): bool
    {
        $u = self::findUser($id);
        if ($u === null) {
            return false;
        }
        $this->login($u);
        return true;
    }

    /** the user for this request only (no session, no cookie) */
    public function setUser(Model $user): void
    {
        [$this->user, $this->via, $this->resolved] = [$user, 'login', true];
    }

    /** ends the session login; a token request deletes the token it used */
    public function logout(): void
    {
        $this->user();
        if ($this->token !== null) {
            PersonalAccessToken::revoke((int)$this->token['id']);
        }
        if (Session::started() || Cookie::get(Session::$cookie) !== null) {
            Session::current()->invalidate();
        }
        [$this->user, $this->via, $this->token] = [null, null, null];
    }

    /** a new API token for $user: "<id>|<secret>" (store it on the device; the server keeps only its hash) */
    public function createToken(Model $user, string $name = 'api', array $abilities = ['*'], ?int $expiresInMinutes = null): string
    {
        return PersonalAccessToken::issue($user, $name, $abilities, $expiresInMinutes);
    }

    /** the token row of this request (Bearer), or null */
    public function currentToken(): ?array
    {
        $this->user();
        return $this->token;
    }

    /** whether the request may do $ability: session users — always; tokens — when listed in their abilities ('*' — all) */
    public function can(string $ability): bool
    {
        if (!$this->check()) {
            return false;
        }
        if ($this->token === null) {
            return true;
        }
        $a = (array)$this->token['abilities'];
        return in_array('*', $a, true) || in_array($ability, $a, true);
    }

    /** the tokens of a user (or the current one) */
    public function tokens(?Model $user = null): array
    {
        $user ??= $this->user();
        return $user === null ? [] : PersonalAccessToken::forUser($user);
    }

    /** deletes every token of a user (or the current one); returns how many */
    public function revokeTokens(?Model $user = null): int
    {
        $user ??= $this->user();
        return $user === null ? 0 : PersonalAccessToken::deleteForUser($user);
    }

    private static function findUser(int $id): ?Model
    {
        $cls = self::$model;
        return class_exists($cls) ? $cls::find($id) : null;
    }
}

/** CSRF protection for forms: {csrf} (or {csrf_field() nofilter}) in the form, 'csrf' middleware on the server */
final class Csrf
{
    /** paths not checked: '/webhooks/*' */
    public static array $except = [];

    public static function handle(Request $r, callable $next): mixed
    {
        if (!in_array($r->method, ['GET', 'HEAD', 'OPTIONS'], true) && $r->header('authorization') === null && !self::excluded($r->path)) {
            $sent = $r->header('x-csrf-token') ?? $r->header('x-xsrf-token') ?? $r->input('_token');
            $have = Session::current()->get('_token');
            if (!is_string($sent) || !is_string($have) || $have === '' || !hash_equals($have, $sent)) {
                return Response::json(['error' => 'CSRF token mismatch'], 419);
            }
        }
        return $next($r);
    }

    private static function excluded(string $path): bool
    {
        foreach (self::$except as $p) {
            if ($p === $path || (str_ends_with($p, '*') && str_starts_with($path, substr($p, 0, -1)))) {
                return true;
            }
        }
        return false;
    }
}

/**
 * Rate limiting: fixed windows per key. Memory (this process) or the database (shared by worker processes).
 *   if (RateLimiter::tooManyAttempts("login:$email", 5)) { abort(429); }  RateLimiter::hit("login:$email", 60);
 * Middleware: 'throttle:60,1' — 60 requests per minute per user (or IP); 'throttle:5,1,login' — a separate counter.
 */
final class RateLimiter
{
    /** 'memory' (default) or 'database' (table rate_limits; use it with Server(workers: N > 1)) */
    public static string $store = 'memory';
    /** @var array<string, array{0: int, 1: int}> key -> [hits, window end] */
    private static array $memory = [];
    /** @internal */
    public static bool $tableReady = false;

    /** counts one attempt; returns the attempts in the current window */
    public static function hit(string $key, int $decaySeconds = 60): int
    {
        $now = time();
        [$hits, $reset] = self::window($key);
        if ($reset <= $now) {
            [$hits, $reset] = [0, $now + $decaySeconds];
        }
        $hits++;
        self::saveWindow($key, $hits, $reset);
        return $hits;
    }

    public static function attempts(string $key): int
    {
        [$hits, $reset] = self::window($key);
        return $reset > time() ? $hits : 0;
    }

    public static function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        return self::attempts($key) >= $maxAttempts;
    }

    public static function remaining(string $key, int $maxAttempts): int
    {
        return max(0, $maxAttempts - self::attempts($key));
    }

    /** seconds until the window of $key ends */
    public static function availableIn(string $key): int
    {
        return max(0, self::window($key)[1] - time());
    }

    public static function clear(string $key): void
    {
        if (self::$store === 'memory') {
            unset(self::$memory[$key]);
            return;
        }
        self::table();
        \db()->sql('DELETE FROM "rate_limits" WHERE "key" = ?', [$key]);
    }

    /** forgets every counter (tests) */
    public static function flush(): void
    {
        self::$memory = [];
        if (self::$store === 'database') {
            self::table();
            \db()->sql('DELETE FROM "rate_limits"');
        }
    }

    /** the middleware: throttle:<max>,<minutes>[,<name>] */
    public static function throttle(int $max, float $minutes, string $name = ''): \Closure
    {
        return function (Request $r, callable $next) use ($max, $minutes, $name): Response {
            $id = Auth::instance()->id();
            $key = 'throttle:' . ($name !== '' ? $name : "$max,$minutes") . ':' . ($id !== null ? "user:$id" : 'ip:' . RequestContext::ip($r));
            $decay = max(1, (int)round($minutes * 60));
            if (self::tooManyAttempts($key, $max)) {
                $wait = max(1, self::availableIn($key));
                return Response::json(['error' => 'Too many requests'], 429)
                    ->header('Retry-After', (string)$wait)
                    ->header('X-RateLimit-Limit', (string)$max)
                    ->header('X-RateLimit-Remaining', '0')
                    ->header('X-RateLimit-Reset', (string)(time() + $wait));
            }
            $hits = self::hit($key, $decay);
            try {
                $res = Http\Server::toResponse($next($r));
            } catch (HttpError $e) { // abort(401) etc.: still a counted request, keep the headers
                $res = Response::json(['error' => $e->getMessage()] + $e->data, $e->getCode() ?: 400);
            }
            return $res->header('X-RateLimit-Limit', (string)$max)
                ->header('X-RateLimit-Remaining', (string)max(0, $max - $hits));
        };
    }

    /** @return array{0: int, 1: int} [hits, window end] */
    private static function window(string $key): array
    {
        if (self::$store === 'memory') {
            return self::$memory[$key] ?? [0, 0];
        }
        self::table();
        $row = \db()->sql('SELECT "hits", "reset_at" FROM "rate_limits" WHERE "key" = ?', [$key])[0] ?? null;
        return $row === null ? [0, 0] : [(int)$row['hits'], (int)$row['reset_at']];
    }

    private static function saveWindow(string $key, int $hits, int $reset): void
    {
        if (self::$store === 'memory') {
            if (count(self::$memory) > 10000) {
                $now = time();
                self::$memory = array_filter(self::$memory, fn ($v) => $v[1] > $now); // drop ended windows
            }
            self::$memory[$key] = [$hits, $reset];
            return;
        }
        $db = \db();
        $st = $db->pdo->prepare('UPDATE "rate_limits" SET "hits" = ?, "reset_at" = ? WHERE "key" = ?');
        $st->execute([$hits, $reset, $key]);
        if ($st->rowCount() === 0) {
            $db->sql('INSERT INTO "rate_limits" ("key", "hits", "reset_at") VALUES (?, ?, ?)', [$key, $hits, $reset]);
        }
    }

    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable('rate_limits')) {
            Schema::create('rate_limits', function (Blueprint $t) {
                $t->string('key', 255)->primary();
                $t->integer('hits');
                $t->integer('reset_at');
            });
        }
        self::$tableReady = true;
    }
}

/** built-in middleware names for Server::middleware(), group(middleware: [...]) and route(middleware: [...]) */
final class Middleware
{
    /** @var array<string, callable> your own names: Middleware::alias('admin', fn (Request $r, callable $next) => ...) */
    public static array $aliases = [];

    public static function alias(string $name, callable $mw): void
    {
        self::$aliases[$name] = $mw;
    }

    /**
     * 'auth', 'auth:token', 'auth:session', 'guest', 'csrf', 'throttle:60,1', 'throttle:5,1,login', 'ability:tasks.write',
     * 'cors', 'log', 'signed', 'verified', '2fa' -> the middleware (null — not a built-in name)
     */
    public static function resolve(string $spec): ?callable
    {
        $p = strpos($spec, ':');
        $name = $p === false ? $spec : substr($spec, 0, $p);
        $args = $p === false ? [] : explode(',', substr($spec, $p + 1));
        if (isset(self::$aliases[$name])) {
            $mw = self::$aliases[$name];
            return $args ? fn (Request $r, callable $n) => $mw($r, $n, ...$args) : $mw;
        }
        return match (strtolower($name)) {
            'auth' => fn (Request $r, callable $n) => self::auth($r, $n, $args[0] ?? ''),
            'guest' => fn (Request $r, callable $n) => self::guest($r, $n),
            'csrf' => fn (Request $r, callable $n) => Csrf::handle($r, $n),
            'throttle' => RateLimiter::throttle((int)($args[0] ?? 60), (float)($args[1] ?? 1), (string)($args[2] ?? '')),
            'ability', 'abilities' => fn (Request $r, callable $n) => self::ability($r, $n, $args),
            'cors' => fn (Request $r, callable $n) => Web\Cors::handle($r, $n),
            'log' => fn (Request $r, callable $n) => Web\Log::handle($r, $n),
            'signed' => fn (Request $r, callable $n) => URL::middleware($r, $n),
            'verified' => fn (Request $r, callable $n) => EmailVerification::middleware($r, $n),
            '2fa' => fn (Request $r, callable $n) => TwoFactor::middleware($r, $n),
            default => null,
        };
    }

    /** 401 (or a redirect to Auth::$redirectTo for browser pages) unless logged in (by the given guard: token | session) */
    public static function auth(Request $r, callable $next, string $guard = ''): mixed
    {
        $a = Auth::instance();
        $ok = $a->check() && ($guard === '' || $a->via() === $guard || ($guard === 'session' && $a->via() === 'login') || $a->via() === 'test');
        if (!$ok) {
            if (Auth::$redirectTo !== null && RequestContext::wantsHtml($r)) {
                return Response::redirect(Auth::$redirectTo);
            }
            return Response::json(['error' => 'Unauthenticated'], 401)->header('WWW-Authenticate', 'Bearer');
        }
        return $next($r);
    }

    /** only for guests (login / register pages): logged-in users are redirected (pages) or get 403 */
    public static function guest(Request $r, callable $next): mixed
    {
        if (Auth::instance()->check()) {
            return RequestContext::wantsHtml($r) ? Response::redirect(Auth::$home) : Response::json(['error' => 'Already authenticated'], 403);
        }
        return $next($r);
    }

    /** the token must have every listed ability (401 when not logged in, 403 otherwise) */
    public static function ability(Request $r, callable $next, array $abilities): mixed
    {
        $a = Auth::instance();
        if (!$a->check()) {
            return Response::json(['error' => 'Unauthenticated'], 401);
        }
        foreach ($abilities as $ab) {
            if (!$a->can(trim($ab))) {
                return Response::json(['error' => 'Forbidden', 'missing' => trim($ab)], 403);
            }
        }
        return $next($r);
    }
}
