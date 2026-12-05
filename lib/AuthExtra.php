<?php
// phpn: account flows on top of lib/Auth.php — password reset, signed URLs, e-mail verification, two-factor (TOTP).
//
//   Password::sendResetLink($email);  Password::reset($email, $token, $newPassword);           — password reset by e-mail
//   URL::signedRoute('/unsubscribe', ['id' => 7], 60);  middleware 'signed'                      — signed links
//   EmailVerification::send($user);  middleware 'verified';  EmailVerification::routes($server)  — e-mail verification
//   TwoFactor::enable($user) -> secret, otpauth:// URI, recovery codes;  TwoFactor::confirm($user, $code)  — TOTP 2FA
//
// Tables (created on first use): password_reset_tokens (email, token, created_at), two_factor_auth (user_id, ...).
// The users table needs an integer "email_verified_at" column (nullable) for e-mail verification.
// Docs: docs/server/auth.md

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * Symmetric encryption with the application key (APP_KEY): HMAC-SHA256 in counter mode + an HMAC-SHA256 tag
 * (encrypt-then-MAC). Used for two-factor secrets at rest; the runtime has no AES, so this is built from HMAC only.
 */
final class Crypt
{
    /** "v1.<base64>" — nonce (16 bytes) + ciphertext + tag (32 bytes) */
    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(16);
        $ct = self::stream($nonce, $plain);
        return 'v1.' . base64_encode($nonce . $ct . hash_hmac('sha256', $nonce . $ct, self::subkey('mac'), true));
    }

    /** the plain text, or null when the data was changed or made with another key */
    public static function decrypt(string $data): ?string
    {
        if (!str_starts_with($data, 'v1.')) {
            return null;
        }
        $raw = base64_decode(substr($data, 3), true);
        if (!is_string($raw) || strlen($raw) < 48) {
            return null;
        }
        $nonce = substr($raw, 0, 16);
        $ct = substr($raw, 16, strlen($raw) - 48);
        $tag = substr($raw, -32);
        if (!hash_equals(hash_hmac('sha256', $nonce . $ct, self::subkey('mac'), true), $tag)) {
            return null;
        }
        return self::stream($nonce, $ct);
    }

    private static function subkey(string $purpose): string
    {
        return hash_hmac('sha256', "phpn-crypt-$purpose", Security::key(), true);
    }

    /** XOR with the keystream HMAC(key, nonce || counter) */
    private static function stream(string $nonce, string $data): string
    {
        $key = self::subkey('enc');
        $out = '';
        $n = strlen($data);
        for ($block = 0; $block * 32 < $n; $block++) {
            $ks = hash_hmac('sha256', $nonce . $block, $key, true);
            $len = min(32, $n - $block * 32);
            for ($i = 0; $i < $len; $i++) {
                $out .= chr(ord($data[$block * 32 + $i]) ^ ord($ks[$i]));
            }
        }
        return $out;
    }
}

/**
 * Signed URLs: links that cannot be changed (HMAC-SHA256 with the application key) and may expire.
 *   URL::signedRoute('/email/verify/7/abc', [], 60)  ->  /email/verify/7/abc?expires=1767225600&signature=…
 *   $server->get('/unsubscribe', ..., middleware: 'signed');   or   URL::hasValidSignature($r)
 */
final class URL
{
    /** the absolute URL of $path: APP_URL + $path (just $path when APP_URL is not set) */
    public static function to(string $path): string
    {
        if (preg_match('#^https?://#', $path)) {
            return $path;
        }
        $base = rtrim((string)getenv('APP_URL'), '/');
        return $base . '/' . ltrim($path, '/');
    }

