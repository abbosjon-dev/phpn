<?php
// ext/sodium, the secret-key part: authenticated encryption (crypto_secretbox, the ChaCha20-Poly1305 AEADs,
// AES-256-GCM), crypto_auth (HMAC-SHA-512-256), the XChaCha20 / XSalsa20 streams and the helpers (memcmp,
// base64, hex, padding, increment ...). The ciphers are runtime/mod_crypto.c; results are byte-for-byte those of
// libsodium (tests/cases/89_crypto_sodium*.php). Module 'sodium' in src/Driver.php. Not here: public-key boxes,
// signatures, key exchange, generichash, pwhash, secretstream.

class SodiumException extends \Exception
{
}

/** @internal the length check every function starts with */
function __sodium_len(string $fn, string $value, int $len, int $arg, string $name, string $const): void
{
    if (strlen($value) !== $len) {
        throw new \SodiumException("$fn(): Argument #$arg (\$$name) must be $const bytes long");
    }
}

function sodium_crypto_secretbox(string $message, string $nonce, string $key): string
{
    __sodium_len('sodium_crypto_secretbox', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES');
    __sodium_len('sodium_crypto_secretbox', $key, 32, 3, 'key', 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES');
    return __secretbox(true, $key, $nonce, $message);
}

function sodium_crypto_secretbox_open(string $ciphertext, string $nonce, string $key): string|false
{
    __sodium_len('sodium_crypto_secretbox_open', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES');
    __sodium_len('sodium_crypto_secretbox_open', $key, 32, 3, 'key', 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES');
    return __secretbox(false, $key, $nonce, $ciphertext);
}

function sodium_crypto_secretbox_keygen(): string
{
    return random_bytes(32);
}

/** @internal the AEAD functions: [nonce bytes, constant prefix] by kind */
function __sodium_aead(string $kind, string $fn, bool $encrypt, string $data, string $ad, string $nonce, string $key): string|false
{
    [$nlen, $const] = match ($kind) {
        'xchacha20poly1305_ietf' => [24, 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF'],
        'chacha20poly1305_ietf' => [12, 'SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF'],
        'chacha20poly1305' => [8, 'SODIUM_CRYPTO_AEAD_CHACHA20POLY1305'],
        default => [12, 'SODIUM_CRYPTO_AEAD_AES256GCM'],
    };
    __sodium_len($fn, $nonce, $nlen, 3, 'nonce', $const . '_NPUBBYTES');
    __sodium_len($fn, $key, 32, 4, 'key', $const . '_KEYBYTES');
    return __aead($kind, $encrypt, $key, $nonce, $data, $ad);
}

function sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(string $message, string $additional_data, string $nonce, string $key): string
{
    return __sodium_aead('xchacha20poly1305_ietf', __FUNCTION__, true, $message, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(string $ciphertext, string $additional_data, string $nonce, string $key): string|false
{
    return __sodium_aead('xchacha20poly1305_ietf', __FUNCTION__, false, $ciphertext, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_xchacha20poly1305_ietf_keygen(): string
{
    return random_bytes(32);
}

function sodium_crypto_aead_chacha20poly1305_ietf_encrypt(string $message, string $additional_data, string $nonce, string $key): string
{
    return __sodium_aead('chacha20poly1305_ietf', __FUNCTION__, true, $message, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_chacha20poly1305_ietf_decrypt(string $ciphertext, string $additional_data, string $nonce, string $key): string|false
{
    return __sodium_aead('chacha20poly1305_ietf', __FUNCTION__, false, $ciphertext, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_chacha20poly1305_ietf_keygen(): string
{
    return random_bytes(32);
}

function sodium_crypto_aead_chacha20poly1305_encrypt(string $message, string $additional_data, string $nonce, string $key): string
{
    return __sodium_aead('chacha20poly1305', __FUNCTION__, true, $message, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_chacha20poly1305_decrypt(string $ciphertext, string $additional_data, string $nonce, string $key): string|false
{
    return __sodium_aead('chacha20poly1305', __FUNCTION__, false, $ciphertext, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_chacha20poly1305_keygen(): string
{
    return random_bytes(32);
}

/** AES-256-GCM is portable C here (AES-NI when the CPU has it), so it is always available */
function sodium_crypto_aead_aes256gcm_is_available(): bool
{
    return true;
}

function sodium_crypto_aead_aes256gcm_encrypt(string $message, string $additional_data, string $nonce, string $key): string
{
    return __sodium_aead('aes256gcm', __FUNCTION__, true, $message, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_aes256gcm_decrypt(string $ciphertext, string $additional_data, string $nonce, string $key): string|false
{
    return __sodium_aead('aes256gcm', __FUNCTION__, false, $ciphertext, $additional_data, $nonce, $key);
}

function sodium_crypto_aead_aes256gcm_keygen(): string
{
    return random_bytes(32);
}

/** crypto_auth: HMAC-SHA-512 truncated to 32 bytes */
function sodium_crypto_auth(string $message, string $key): string
{
    __sodium_len('sodium_crypto_auth', $key, 32, 2, 'key', 'SODIUM_CRYPTO_AUTH_KEYBYTES');
    return substr(hash_hmac('sha512', $message, $key, true), 0, 32);
}

function sodium_crypto_auth_verify(string $mac, string $message, string $key): bool
{
    __sodium_len('sodium_crypto_auth_verify', $mac, 32, 1, 'mac', 'SODIUM_CRYPTO_AUTH_BYTES');
    __sodium_len('sodium_crypto_auth_verify', $key, 32, 3, 'key', 'SODIUM_CRYPTO_AUTH_KEYBYTES');
    return hash_equals(substr(hash_hmac('sha512', $message, $key, true), 0, 32), $mac);
}

function sodium_crypto_auth_keygen(): string
{
    return random_bytes(32);
}

function sodium_crypto_stream_xchacha20(int $length, string $nonce, string $key): string
{
    if ($length <= 0) {
        throw new \SodiumException('sodium_crypto_stream_xchacha20(): Argument #1 ($length) must be greater than 0');
    }
    __sodium_len('sodium_crypto_stream_xchacha20', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_STREAM_XCHACHA20_NONCEBYTES');
    __sodium_len('sodium_crypto_stream_xchacha20', $key, 32, 3, 'key', 'SODIUM_CRYPTO_STREAM_XCHACHA20_KEYBYTES');
    return __stream('xchacha20', str_repeat("\0", $length), $nonce, $key, 0);
}

function sodium_crypto_stream_xchacha20_xor(string $message, string $nonce, string $key): string
{
    __sodium_len('sodium_crypto_stream_xchacha20_xor', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_STREAM_XCHACHA20_NONCEBYTES');
    __sodium_len('sodium_crypto_stream_xchacha20_xor', $key, 32, 3, 'key', 'SODIUM_CRYPTO_STREAM_XCHACHA20_KEYBYTES');
    return __stream('xchacha20', $message, $nonce, $key, 0);
}

function sodium_crypto_stream_xchacha20_xor_ic(string $message, string $nonce, int $counter, string $key): string
{
    __sodium_len('sodium_crypto_stream_xchacha20_xor_ic', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_STREAM_XCHACHA20_NONCEBYTES');
    __sodium_len('sodium_crypto_stream_xchacha20_xor_ic', $key, 32, 4, 'key', 'SODIUM_CRYPTO_STREAM_XCHACHA20_KEYBYTES');
    return __stream('xchacha20', $message, $nonce, $key, $counter);
}

function sodium_crypto_stream_xchacha20_keygen(): string
{
    return random_bytes(32);
}

/** crypto_stream: XSalsa20 */
function sodium_crypto_stream(int $length, string $nonce, string $key): string
{
    if ($length <= 0) {
        throw new \SodiumException('sodium_crypto_stream(): Argument #1 ($length) must be greater than 0');
    }
    __sodium_len('sodium_crypto_stream', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_STREAM_NONCEBYTES');
    __sodium_len('sodium_crypto_stream', $key, 32, 3, 'key', 'SODIUM_CRYPTO_STREAM_KEYBYTES');
    return __stream('xsalsa20', str_repeat("\0", $length), $nonce, $key, 0);
}

function sodium_crypto_stream_xor(string $message, string $nonce, string $key): string
{
    __sodium_len('sodium_crypto_stream_xor', $nonce, 24, 2, 'nonce', 'SODIUM_CRYPTO_STREAM_NONCEBYTES');
    __sodium_len('sodium_crypto_stream_xor', $key, 32, 3, 'key', 'SODIUM_CRYPTO_STREAM_KEYBYTES');
    return __stream('xsalsa20', $message, $nonce, $key, 0);
}

function sodium_crypto_stream_keygen(): string
{
    return random_bytes(32);
}

/** 0 when equal, -1 otherwise; the time does not depend on where they differ */
function sodium_memcmp(string $string1, string $string2): int
{
    if (strlen($string1) !== strlen($string2)) {
        throw new \SodiumException('sodium_memcmp(): Argument #1 ($string1) and argument #2 ($string2) must have the same length');
    }
    return hash_equals($string1, $string2) ? 0 : -1;
}

/** compares two little-endian numbers of the same length: -1, 0, 1 */
function sodium_compare(string $string1, string $string2): int
{
    if (strlen($string1) !== strlen($string2)) {
        throw new \SodiumException('sodium_compare(): Argument #1 ($string1) and argument #2 ($string2) must have the same length');
    }
    $gt = 0;
    $eq = 1;
    for ($i = strlen($string1) - 1; $i >= 0; $i--) {
        $x1 = ord($string1[$i]);
        $x2 = ord($string2[$i]);
        $gt |= (($x2 - $x1) >> 8) & $eq;
        $eq &= (($x2 ^ $x1) - 1) >> 8;
    }
    return ($gt & 1) * 2 + ($eq & 1) - 1;
}

/** the string as a little-endian number, plus one (wraps around) */
function sodium_increment(string &$string): void
{
    $c = 1;
    $n = strlen($string);
    for ($i = 0; $i < $n; $i++) {
        $c += ord($string[$i]);
        $string[$i] = chr($c & 0xff);
        $c >>= 8;
    }
}

/** $string1 += $string2 (little-endian numbers of the same length, modulo 2^(8 * length)) */
function sodium_add(string &$string1, string $string2): void
{
    if (strlen($string1) !== strlen($string2)) {
        throw new \SodiumException('sodium_add(): Argument #1 ($string1) and argument #2 ($string2) must have the same length');
    }
    $c = 0;
    $n = strlen($string1);
    for ($i = 0; $i < $n; $i++) {
        $c += ord($string1[$i]) + ord($string2[$i]);
        $string1[$i] = chr($c & 0xff);
        $c >>= 8;
    }
}

/** PHP strings cannot be wiped in place: the variable becomes null (as in ext/sodium) */
function sodium_memzero(string &$string): void
{
    $string = null;
}

function sodium_bin2hex(string $string): string
{
    return bin2hex($string);
}

function sodium_hex2bin(string $string, string $ignore = ''): string
{
    $out = '';
    $n = strlen($string);
    $acc = -1;
    for ($i = 0; $i < $n; $i++) {
        $c = $string[$i];
        $v = strpos('0123456789abcdef', strtolower($c));
        if ($v === false || !ctype_xdigit($c)) {
            if ($acc < 0 && $ignore !== '' && str_contains($ignore, $c)) {
                continue;
            }
            break;
        }
        if ($acc < 0) {
            $acc = $v * 16;
        } else {
            $out .= chr($acc | $v);
            $acc = -1;
        }
    }
    if ($acc >= 0 || $i !== $n) {
        throw new \SodiumException('sodium_hex2bin(): Argument #1 ($string) must be a valid hexadecimal string');
    }
    return $out;
}

/** @internal the alphabet of a SODIUM_BASE64_VARIANT_* id (1, 3, 5, 7), null for another id */
function __sodium_b64(int $id): ?string
{
    return match ($id) {
        1, 3 => 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/',
        5, 7 => 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_',
        default => null,
    };
}

function sodium_bin2base64(string $string, int $id): string
{
    if (__sodium_b64($id) === null) {
        throw new \SodiumException('sodium_bin2base64(): Argument #2 ($id) must be a valid base64 variant identifier');
    }
    $b = base64_encode($string);
    if ($id >= 5) {
        $b = strtr($b, '+/', '-_');
    }
    return ($id & 2) ? rtrim($b, '=') : $b;
}

/** libsodium's decoder: strict about padding (variants 1 and 5 need it, 3 and 7 refuse it) and unused bits */
function sodium_base642bin(string $string, int $id, string $ignore = ''): string
{
    $alphabet = __sodium_b64($id);
    if ($alphabet === null) {
        throw new \SodiumException('sodium_base642bin(): Argument #2 ($id) must be a valid base64 variant identifier');
    }
    $bad = static fn () => new \SodiumException('sodium_base642bin(): Argument #1 ($string) must be a valid base64 string');
    $n = strlen($string);
    $acc = $bits = 0;
    $out = '';
    $i = 0;
    for (; $i < $n; $i++) {
        $c = $string[$i];
        $d = strpos($alphabet, $c);
        if ($d === false) {
            if ($ignore !== '' && str_contains($ignore, $c)) {
                continue;
            }
            break;
        }
        $acc = (($acc << 6) | $d) & 0xffff;
        $bits += 6;
        if ($bits >= 8) {
            $bits -= 8;
            $out .= chr(($acc >> $bits) & 0xff);
        }
    }
    if ($bits > 4 || ($acc & ((1 << $bits) - 1)) !== 0) {
        throw $bad();
    }
    if (($id & 2) === 0) {
        for ($pad = $bits >> 1; $pad > 0; $i++) {
            if ($i >= $n) {
                throw $bad();
            }
            if ($string[$i] === '=') {
                $pad--;
            } elseif ($ignore === '' || !str_contains($ignore, $string[$i])) {
                throw $bad();
            }
        }
    }
    while ($i < $n && $ignore !== '' && str_contains($ignore, $string[$i])) {
        $i++;
    }
    if ($i !== $n) {
        throw $bad();
    }
    return $out;
}

/** ISO/IEC 7816-4 padding to a multiple of $block_size */
function sodium_pad(string $string, int $block_size): string
{
    if ($block_size <= 0) {
        throw new \SodiumException('sodium_pad(): Argument #2 ($block_size) must be greater than 0');
    }
    return $string . "\x80" . str_repeat("\0", $block_size - 1 - strlen($string) % $block_size);
}

function sodium_unpad(string $string, int $block_size): string
{
    if ($block_size <= 0) {
        throw new \SodiumException('sodium_unpad(): Argument #2 ($block_size) must be greater than 0');
    }
    $n = strlen($string);
    if ($n < $block_size) {
        throw new \SodiumException('sodium_unpad(): Argument #1 ($string) must be at least as long as the block size');
    }
    for ($i = $n - 1; $i >= $n - $block_size; $i--) {
        if ($string[$i] === "\x80") {
            return substr($string, 0, $i);
        }
        if ($string[$i] !== "\0") {
            break;
        }
    }
    throw new \SodiumException('invalid padding');
}
