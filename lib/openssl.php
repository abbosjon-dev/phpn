<?php
// ext/openssl, the symmetric part: openssl_encrypt() / openssl_decrypt() with AES (aes-128/192/256 in ecb, cbc,
// ctr and gcm mode), openssl_cipher_iv_length(), openssl_cipher_key_length(), openssl_random_pseudo_bytes(),
// openssl_digest(). Same results, warnings and key / IV handling as PHP with OpenSSL (tests/cases/89_crypto_openssl*.php);
// the ciphers are runtime/mod_crypto.c. Module 'openssl' in src/Driver.php. Not here: keys, certificates, signatures.

/** @internal [mode, key bytes, iv bytes] of a supported cipher, null for any other */
function __openssl_cipher(string $cipher_algo): ?array
{
    if (!preg_match('/^aes-(128|192|256)-(ecb|cbc|ctr|gcm)$/', strtolower($cipher_algo), $m)) {
        return null;
    }
    return [$m[2], intdiv((int)$m[1], 8), match ($m[2]) { 'ecb' => 0, 'gcm' => 12, default => 16 }];
}

/** @internal PHP's key and IV rules: [key, iv] or null (a warning was given) */
function __openssl_prepare(string $fn, array $c, string $passphrase, string $iv, bool $encrypt): ?array
{
    [$mode, $klen, $ivlen] = $c;
    if ($encrypt && $iv === '' && $ivlen > 0 && $mode !== 'gcm') {
        __warn_caller("$fn(): Using an empty Initialization Vector (iv) is potentially insecure and not recommended");
    }
    if ($mode === 'gcm') {
        if ($iv === '') {
            __warn_caller("$fn(): Setting of IV length for AEAD mode failed");
            return null;
        }
    } elseif (strlen($iv) !== $ivlen) {
        if ($iv !== '' && strlen($iv) < $ivlen) {
            __warn_caller("$fn(): IV passed is only " . strlen($iv) . " bytes long, cipher expects an IV of precisely $ivlen bytes, padding with \\0");
        } elseif ($iv !== '') {
            __warn_caller("$fn(): IV passed is " . strlen($iv) . " bytes long which is longer than the $ivlen expected by selected cipher, truncating");
        }
        $iv = substr(str_pad($iv, $ivlen, "\0"), 0, $ivlen);
    }
    $key = substr(str_pad($passphrase, $klen, "\0"), 0, $klen);
    return [$key, $iv];
}

function openssl_encrypt(string $data, string $cipher_algo, string $passphrase, int $options = 0, string $iv = '', &$tag = null, ?string $aad = '', int $tag_length = 16): string|false
{
    $c = __openssl_cipher($cipher_algo);
    if ($c === null) {
        __warn_caller('openssl_encrypt(): Unknown cipher algorithm');
        return false;
    }
    $withTag = func_num_args() >= 6;
    $p = __openssl_prepare('openssl_encrypt', $c, $passphrase, $iv, true);
    if ($p === null) {
        return false;
    }
    [$key, $iv] = $p;
    if ($c[0] === 'gcm') {
        $out = __aes_gcm(true, $key, $iv, $data, (string)$aad, '');
        if (!$withTag) {
            __warn_caller('openssl_encrypt(): A tag should be provided when using AEAD mode');
            return false;
        }
        if ($tag_length < 1 || $tag_length > 16) {
            __warn_caller('openssl_encrypt(): Retrieving verification tag failed');
            return false;
        }
        $tag = substr($out, -16, $tag_length);
        $out = substr($out, 0, -16);
    } else {
        $out = __aes($c[0], true, $key, $iv, $data, ($options & OPENSSL_ZERO_PADDING) === 0);
        if ($out === false) {
            return false;
        }
        if ($withTag) {
            $tag = null;
        }
    }
    return ($options & OPENSSL_RAW_DATA) ? $out : base64_encode($out);
}

function openssl_decrypt(string $data, string $cipher_algo, string $passphrase, int $options = 0, string $iv = '', ?string $tag = null, ?string $aad = ''): string|false
{
    $c = __openssl_cipher($cipher_algo);
    if ($c === null) {
        __warn_caller('openssl_decrypt(): Unknown cipher algorithm');
        return false;
    }
    if (($options & OPENSSL_RAW_DATA) === 0) {
        $data = (string)base64_decode($data);
    }
    $p = __openssl_prepare('openssl_decrypt', $c, $passphrase, $iv, false);
    if ($p === null) {
        return false;
    }
    [$key, $iv] = $p;
    if ($tag !== null && $tag !== '' && $c[0] !== 'gcm') {
        __warn_caller('openssl_decrypt(): The tag cannot be used because the cipher algorithm does not support AEAD');
    }
    if ($c[0] === 'gcm') {
        if ($tag !== null && strlen($tag) > 16) {
            __warn_caller('openssl_decrypt(): Setting tag for AEAD cipher decryption failed');
            return false;
        }
        return __aes_gcm(false, $key, $iv, $data, (string)$aad, (string)$tag);
    }
    if ($data === '' && $c[0] !== 'ctr') {
        return false;
    }
    return __aes($c[0], false, $key, $iv, $data, ($options & OPENSSL_ZERO_PADDING) === 0);
}

function openssl_cipher_iv_length(string $cipher_algo): int|false
{
    if ($cipher_algo === '') {
        throw new \ValueError('openssl_cipher_iv_length(): Argument #1 ($cipher_algo) must not be empty');
    }
    $c = __openssl_cipher($cipher_algo);
    if ($c === null) {
        __warn_caller('openssl_cipher_iv_length(): Unknown cipher algorithm');
        return false;
    }
    return $c[2];
}

function openssl_cipher_key_length(string $cipher_algo): int|false
{
    if ($cipher_algo === '') {
        throw new \ValueError('openssl_cipher_key_length(): Argument #1 ($cipher_algo) must not be empty');
    }
    $c = __openssl_cipher($cipher_algo);
    if ($c === null) {
        __warn_caller('openssl_cipher_key_length(): Unknown cipher algorithm');
        return false;
    }
    return $c[1];
}

/** the ciphers this build has (OpenSSL itself has many more) */
function openssl_get_cipher_methods(bool $aliases = false): array
{
    $out = [];
    foreach (['128', '192', '256'] as $bits) {
        foreach (['cbc', 'ctr', 'ecb', 'gcm'] as $mode) {
            $out[] = "aes-$bits-$mode";
        }
    }
    return $out;
}

function openssl_random_pseudo_bytes(int $length, &$strong_result = null): string
{
    if ($length < 1) {
        throw new \ValueError('openssl_random_pseudo_bytes(): Argument #1 ($length) must be greater than 0');
    }
    $strong_result = true;
    return random_bytes($length);
}

function openssl_digest(string $data, string $digest_algo, bool $binary = false): string|false
{
    $algo = strtolower($digest_algo);
    if (!in_array($algo, ['md5', 'sha1', 'sha256', 'sha384', 'sha512'], true)) {
        __warn_caller('openssl_digest(): Unknown digest algorithm');
        return false;
    }
    return hash($algo, $data, $binary);
}

/** OpenSSL's error queue is not kept */
function openssl_error_string(): string|false
{
    return false;
}