    /**
     * a signed URL for $path (+ query $params); $expiresInMinutes null — never expires.
     * The signature covers the path and every query parameter (not the host), so APP_URL may change.
     */
    public static function signedRoute(string $path, array $params = [], ?int $expiresInMinutes = null): string
    {
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $q);
            $params = $q + $params;
        }
        unset($params['signature']);
        if ($expiresInMinutes !== null) {
            $params['expires'] = self::now() + $expiresInMinutes * 60;
        }
        $path = '/' . ltrim($path, '/');
        $params['signature'] = self::signature($path, $params);
        return self::to($path) . '?' . http_build_query($params);
    }

    /** signedRoute() with a lifetime: URL::temporarySignedRoute('/download/7', 30) */
    public static function temporarySignedRoute(string $path, int $minutes, array $params = []): string
    {
        return self::signedRoute($path, $params, $minutes);
    }

    /** whether the request's URL carries a valid, unexpired signature */
    public static function hasValidSignature(Request $r): bool
    {
        return self::check($r) === null;
    }

    /** null — valid; otherwise 'invalid' or 'expired' */
    public static function check(Request $r): ?string
    {
        $params = $r->query;
        $sig = $params['signature'] ?? null;
        unset($params['signature']);
        if (!is_string($sig) || !hash_equals(self::signature('/' . ltrim($r->path, '/'), $params), $sig)) {
            return 'invalid';
        }
        if (isset($params['expires']) && (int)$params['expires'] < self::now()) {
            return 'expired';
        }
        return null;
    }

    /** the 'signed' middleware: 403 {"error": "Invalid signature"} (or "Link expired") */
    public static function middleware(Request $r, callable $next): mixed
    {
        $bad = self::check($r);
        if ($bad !== null) {
            return Response::json(['error' => $bad === 'expired' ? 'Link expired' : 'Invalid signature'], 403);
        }
        return $next($r);
    }

    private static function signature(string $path, array $params): string
    {
        ksort($params);
        return hash_hmac('sha256', 'phpn-url|' . $path . '?' . http_build_query($params), Security::key());
    }

    /** tests: the clock (Model::$now when set) */
    public static function now(): int
    {
        return Model::$now ?: time();
    }
}

/**
 * Password reset by e-mail. Tokens are random (160 bit), stored as SHA-256 in the table password_reset_tokens,
 * expire after Password::$expires minutes and work once. Answers never reveal whether an e-mail is registered.
 *
 *   $status = Password::sendResetLink($email);              // Password::RESET_LINK_SENT or Password::THROTTLED
 *   $status = Password::reset($email, $token, $password);   // Password::PASSWORD_RESET, INVALID_TOKEN, INVALID_PASSWORD, THROTTLED
 */
final class Password
{
    const RESET_LINK_SENT = 'passwords.sent';
    const PASSWORD_RESET = 'passwords.reset';
    const INVALID_TOKEN = 'passwords.token';
    const INVALID_PASSWORD = 'passwords.password';
    const THROTTLED = 'passwords.throttled';

    /** token lifetime in minutes */
    public static int $expires = 60;
    /** seconds between two reset e-mails for the same address */
    public static int $throttle = 60;
    /** failed reset() attempts per address in 15 minutes */
    public static int $maxAttempts = 5;
    public static int $minLength = 8;
    /** the link in the e-mail ({token} and {email} are replaced; made absolute with APP_URL) */
    public static string $resetPath = '/reset-password?token={token}&email={email}';
    /** after a reset: end the user's sessions and delete their API tokens */
    public static bool $logoutEverywhere = true;
    public static string $table = 'password_reset_tokens';
    /** @var ?\Closure your own e-mail: fn (Model $user, string $token, string $url): void */
    public static ?\Closure $sendUsing = null;
    /** @internal */
    public static bool $tableReady = false;

