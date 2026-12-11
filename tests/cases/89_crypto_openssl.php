<?php
// openssl_encrypt() / openssl_decrypt() with AES (lib/openssl.php, runtime/mod_crypto.c): NIST and FIPS-197 test
// vectors, GCM with tags of every length and IVs of any length, PKCS#7 padding, base64 / raw output, and PHP's
// warnings for unknown ciphers, short / long / empty IVs and missing tags.

$h = fn (string $hex): string => hex2bin(str_replace(' ', '', $hex));
$raw = OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING;

// FIPS-197 appendix C (one block, ECB)
$pt = $h('00112233445566778899aabbccddeeff');
foreach (['aes-128-ecb' => '000102030405060708090a0b0c0d0e0f', 'aes-192-ecb' => '000102030405060708090a0b0c0d0e0f1011121314151617',
    'aes-256-ecb' => '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f'] as $c => $key) {
    $ct = openssl_encrypt($pt, $c, $h($key), $raw);
    echo "$c: ", bin2hex($ct), ' ', bin2hex(openssl_decrypt($ct, $c, $h($key), $raw)), "\n";
}

// SP 800-38A F.2 (CBC) and F.5 (CTR), AES-256
$k256 = $h('603deb1015ca71be2b73aef0857d77811f352c073b6108d72d9810a30914dff4');
$p4 = $h('6bc1bee22e409f96e93d7e117393172aae2d8a571e03ac9c9eb76fac45af8e5130c81c46a35ce411e5fbc1191a0a52eff69f2445df4f9b17ad2b417be66c3710');
$cbc = openssl_encrypt($p4, 'aes-256-cbc', $k256, $raw, $h('000102030405060708090a0b0c0d0e0f'));
echo "cbc: ", bin2hex($cbc), "\n";
echo "  first block f58c4c04...: ", var_export(str_starts_with(bin2hex($cbc), 'f58c4c04d6e5f1ba779eabfb5f7bfbd6'), true), "\n";
$ctr = openssl_encrypt($p4, 'aes-256-ctr', $k256, OPENSSL_RAW_DATA, $h('f0f1f2f3f4f5f6f7f8f9fafbfcfdfeff'));
echo "ctr: ", bin2hex($ctr), "\n";
var_dump(openssl_decrypt($ctr, 'aes-256-ctr', $k256, OPENSSL_RAW_DATA, $h('f0f1f2f3f4f5f6f7f8f9fafbfcfdfeff')) === $p4);

