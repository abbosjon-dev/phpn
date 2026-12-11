<?php
// phpn: encryption and signatures with the application key (APP_KEY) — docs/server/security.md
//
//   $e = Encrypter::fromEnv();                       // APP_KEY (+ APP_PREVIOUS_KEYS for key rotation)
//   $token = $e->encrypt('secret', 'users.totp');    // "v2:..." — XChaCha20-Poly1305, bound to a context
//   $e->decrypt($token, 'users.totp');               // 'secret' (DecryptException when changed or another key)
//   $e->needsRotation($token);                       // made with a previous key: store $e->rotate($token, ...)
//   $cookie = $e->sign('42', 'cookie:remember');     // "42.<mac>"; $e->unsign($cookie, 'cookie:remember') -> '42'
//   $url = $e->signUrl('/unsubscribe?id=7', time() + 3600);   $e->verifyUrl($url)
//   Crypt::encrypt('x') / Crypt::decrypt($token)    // the same with the application's encrypter
//   AppKey::generate()                               // "base64:..." (phpn key:generate writes it to .env)
//
// Module 'crypt' in src/Driver.php (needs 'sodium': lib/sodium.php, runtime/mod_crypto.c).

namespace Phpn;

/** decrypt(): the payload was changed, is not a payload, or was made with a key that is not configured */
class DecryptException extends \RuntimeException
{
}

/** The application key: APP_KEY ("base64:" + 32 random bytes) and the keys it replaced (APP_PREVIOUS_KEYS) */
final class AppKey
{
    /** a new key in the format APP_KEY takes: "base64:" + 32 random bytes */
    public static function generate(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /** the raw key of an APP_KEY value ("base64:..." is decoded, anything else is used as it is) */
    public static function decode(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, 'base64:')) {
            $raw = base64_decode(substr($value, 7), true);
            if (!is_string($raw) || $raw === '') {
                throw new \InvalidArgumentException('APP_KEY: "base64:" is not followed by base64 data (phpn key:generate makes a key)');
            }
            return $raw;
        }
        if ($value === '') {
            throw new \InvalidArgumentException('APP_KEY is empty (phpn key:generate makes a key)');
        }
        return $value;
    }

    /** APP_KEY from the environment, or null when it is not set */
    public static function current(): ?string
    {
        $v = getenv('APP_KEY');
        return $v === false || trim($v) === '' ? null : trim($v);
    }

    /** APP_PREVIOUS_KEYS: the keys APP_KEY replaced, comma-separated, newest first (still accepted for decrypting) */
    public static function previous(): array
    {
        $v = (string)getenv('APP_PREVIOUS_KEYS');
        return array_values(array_filter(array_map('trim', explode(',', $v)), fn (string $k) => $k !== ''));
    }

    /**
     * writes APP_KEY=<key> into a .env file (created when missing); an APP_KEY line that has a value is kept unless
     * $replace. With $rotate the old key moves to the front of APP_PREVIOUS_KEYS. Returns the key now in the file.
     */
    public static function writeEnv(string $file, ?string $key = null, bool $replace = false, bool $rotate = false): string
    {
        $text = is_file($file) ? (string)file_get_contents($file) : '';
        $old = preg_match('/^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=[ \t]*["\']?([^"\'\r\n#]*)/m', $text, $m) ? trim($m[1]) : '';
        if ($old !== '' && !$replace && !$rotate) {
            return $old;
        }
        $key ??= self::generate();
        $text = self::setLine($text, 'APP_KEY', $key);
        if ($rotate && $old !== '') {
            $prev = preg_match('/^[ \t]*(?:export[ \t]+)?APP_PREVIOUS_KEYS[ \t]*=[ \t]*["\']?([^"\'\r\n#]*)/m', $text, $p) ? trim($p[1]) : '';
            $text = self::setLine($text, 'APP_PREVIOUS_KEYS', $old . ($prev !== '' ? ",$prev" : ''));
        }
        if (file_put_contents($file, $text) === false) {
            throw new \RuntimeException("cannot write $file");
        }
        @chmod($file, 0600);
        return $key;
    }

    private static function setLine(string $text, string $name, string $value): string
    {
        $re = '/^[ \t]*(?:export[ \t]+)?' . $name . '[ \t]*=.*$/m';
        if (preg_match($re, $text)) {
            return (string)preg_replace_callback($re, fn () => "$name=$value", $text, 1);
        }
        return $text . ($text !== '' && !str_ends_with($text, "\n") ? "\n" : '') . "$name=$value\n";
    }
}

/**
 * Authenticated encryption and signatures with an application key, with key rotation.
 *
 * Payload "v2:" + base64url(key id (4) . nonce (24) . XChaCha20-Poly1305 ciphertext and tag): the key id says which
 * key made it, the associated data binds it to a context (e.g. "users.totp_secret"), so a value copied into another
 * column or cookie does not decrypt. The encryption and signing keys are derived from the application key (HMAC-SHA-256).
 * "v1." payloads (HMAC-SHA-256 in counter mode, the format of the earlier Phpn\Crypt) still decrypt and report
 * needsRotation().
 */