    /** sends a reset link when the address belongs to a user; the same answer either way (no account enumeration) */
    public static function sendResetLink(string $email): string
    {
        $email = trim($email);
        $key = 'password-reset:' . sha1(strtolower($email));
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return self::THROTTLED;
        }
        RateLimiter::hit($key, self::$throttle);
        $user = self::findUser($email);
        if ($user === null) {
            return self::RESET_LINK_SENT;
        }
        $token = self::createToken($user);
        $mail = Auth::loginOf($user);
        $url = URL::to(str_replace(['{token}', '{email}'], [$token, rawurlencode($mail)], self::$resetPath));
        if (self::$sendUsing !== null) {
            (self::$sendUsing)($user, $token, $url);
        } else {
            $minutes = self::$expires;
            Mail::to($mail)->subject('Reset your password')
                ->text("You asked to reset your password.\n\nOpen this link to choose a new one (valid for $minutes minutes):\n$url\n\n"
                    . "If you did not ask for this, ignore this e-mail; your password stays the same.\n")
                ->html('<p>You asked to reset your password.</p><p><a href="' . htmlspecialchars($url) . '">Choose a new password</a> '
                    . "(valid for $minutes minutes).</p><p>If you did not ask for this, ignore this e-mail; your password stays the same.</p>")
                ->send();
        }
        return self::RESET_LINK_SENT;
    }

    /** a new token for $user (replaces an older one); returns the plain token — only its hash is stored */
    public static function createToken(Model $user): string
    {
        self::table();
        $email = Auth::loginOf($user);
        $token = Security::randomHex(20);
        $q = \db()->from(self::$table);
        $q->where('email', $email)->delete();
        \db()->from(self::$table)->insert(['email' => $email, 'token' => hash('sha256', $token), 'created_at' => URL::now()]);
        return $token;
    }

    /** whether $token is a valid, unexpired token for $user (does not use it up) */
    public static function tokenExists(Model $user, string $token): bool
    {
        self::table();
        $row = \db()->from(self::$table)->where('email', Auth::loginOf($user))->first();
        return $row !== null && (int)$row['created_at'] > URL::now() - self::$expires * 60
            && hash_equals((string)$row['token'], hash('sha256', $token));
    }

    /** sets a new password with a token from the e-mail; the token is used up */
    public static function reset(string $email, string $token, string $password): string
    {
        $email = trim($email);
        $key = 'password-reset-attempts:' . sha1(strtolower($email));
        if (RateLimiter::tooManyAttempts($key, self::$maxAttempts)) {
            return self::THROTTLED;
        }
        $user = self::findUser($email);
        if ($user === null || !self::tokenExists($user, $token)) {
            RateLimiter::hit($key, 900);
            return self::INVALID_TOKEN;
        }
        if (strlen($password) < self::$minLength || strlen($password) > 72) {
            return self::INVALID_PASSWORD;
        }
        $cls = get_class($user);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        \db()->from($cls::table())->update($user->id, [Auth::$password => $hash]);
        $pc = Auth::$password;
        $user->$pc = $hash;
        self::deleteToken($user);
        RateLimiter::clear($key);
        if (self::$logoutEverywhere) {
            Session::destroyForUser($user->id);
            PersonalAccessToken::deleteForUser($user);
        }
        return self::PASSWORD_RESET;
    }

    public static function deleteToken(Model $user): void
    {
        self::table();
        \db()->from(self::$table)->where('email', Auth::loginOf($user))->delete();
    }

    /** deletes expired tokens; returns how many */
    public static function deleteExpired(): int
    {
        self::table();
        return \db()->from(self::$table)->where('created_at', '<', URL::now() - self::$expires * 60)->delete();
    }

    private static function findUser(string $email): ?Model
    {
        $cls = Auth::$model;
        return $email === '' || !class_exists($cls) ? null : $cls::where(Auth::$username, $email)->first();
    }

    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable(self::$table)) {
            Schema::create(self::$table, function (Blueprint $t) {
                $t->string('email', 255)->primary();
                $t->string('token', 64);
                $t->integer('created_at');
            });
        }
        self::$tableReady = true;
    }
}

/**
 * E-mail verification: a signed link (URL::signedRoute) with the user's id and a hash of the e-mail address;
 * opening it sets users.email_verified_at. Middleware 'verified' lets only verified users through.
 *
 *   EmailVerification::routes($server);       // GET /email/verify/{id}/{hash} (signed), POST /email/verification-notification
 *   EmailVerification::send($user);           // e.g. after register
 */
