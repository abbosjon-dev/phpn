<?php
// phpn: password_hash(), password_verify(), password_needs_rehash(), password_get_info(), password_algos().
// bcrypt ($2y$) through crypt() (runtime/third_party/crypt_blowfish.h) — hashes are interchangeable with PHP's.
// Argon2 (PASSWORD_ARGON2I / PASSWORD_ARGON2ID) is not available: the runtime has no libsodium / libargon2;
// password_hash() throws a ValueError for it, password_verify() returns false for Argon2 hashes.

/** bcrypt hash: password_hash($password, PASSWORD_DEFAULT) or password_hash($p, PASSWORD_BCRYPT, ['cost' => 12]) */
function password_hash(string $password, string|int|null $algo, array $options = []): string
{
    $algo = __password_algo($algo);
    if ($algo === 'argon2i' || $algo === 'argon2id') {
        throw new \ValueError('password_hash(): Argon2 is not supported by phpn (no libsodium in the runtime); use PASSWORD_DEFAULT or PASSWORD_BCRYPT');
    }
    if ($algo !== '2y') {
        throw new \ValueError('password_hash(): Argument #2 ($algo) must be a valid password hashing algorithm');
    }
    if (isset($options['salt'])) {
        trigger_error('password_hash(): The "salt" option has been ignored, since providing a custom salt is no longer supported', E_USER_WARNING);
    }
    $cost = (int)($options['cost'] ?? PASSWORD_BCRYPT_DEFAULT_COST);
    if ($cost < 4 || $cost > 31) {
        throw new \ValueError("Invalid bcrypt cost parameter specified: $cost");
    }
    if (str_contains($password, "\0")) {
        throw new \ValueError('Bcrypt password must not contain null character');
    }
    // 16 random bytes in bcrypt's base64 alphabet (./A-Za-z0-9) -> 22 salt characters
    $salt = substr(strtr(base64_encode(random_bytes(16)),
        'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/',
        './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'), 0, 22);
    $hash = crypt($password, sprintf('$2y$%02d$', $cost) . $salt);
    if (strlen($hash) !== 60) {
        throw new \Error('password_hash(): bcrypt failed');
    }
    return $hash;
}

/** true if $password matches $hash (bcrypt $2y$ / $2a$ / $2b$); the comparison is constant-time */
function password_verify(string $password, string $hash): bool
{
    if (!preg_match('/^\$2[abxy]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $hash)) {
        return false;
    }
    $check = crypt($password, $hash);
    return strlen($check) === 60 && hash_equals($hash, $check);
}

/** true when $hash was made with another algorithm or cost (rehash it after a successful login) */
function password_needs_rehash(string $hash, string|int|null $algo, array $options = []): bool
{
    $algo = __password_algo($algo);
    $info = password_get_info($hash);
    if ($info['algo'] !== $algo) {
        return true;
    }
    if ($algo === '2y') {
        return $info['options']['cost'] !== (int)($options['cost'] ?? PASSWORD_BCRYPT_DEFAULT_COST);
    }
    return false;
}

/** ['algo' => '2y', 'algoName' => 'bcrypt', 'options' => ['cost' => 10]] */
function password_get_info(string $hash): array
{
    if (strlen($hash) === 60 && preg_match('/^\$2y\$(\d\d)\$/', $hash, $m)) {
        return ['algo' => '2y', 'algoName' => 'bcrypt', 'options' => ['cost' => (int)$m[1]]];
    }
    if (preg_match('/^\$(argon2id?)\$v=\d+\$m=(\d+),t=(\d+),p=(\d+)\$/', $hash, $m)) {
        return ['algo' => $m[1], 'algoName' => $m[1], 'options' => ['memory_cost' => (int)$m[2], 'time_cost' => (int)$m[3], 'threads' => (int)$m[4]]];
    }
    return ['algo' => null, 'algoName' => 'unknown', 'options' => []];
}

/** algorithms password_hash() supports in phpn (PHP also lists argon2i / argon2id when built with them) */
function password_algos(): array
{
    return ['2y'];
}

/** @internal null / 1 / '2y' -> '2y'; 2 / 3 -> argon2i / argon2id (legacy integer constants) */
function __password_algo(string|int|null $algo): string
{
    return match (true) {
        $algo === null, $algo === 1, $algo === '1' => '2y',
        $algo === 2 => 'argon2i',
        $algo === 3 => 'argon2id',
        default => (string)$algo,
    };
}