final class Encrypter
{
    /** @var list<array{enc: string, mac: string, id: string, raw: string}> the current key first, then the previous ones */
    private array $keys = [];

    /** @param list<string> $previousKeys keys that are still accepted for decrypt() / unsign(), newest first */
    public function __construct(string $key, array $previousKeys = [])
    {
        foreach (array_merge([$key], $previousKeys) as $k) {
            $raw = AppKey::decode($k);
            $this->keys[] = ['enc' => hash_hmac('sha256', 'phpn:encrypt', $raw, true), 'mac' => hash_hmac('sha256', 'phpn:sign', $raw, true),
                'id' => substr(hash_hmac('sha256', 'phpn:key-id', $raw, true), 0, 4), 'raw' => $raw];
        }
    }

    /** APP_KEY and APP_PREVIOUS_KEYS from the environment; throws when APP_KEY is not set */
    public static function fromEnv(): self
    {
        $key = AppKey::current();
        if ($key === null) {
            throw new \RuntimeException('APP_KEY is not set: run `phpn key:generate` (or set APP_KEY=base64:... in the environment)');
        }
        return new self($key, AppKey::previous());
    }

    public function encrypt(string $value, string $context = ''): string
    {
        $k = $this->keys[0];
        $nonce = random_bytes(24);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, self::ad($k['id'], $context), $nonce, $k['enc']);
        return 'v2:' . self::b64($k['id'] . $nonce . $ct);
    }

    /** the plain text; DecryptException when the payload was changed, has another context or another key made it */
    public function decrypt(string $payload, string $context = ''): string
    {
        $v = $this->tryDecrypt($payload, $context);
        if ($v === null) {
            throw new DecryptException('The payload is invalid or was encrypted with a key that is not configured');
        }
        return $v;
    }

    /** decrypt(), with null instead of an exception */
    public function tryDecrypt(string $payload, string $context = ''): ?string
    {
        if (str_starts_with($payload, 'v1.')) {
            return $this->decryptV1($payload);
        }
        $raw = str_starts_with($payload, 'v2:') ? self::unb64(substr($payload, 3)) : null;
        if ($raw === null || strlen($raw) < 44) {
            return null;
        }
        $id = substr($raw, 0, 4);
        foreach ($this->keys as $k) {
            if (hash_equals($k['id'], $id)) {
                $p = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, 28), self::ad($id, $context), substr($raw, 4, 24), $k['enc']);
                if ($p !== false) {
                    return $p;
                }
            }
        }
        return null;
    }

    /** whether $value looks like a payload of encrypt() (to tell encrypted values from plain ones in old data) */
    public static function isPayload(string $value): bool
    {
        return (bool)preg_match('/^v2:[A-Za-z0-9_-]{59,}$/', $value) || (bool)preg_match('#^v1\.[A-Za-z0-9+/]{64,}={0,2}$#', $value);
    }

    /** whether the payload was made with a previous key or an older format: store rotate($payload) instead */
    public function needsRotation(string $payload): bool
    {
        $raw = str_starts_with($payload, 'v2:') ? self::unb64(substr($payload, 3)) : null;
        return $raw === null || !hash_equals($this->keys[0]['id'], substr($raw, 0, 4));
    }

    /** the payload encrypted again with the current key */
    public function rotate(string $payload, string $context = ''): string
    {
        return $this->encrypt($this->decrypt($payload, $context), $context);
    }

    /** "$value.<signature>": HMAC-SHA-256 over the purpose and the value (cookies, hidden fields, tokens in links) */
    public function sign(string $value, string $purpose = ''): string
    {
        return $value . '.' . self::b64(hash_hmac('sha256', "$purpose|$value", $this->keys[0]['mac'], true));
    }

    /** the value of a sign() result, or null when the signature is wrong (any configured key is accepted) */
    public function unsign(string $signed, string $purpose = ''): ?string
    {
        $dot = strrpos($signed, '.');
        if ($dot === false) {
            return null;
        }
        $value = substr($signed, 0, $dot);
        $sig = substr($signed, $dot + 1);
        foreach ($this->keys as $k) {
            if (hash_equals(self::b64(hash_hmac('sha256', "$purpose|$value", $k['mac'], true)), $sig)) {
                return $value;
            }
        }
        return null;
    }

    /**
     * $url with "expires" (when $expiresAt is given) and "signature" query parameters. The signature covers the path
     * and every query parameter, not the scheme and host, so the same link works behind any domain.
     */
    public function signUrl(string $url, ?int $expiresAt = null): string
    {
        [$base, $path, $query] = self::splitUrl($url);
        unset($query['signature']);
        if ($expiresAt !== null) {
            $query['expires'] = (string)$expiresAt;
        }
        $query['signature'] = self::b64(hash_hmac('sha256', self::urlData($path, $query), $this->keys[0]['mac'], true));
        return $base . '?' . http_build_query($query);
    }

    /** whether $url carries a valid signature that has not expired ($now: the time, default time()) */
    public function verifyUrl(string $url, ?int $now = null): bool
    {
        [, $path, $query] = self::splitUrl($url);
        $sig = $query['signature'] ?? null;
        unset($query['signature']);
        if (!is_string($sig)) {
            return false;
        }
        $ok = false;
        foreach ($this->keys as $k) {
            $ok = $ok || hash_equals(self::b64(hash_hmac('sha256', self::urlData($path, $query), $k['mac'], true)), $sig);
        }
        return $ok && (!isset($query['expires']) || (int)$query['expires'] >= ($now ?? time()));
    }

    /** a key derived for another purpose (32 bytes), e.g. to sign session ids with something other than the key itself */
    public function deriveKey(string $purpose): string
    {
        return hash_hmac('sha256', "phpn:derive:$purpose", $this->keys[0]['raw'], true);
    }

    private static function ad(string $id, string $context): string
    {
        return "phpn:v2:$id:$context";
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} [the URL without its query, the path, the query] */
    private static function splitUrl(string $url): array
    {
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $url = substr($url, 0, $hash);
        }
        [$base, $qs] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($qs, $query);
        $path = (string)(parse_url($base, PHP_URL_PATH) ?? '');
        return [$base, '/' . ltrim($path, '/'), $query];
    }

    private static function urlData(string $path, array $query): string
    {
        ksort($query);
        return 'phpn-url|' . $path . '?' . http_build_query($query);
    }

    /** the format of phpn before 0.9 (lib/AuthExtra.php): HMAC-SHA-256 counter mode + HMAC-SHA-256 tag */
    private function decryptV1(string $data): ?string
    {
        $raw = base64_decode(substr($data, 3), true);
        if (!is_string($raw) || strlen($raw) < 48) {
            return null;
        }
        $nonce = substr($raw, 0, 16);
        $ct = substr($raw, 16, strlen($raw) - 48);
        foreach ($this->keys as $k) {
            if (!hash_equals(hash_hmac('sha256', $nonce . $ct, hash_hmac('sha256', 'phpn-crypt-mac', $k['raw'], true), true), substr($raw, -32))) {
                continue;
            }
            $key = hash_hmac('sha256', 'phpn-crypt-enc', $k['raw'], true);
            $out = '';
            for ($block = 0; $block * 32 < strlen($ct); $block++) {
                $out .= substr($ct, $block * 32, 32) ^ substr(hash_hmac('sha256', $nonce . $block, $key, true), 0, min(32, strlen($ct) - $block * 32));
            }
            return $out;
        }
        return null;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
            return null;
        }
        $raw = base64_decode(strtr($s, '-_', '+/'), true);
        return is_string($raw) ? $raw : null;
    }
}