final class EmailVerification
{
    /** the link in the e-mail */
    public static string $path = '/email/verify/{id}/{hash}';
    /** link lifetime in minutes */
    public static int $expires = 60;
    public static string $column = 'email_verified_at';
    /** browser pages: after a successful verification go here (null — a JSON answer) */
    public static ?string $redirectTo = null;
    /** 'verified' middleware: browser pages of unverified users go here (null — 403 JSON) */
    public static ?string $notice = null;
    /** @var ?\Closure your own e-mail: fn (Model $user, string $url): void */
    public static ?\Closure $sendUsing = null;

    /** the signed verification URL for $user */
    public static function url(Model $user): string
    {
        $path = str_replace(['{id}', '{hash}'], [(string)$user->id, self::hash($user)], self::$path);
        return URL::signedRoute($path, [], self::$expires);
    }

    /** sends the verification e-mail; false when the user is already verified */
    public static function send(Model $user): bool
    {
        if (self::verified($user)) {
            return false;
        }
        $url = self::url($user);
        if (self::$sendUsing !== null) {
            (self::$sendUsing)($user, $url);
            return true;
        }
        $minutes = self::$expires;
        Mail::to(Auth::loginOf($user))->subject('Verify your e-mail address')
            ->text("Please confirm your e-mail address by opening this link (valid for $minutes minutes):\n$url\n")
            ->html('<p>Please confirm your e-mail address:</p><p><a href="' . htmlspecialchars($url) . "\">Verify e-mail address</a> (valid for $minutes minutes).</p>")
            ->send();
        return true;
    }

    /** whether $user has verified the e-mail address */
    public static function verified(Model $user): bool
    {
        $col = self::$column;
        if (property_exists($user, $col)) {
            return $user->$col !== null && $user->$col !== 0 && $user->$col !== '';
        }
        $cls = get_class($user);
        $row = \db()->from($cls::table())->find($user->id);
        return $row !== null && !empty($row[$col]);
    }

    public static function markVerified(Model $user): void
    {
        $col = self::$column;
        $cls = get_class($user);
        $now = URL::now();
        \db()->from($cls::table())->update($user->id, [$col => $now]);
        if (property_exists($user, $col)) {
            $user->$col = $now;
        }
    }

    /** checks a verification request (signature, id, e-mail hash): 'verified', 'already-verified' or 'invalid' / 'expired' */
    public static function verify(Request $r): string
    {
        $bad = URL::check($r);
        if ($bad !== null) {
            return $bad;
        }
        $cls = Auth::$model;
        $id = (int)($r->params['id'] ?? $r->query('id', 0));
        $user = $id > 0 && class_exists($cls) ? $cls::find($id) : null;
        if ($user === null || !hash_equals(self::hash($user), (string)($r->params['hash'] ?? $r->query('hash', '')))) {
            return 'invalid';
        }
        // logged in as someone else: the link is not for this session
        $me = Auth::instance()->id();
        if ($me !== null && $me !== $user->id) {
            return 'invalid';
        }
        if (self::verified($user)) {
            return 'already-verified';
        }
        self::markVerified($user);
        return 'verified';
    }