// GCM: NIST test cases 13-18 (AES-256)
$gk = $h('feffe9928665731c6d6a8f9467308308feffe9928665731c6d6a8f9467308308');
$gp = $h('d9313225f88406e5a55909c5aff5269a86a7a9531534f7da2e4c303d8a318a721c3c0c95956809532fcf0e2449a6b525b16aedf5aa0de657ba637b39');
$ga = $h('feedfacedeadbeeffeedfacedeadbeefabaddad2');
$cases = [
    [str_repeat("\0", 32), '', '', str_repeat('00', 12)],
    [str_repeat("\0", 32), str_repeat("\0", 16), '', str_repeat('00', 12)],
    [$gk, $gp, $ga, 'cafebabefacedbaddecaf888'],
    [$gk, $gp, $ga, 'cafebabefacedbad'],
    [$gk, $gp, $ga, '9313225df88406e555909c5aff5269aa6a7a9538534f7da1e4c303d2a318a728c3c0c95156809539fcf0e2429a6b525416aedbf5a0de6a57a637b39b'],
];
foreach ($cases as $i => [$key, $p, $a, $iv]) {
    $ct = openssl_encrypt($p, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $h($iv), $tag, $a);
    echo "gcm $i: ", bin2hex($ct), ' tag ', bin2hex($tag), "\n";
    var_dump(openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $h($iv), $tag, $a) === $p);
}
echo "  test case 16 tag: ", var_export(bin2hex(openssl_encrypt($gp, 'aes-256-gcm', $gk, 1, $h('cafebabefacedbaddecaf888'), $t, $ga) ? $t : '') === '76fc6ece0f4e1768cddf8853bb2d551b', true), "\n";
// tags of 1..16 bytes, wrong tags and associated data
$k = str_repeat('k', 32);
foreach ([1, 4, 8, 12, 15, 16] as $len) {
    $ct = openssl_encrypt('attack at dawn', 'aes-128-gcm', $k, 0, 'nonce-123456', $tag, 'hdr', $len);
    echo "tag $len: $ct ", bin2hex($tag), ' ', var_export(openssl_decrypt($ct, 'aes-128-gcm', $k, 0, 'nonce-123456', $tag, 'hdr'), true), "\n";
}
$ct = openssl_encrypt('attack at dawn', 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', $tag, 'hdr');
var_dump(openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', $tag, 'other'));
var_dump(openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', strrev($tag), 'hdr'));
var_dump(openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', substr($tag, 0, 4), 'hdr'));
var_dump(openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', null, 'hdr'));
var_dump(openssl_decrypt($ct . 'x', 'aes-256-gcm', $k, OPENSSL_RAW_DATA, 'nonce-123456', $tag, 'hdr'));

// every length 0..40 in every mode, base64 output, keys shorter / longer than the cipher's
$all = '';
foreach (['aes-128-cbc', 'aes-192-cbc', 'aes-256-cbc', 'aes-256-ecb', 'aes-128-ctr', 'aes-256-ctr', 'AES-256-CBC'] as $c) {
    $iv = substr('0123456789abcdef', 0, openssl_cipher_iv_length($c));
    for ($len = 0; $len <= 40; $len++) {
        $msg = substr(str_repeat('lorem ipsum dolor ', 3), 0, $len);
        $ct = openssl_encrypt($msg, $c, 'a key of any length', 0, $iv);
        $back = openssl_decrypt($ct, $c, 'a key of any length', 0, $iv);
        if ($back !== $msg) {
            echo "$c $len: ", var_export($back, true), "\n";
        }
        $all .= $ct;
    }
}
echo "all modes: ", hash('sha256', $all), "\n";
echo openssl_encrypt('x', 'aes-256-cbc', str_repeat('long key ', 10), 0, str_repeat('i', 16)), "\n";

// padding: OPENSSL_ZERO_PADDING needs whole blocks; a wrong key gives bad padding (false)
var_dump(openssl_encrypt('not a block', 'aes-256-cbc', $k, OPENSSL_ZERO_PADDING, str_repeat('i', 16)));
$ct = openssl_encrypt('secret message', 'aes-256-cbc', $k, 0, str_repeat('i', 16));
var_dump(openssl_decrypt($ct, 'aes-256-cbc', 'another key', 0, str_repeat('i', 16)));
var_dump(strlen(openssl_decrypt($ct, 'aes-256-cbc', $k, OPENSSL_ZERO_PADDING, str_repeat('i', 16))));
var_dump(openssl_decrypt('', 'aes-256-cbc', $k, 0, str_repeat('i', 16)), openssl_decrypt('!!!', 'aes-256-cbc', $k, 0, str_repeat('i', 16)));
var_dump(openssl_decrypt(substr(base64_decode($ct), 0, 15), 'aes-256-cbc', $k, OPENSSL_RAW_DATA, str_repeat('i', 16)));

// warnings
var_dump(openssl_encrypt('x', 'aes-256-nope', $k, 0, 'iv'));
var_dump(openssl_decrypt('x', 'rot13', $k));
var_dump(openssl_encrypt('hello', 'aes-256-cbc', $k, 0, 'abc'));
var_dump(openssl_encrypt('hello', 'aes-256-cbc', $k, 0, str_repeat('a', 20)));
var_dump(openssl_encrypt('hello', 'aes-256-cbc', $k));
var_dump(openssl_encrypt('hello', 'aes-256-ecb', $k, 0, str_repeat('i', 16)));
var_dump(openssl_decrypt(openssl_encrypt('hello', 'aes-256-cbc', $k, 0, 'abc'), 'aes-256-cbc', $k, 0, 'abc'));
var_dump(openssl_encrypt('hello', 'aes-256-gcm', $k, 0, '123456789012'));
var_dump(openssl_encrypt('hello', 'aes-256-gcm', $k, 0, '', $tag));
var_dump(openssl_encrypt('hello', 'aes-256-gcm', $k, 0, '1234567', $tag, '', 17));
var_dump(openssl_encrypt('hello', 'aes-256-gcm', $k, 0, '1234567', $tag, '', 0));
var_dump(openssl_decrypt('aGVsbG8=', 'aes-256-gcm', $k, 0, '123456789012', str_repeat('t', 17)));
var_dump(openssl_decrypt('aGVsbG8=', 'aes-256-gcm', $k, 0, ''));
$t2 = 'untouched';
var_dump(openssl_encrypt('hello', 'aes-256-cbc', $k, 0, str_repeat('i', 16), $t2), $t2);
var_dump(openssl_decrypt(openssl_encrypt('hello', 'aes-256-cbc', $k, 0, str_repeat('i', 16)), 'aes-256-cbc', $k, 0, str_repeat('i', 16), 'tag'));

// the rest
var_dump(openssl_cipher_iv_length('aes-256-gcm'), openssl_cipher_iv_length('AES-128-ECB'), openssl_cipher_iv_length('aes-192-ctr'),
    openssl_cipher_key_length('aes-192-cbc'), openssl_cipher_key_length('aes-256-gcm'));
var_dump(openssl_cipher_iv_length('x'));
try {
    openssl_cipher_iv_length('');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
$bytes = openssl_random_pseudo_bytes(16, $strong);
var_dump(strlen($bytes), $strong);
var_dump(openssl_digest('abc', 'sha256'), openssl_digest('abc', 'SHA512'), bin2hex(openssl_digest('abc', 'md5', true)));
var_dump(array_values(array_intersect(['aes-128-cbc', 'aes-256-cbc', 'aes-256-ctr', 'aes-256-ecb', 'aes-256-gcm'], openssl_get_cipher_methods())));
var_dump(OPENSSL_RAW_DATA, OPENSSL_ZERO_PADDING);