/**
 * The application's encrypter: APP_KEY and APP_PREVIOUS_KEYS (on a Phpn\Server with a database and no APP_KEY, the
 * key Security::key() keeps in the database). Crypt::use($encrypter) replaces it (tests).
 */
final class Crypt
{
    private static ?Encrypter $encrypter = null;
    private static string $forKey = '';

    public static function use(?Encrypter $encrypter): void
    {
        self::$encrypter = $encrypter;
        self::$forKey = $encrypter === null ? '' : "\0set";
    }

    public static function encrypter(): Encrypter
    {
        if (self::$forKey === "\0set" && self::$encrypter !== null) {
            return self::$encrypter;
        }
        $key = class_exists('Phpn\\Security') ? (string)\call_user_func(['Phpn\\Security', 'key']) : (AppKey::current() ?? '');
        if (self::$encrypter === null || self::$forKey !== $key) {
            // Security::key() is the raw key (random bytes when it was generated): passed as "base64:..." so that
            // AppKey::decode() does not trim a leading or trailing space, tab or NUL byte off it
            self::$encrypter = $key === '' ? Encrypter::fromEnv() : new Encrypter('base64:' . base64_encode($key), AppKey::previous());
            self::$forKey = $key;
        }
        return self::$encrypter;
    }

    /** "v2:..." (see Encrypter::encrypt()) */
    public static function encrypt(string $value, string $context = ''): string
    {
        return self::encrypter()->encrypt($value, $context);
    }

    /** the plain text, or null when the data was changed or made with a key that is not configured */
    public static function decrypt(string $payload, string $context = ''): ?string
    {
        return self::encrypter()->tryDecrypt($payload, $context);
    }

    /** encrypt() under Laravel's name */
    public static function encryptString(string $value): string
    {
        return self::encrypter()->encrypt($value);
    }

    /** decrypt() that throws DecryptException, under Laravel's name */
    public static function decryptString(string $payload): string
    {
        return self::encrypter()->decrypt($payload);
    }

    public static function sign(string $value, string $purpose = ''): string
    {
        return self::encrypter()->sign($value, $purpose);
    }

    public static function unsign(string $signed, string $purpose = ''): ?string
    {
        return self::encrypter()->unsign($signed, $purpose);
    }
}