    /** GET {$path} (the link) and POST /email/verification-notification (send again; logged in, throttled) */
    public static function routes(Server $s): void
    {
        $s->get(self::$path, fn (Request $r) => self::verifyResponse($r));
        $s->post('/email/verification-notification', function (Request $r) {
            $u = Auth::instance()->user();
            if ($u === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            return Response::json(['status' => self::send($u) ? 'verification-link-sent' : 'already-verified'], 202);
        }, middleware: ['auth', 'throttle:6,1,verification']);
    }

    /** the answer of the verification route: a redirect (browser pages, $redirectTo) or JSON */
    public static function verifyResponse(Request $r): Response
    {
        $status = self::verify($r);
        $ok = $status === 'verified' || $status === 'already-verified';
        if (self::$redirectTo !== null && RequestContext::wantsHtml($r)) {
            return Response::redirect(self::$redirectTo . (str_contains(self::$redirectTo, '?') ? '&' : '?') . ($ok ? 'verified=1' : 'verified=0'));
        }
        return $ok ? Response::json(['status' => $status]) : Response::json(['error' => $status === 'expired' ? 'Link expired' : 'Invalid verification link'], 403);
    }

    /** the 'verified' middleware */
    public static function middleware(Request $r, callable $next): mixed
    {
        $u = Auth::instance()->user();
        if ($u === null) {
            return Response::json(['error' => 'Unauthenticated'], 401);
        }
        if (!self::verified($u)) {
            if (self::$notice !== null && RequestContext::wantsHtml($r)) {
                return Response::redirect(self::$notice);
            }
            return Response::json(['error' => 'Your email address is not verified'], 403);
        }
        return $next($r);
    }

    private static function hash(Model $user): string
    {
        return sha1(strtolower(Auth::loginOf($user)));
    }
}

/**
 * TOTP one-time codes (RFC 6238 / RFC 4226) — what authenticator apps show.
 *   $secret = Totp::secret();   Totp::uri($secret, 'ann@example.com', 'Tasks');   Totp::code($secret);   Totp::verify($secret, '123456')
 */
final class Totp
{
    /** a random base32 secret ($bytes = 20: 160 bit, 32 characters) */
    public static function secret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    /** the otpauth:// URI for a QR code (authenticator apps scan it) */
    public static function uri(string $secret, string $account, string $issuer = '', int $digits = 6, int $period = 30, string $algorithm = 'sha1'): string
    {
        $label = rawurlencode($issuer !== '' ? "$issuer:$account" : $account);
        $q = ['secret' => $secret];
        if ($issuer !== '') {
            $q['issuer'] = $issuer;
        }
        if (strtolower($algorithm) !== 'sha1') {
            $q['algorithm'] = strtoupper($algorithm);
        }
        if ($digits !== 6) {
            $q['digits'] = $digits;
        }
        if ($period !== 30) {
            $q['period'] = $period;
        }
        return "otpauth://totp/$label?" . str_replace('+', '%20', http_build_query($q));
    }

    /** the code for time $time (null — now); $secret is base32 */
    public static function code(string $secret, ?int $time = null, int $digits = 6, int $period = 30, string $algorithm = 'sha1'): string
    {
        return self::hotp(self::base32Decode($secret), intdiv($time ?? URL::now(), $period), $digits, $algorithm);
    }

    /** HOTP (RFC 4226) with a raw key and counter */
    public static function hotp(string $key, int $counter, int $digits = 6, string $algorithm = 'sha1'): string
    {
        $msg = '';
        for ($i = 7; $i >= 0; $i--) {
            $msg .= chr(($counter >> ($i * 8)) & 0xff);
        }
        $h = hash_hmac($algorithm, $msg, $key, true);
        $o = ord($h[strlen($h) - 1]) & 0xf;
        $bin = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string)($bin % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * the time step a code matches (window: ±$window steps for clock drift), or null.
     * $afterStep: only steps after this one are accepted (replay protection: pass the last step used).
     */
    public static function verify(string $secret, string $code, int $window = 1, ?int $time = null, ?int $afterStep = null, int $digits = 6, int $period = 30): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . $digits . '}$/', $code) || $secret === '') {
            return null;
        }
        $key = self::base32Decode($secret);
        $now = intdiv($time ?? URL::now(), $period);
        $found = null;
        for ($s = $now - $window; $s <= $now + $window; $s++) {
            // every step is checked (no early exit) and compared in constant time
            if (hash_equals(self::hotp($key, $s, $digits), $code) && ($afterStep === null || $s > $afterStep) && $found === null) {
                $found = $s;
            }
        }
        return $found;
    }

    /** RFC 4648 base32 without padding */
    public static function base32Encode(string $data): string
    {
        $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = '';
        $buf = 0;
        $bits = 0;
        $n = strlen($data);
        for ($i = 0; $i < $n; $i++) {
            $buf = ($buf << 8) | ord($data[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= $alpha[($buf >> $bits) & 31];
            }
            $buf &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $out .= $alpha[($buf << (5 - $bits)) & 31];
        }
        return $out;
    }

    /** base32 -> bytes (case, spaces, dashes and padding are ignored; other characters are skipped) */
    public static function base32Decode(string $s): string
    {
        $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $s = strtoupper((string)preg_replace('/[\s=-]/', '', $s));
        $out = '';
        $buf = 0;
        $bits = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $v = strpos($alpha, $s[$i]);
            if ($v === false) {
                continue;
            }
            $buf = ($buf << 5) | $v;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xff);
            }
            $buf &= (1 << $bits) - 1;
        }
        return $out;
    }
}

/**
 * Two-factor authentication per user (table two_factor_auth): a TOTP secret (encrypted with the application key),
 * hashed recovery codes and the last time step used (a code works once).
 *
 *   $setup = TwoFactor::enable($user);            // ['secret' => ..., 'uri' => 'otpauth://...', 'recovery_codes' => [...]]
 *   TwoFactor::confirm($user, $codeFromApp);      // turns it on (the app is set up correctly)
 *   TwoFactor::verify($user, $code);              // a TOTP code or a recovery code (used up)
 *   TwoFactor::disable($user);
 * Login: auth()->attempt() does not log a user with 2FA in; it leaves a pending login in the session
 * (auth()->twoFactorPending()) that auth()->twoFactorChallenge($code) completes.
 */
final class TwoFactor
{
    /** the token ability that marks an API token as created after a 2FA check (middleware '2fa') */
    const VERIFIED = '2fa';

    /** the issuer shown in authenticator apps (null — APP_NAME, else 'phpn') */
    public static ?string $issuer = null;
    /** accepted clock drift in 30-second steps */
    public static int $window = 1;
    public static int $recoveryCodes = 8;
    /** minutes a pending login (password checked, code not yet) stays valid */
    public static int $challengeMinutes = 5;
    /** wrong codes per user per minute */
    public static int $maxAttempts = 5;
    public static string $table = 'two_factor_auth';
    /** @internal */
    public static bool $tableReady = false;

    /** starts the setup: a new secret and recovery codes (2FA is not required until confirm()) */
    public static function enable(Model $user): array
    {
        self::table();
        $secret = Totp::secret();
        $codes = self::newCodes();
        self::forget($user);
        \db()->from(self::$table)->insert([
            'user_id' => $user->id,
            'secret' => Crypt::encrypt($secret),
            'recovery_codes' => json_encode(array_map(fn (string $c) => hash('sha256', $c), $codes)),
            'confirmed_at' => null,
            'last_step' => null,
            'created_at' => URL::now(),
        ]);
        $account = Auth::loginOf($user);
        return ['secret' => $secret, 'uri' => Totp::uri($secret, $account, self::issuer()), 'recovery_codes' => $codes];
    }

    /** finishes the setup with a code from the app; false — wrong code (2FA stays off) */
    public static function confirm(Model $user, string $code): bool
    {
        $row = self::row($user);
        if ($row === null) {
            return false;
        }
        if ($row['confirmed_at'] !== null) {
            return true;
        }
        $step = self::checkTotp($user, $row, $code);
        if ($step === null) {
            return false;
        }
        \db()->from(self::$table)->where('user_id', $user->id)->update(['confirmed_at' => URL::now()]);
        return true;
    }

    /** whether 2FA is on (confirmed) for $user */
    public static function enabled(Model $user): bool
    {
        $row = self::row($user);
        return $row !== null && $row['confirmed_at'] !== null;
    }

    /** turns 2FA off and deletes the secret and recovery codes */
    public static function disable(Model $user): void
    {
        self::table();
        self::forget($user);
    }

    /** checks a TOTP code (each step works once) or a recovery code (used up); throttled per user */
    public static function verify(Model $user, string $code): bool
    {
        $row = self::row($user);
        if ($row === null) {
            return false;
        }
        $key = '2fa:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, self::$maxAttempts)) {
            return false;
        }
        $code = trim($code);
        $ok = preg_match('/^\d[\d\s]*$/', $code) ? self::checkTotp($user, $row, $code) !== null : self::useRecoveryCode($user, $row, $code);
        if (!$ok) {
            RateLimiter::hit($key, 60);
            return false;
        }
        RateLimiter::clear($key);
        return true;
    }

    /** new recovery codes (the old ones stop working); shown once */
    public static function regenerateRecoveryCodes(Model $user): array
    {
        $codes = self::newCodes();
        self::table();
        \db()->from(self::$table)->where('user_id', $user->id)->update(['recovery_codes' => json_encode(array_map(fn (string $c) => hash('sha256', $c), $codes))]);
        return $codes;
    }

    /** how many recovery codes are left */
    public static function remainingRecoveryCodes(Model $user): int
    {
        $row = self::row($user);
        return $row === null ? 0 : count(json_decode((string)$row['recovery_codes'], true) ?? []);
    }

    /** the 2FA secret (base32) of $user, or null */
    public static function secret(Model $user): ?string
    {
        $row = self::row($user);
        return $row === null ? null : Crypt::decrypt((string)$row['secret']);
    }

    /**
     * the '2fa' middleware: users with 2FA on must have passed it — session logins always have (auth()->attempt()
     * asks for the code), API tokens need the '2fa' ability (TwoFactor::VERIFIED) given when the token was created
     */
    public static function middleware(Request $r, callable $next): mixed
    {
        $a = Auth::instance();
        $u = $a->user();
        if ($u === null) {
            return Response::json(['error' => 'Unauthenticated'], 401);
        }
        $t = $a->currentToken();
        if ($t !== null && !in_array(self::VERIFIED, (array)$t['abilities'], true) && self::enabled($u)) {
            return Response::json(['error' => 'Two-factor authentication required', 'two_factor' => true], 403);
        }
        return $next($r);
    }

    private static function checkTotp(Model $user, array $row, string $code): ?int
    {
        $secret = Crypt::decrypt((string)$row['secret']);
        if ($secret === null) {
            return null;
        }
        $last = $row['last_step'] === null ? null : (int)$row['last_step'];
        $step = Totp::verify($secret, $code, self::$window, null, $last);
        if ($step !== null) {
            \db()->from(self::$table)->where('user_id', $user->id)->update(['last_step' => $step]);
        }
        return $step;
    }

    private static function useRecoveryCode(Model $user, array $row, string $code): bool
    {
        $hashes = json_decode((string)$row['recovery_codes'], true) ?? [];
        $h = hash('sha256', strtolower($code));
        $hit = -1;
        foreach ($hashes as $i => $stored) {
            if (hash_equals((string)$stored, $h)) {
                $hit = $i;
            }
        }
        if ($hit < 0 || $row['confirmed_at'] === null) {
            return false;
        }
        unset($hashes[$hit]);
        \db()->from(self::$table)->where('user_id', $user->id)->update(['recovery_codes' => json_encode(array_values($hashes))]);
        return true;
    }

    /** codes like "a1b2c-d3e4f" */
    private static function newCodes(): array
    {
        $out = [];
        for ($i = 0; $i < self::$recoveryCodes; $i++) {
            $h = Security::randomHex(5);
            $out[] = substr($h, 0, 5) . '-' . substr($h, 5);
        }
        return $out;
    }

    private static function issuer(): string
    {
        return self::$issuer ?? ((string)getenv('APP_NAME') ?: 'phpn');
    }

    private static function row(Model $user): ?array
    {
        self::table();
        return \db()->from(self::$table)->where('user_id', $user->id)->first();
    }

    private static function forget(Model $user): void
    {
        \db()->from(self::$table)->where('user_id', $user->id)->delete();
    }

    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable(self::$table)) {
            Schema::create(self::$table, function (Blueprint $t) {
                $t->integer('user_id')->primary();
                $t->text('secret');
                $t->text('recovery_codes');
                $t->integer('confirmed_at')->nullable();
                $t->integer('last_step')->nullable();
                $t->integer('created_at')->nullable();
            });
        }
        self::$tableReady = true;
    }
}
