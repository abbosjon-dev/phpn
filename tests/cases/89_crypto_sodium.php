<?php
// ext/sodium's secret-key functions (lib/sodium.php, runtime/mod_crypto.c): official test vectors, every length
// across the block boundaries, forgeries, argument checks and the helpers.

$h = fn (string $hex): string => hex2bin(str_replace(' ', '', $hex));
$sunscreen = "Ladies and Gentlemen of the class of '99: If I could offer you only one tip for the future, sunscreen would be it.";

// XChaCha20-Poly1305 (draft-irtf-cfrg-xchacha, appendix A.3.1)
$key = $h('808182838485868788898a8b8c8d8e8f909192939495969798999a9b9c9d9e9f');
$ad = $h('50515253c0c1c2c3c4c5c6c7');
$nonce = $h('404142434445464748494a4b4c4d4e4f5051525354555657');
$ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sunscreen, $ad, $nonce, $key);
echo "xchacha20poly1305: ", bin2hex($ct), "\n";
echo "  tag matches the draft: ", var_export(bin2hex(substr($ct, -16)) === 'c0875924c1c7987947deafd8780acf49', true), "\n";
var_dump(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, $ad, $nonce, $key) === $sunscreen);
var_dump(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, 'other ad', $nonce, $key));
$bad = $ct;
$bad[5] = chr(ord($bad[5]) ^ 1);
var_dump(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($bad, $ad, $nonce, $key));
var_dump(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($ct, 0, 15), $ad, $nonce, $key));

// ChaCha20-Poly1305 IETF (RFC 8439, 2.8.2)
$n12 = $h('070000004041424344454647');
$ct = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($sunscreen, $ad, $n12, $key);
echo "chacha20poly1305_ietf: ", bin2hex($ct), "\n";
echo "  tag matches RFC 8439: ", var_export(bin2hex(substr($ct, -16)) === '1ae10b594f09e26a7e902ecbd0600691', true), "\n";
var_dump(sodium_crypto_aead_chacha20poly1305_ietf_decrypt($ct, $ad, $n12, $key) === $sunscreen);
// the original construction (8-byte nonce)
$ct = sodium_crypto_aead_chacha20poly1305_encrypt('Are You There, God? It\'s Me, Margaret.', 'ad', substr($n12, 4), $key);
echo "chacha20poly1305: ", bin2hex($ct), "\n";
var_dump(sodium_crypto_aead_chacha20poly1305_decrypt($ct, 'ad', substr($n12, 4), $key));
// AES-256-GCM (NIST test case 16, the 12-byte IV)
$gk = $h('feffe9928665731c6d6a8f9467308308feffe9928665731c6d6a8f9467308308');
$gp = $h('d9313225f88406e5a55909c5aff5269a86a7a9531534f7da2e4c303d8a318a721c3c0c95956809532fcf0e2449a6b525b16aedf5aa0de657ba637b39');
$ga = $h('feedfacedeadbeeffeedfacedeadbeefabaddad2');
$ct = sodium_crypto_aead_aes256gcm_encrypt($gp, $ga, $h('cafebabefacedbaddecaf888'), $gk);
echo "aes256gcm: ", bin2hex($ct), "\n";
var_dump(sodium_crypto_aead_aes256gcm_is_available(), sodium_crypto_aead_aes256gcm_decrypt($ct, $ga, $h('cafebabefacedbaddecaf888'), $gk) === $gp);

// crypto_secretbox (XSalsa20-Poly1305): the NaCl test vector
$firstkey = $h('1b27556473e985d462cd51197a9a46c76009549eac6474f206c4ee0844f68389');
$nonce = $h('69696ee955b62b73cd62bda875fc73d68219e0036b7a0b37');
$m = $h('be075fc53c81f2d5cf141316ebeb0c7b5228c52a4c62cbd44b66849b64244ffce5ecbaaf33bd751a1ac728d45e6c61296cdc3c01233561f41db66cce314adb310e3be8250c46f06dceea3a7fa1348057e2f6556ad6b1318a024a838f21af1fde048977eb48f59ffd4924ca1c60902e52f0a089bc76897040e082f937763848645e0705');
$box = sodium_crypto_secretbox($m, $nonce, $firstkey);
echo "secretbox: ", bin2hex($box), "\n";
echo "  starts like NaCl's: ", var_export(str_starts_with(bin2hex($box), 'f3ffc7703f9400e52a7dfb4b3d3305d98e993b9f48681273c29650ba32fc76ce48332ea7164d96a4476fb8c531a1186ac0dfc17c98dce87b4da7f011ec48c97271d2c20f9b928fe2270d6fb863d51738b48eeee314a7cc8ab932164548e526ae90224368517acfeabd6bb3732bc0e9da99832b61ca01b6de56244a9e88d5f9b37973f622a43d14a6599b1f654cb45a74e355a5'), true), "\n";
var_dump(sodium_crypto_secretbox_open($box, $nonce, $firstkey) === $m);
var_dump(sodium_crypto_secretbox_open(substr($box, 1), $nonce, $firstkey));
var_dump(sodium_crypto_secretbox_open('short', $nonce, $firstkey));

// every length from 0 to 130 bytes: the same bytes as libsodium
$k = str_repeat("\x42", 32);
$all = '';
for ($len = 0; $len <= 130; $len++) {
    $msg = substr(str_repeat('The quick brown fox jumps over the lazy dog. ', 4), 0, $len);
    $n24 = substr(hash('sha256', "n$len", true), 0, 24);
    $a = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($msg, substr($msg, 0, $len % 20), $n24, $k);
    $b = sodium_crypto_secretbox($msg, $n24, $k);
    $c = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($msg, '', substr($n24, 0, 12), $k);
    $d = sodium_crypto_aead_aes256gcm_encrypt($msg, substr($msg, 0, $len % 33), substr($n24, 0, 12), $k);
    $ok = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($a, substr($msg, 0, $len % 20), $n24, $k) === $msg
        && sodium_crypto_secretbox_open($b, $n24, $k) === $msg
        && sodium_crypto_aead_chacha20poly1305_ietf_decrypt($c, '', substr($n24, 0, 12), $k) === $msg
        && sodium_crypto_aead_aes256gcm_decrypt($d, substr($msg, 0, $len % 33), substr($n24, 0, 12), $k) === $msg;
    if (!$ok) {
        echo "round trip failed at $len\n";
    }
    $all .= $a . $b . $c . $d;
}
echo "lengths 0..130: ", hash('sha256', $all), "\n";

// crypto_auth (HMAC-SHA-512-256)
$mac = sodium_crypto_auth('message', $k);
echo "auth: ", bin2hex($mac), "\n";
var_dump(sodium_crypto_auth_verify($mac, 'message', $k), sodium_crypto_auth_verify($mac, 'messagE', $k));

// streams
echo "xchacha20 stream: ", bin2hex(sodium_crypto_stream_xchacha20(70, str_repeat('n', 24), $k)), "\n";
echo "xchacha20 xor_ic: ", bin2hex(sodium_crypto_stream_xchacha20_xor_ic('hello', str_repeat('n', 24), 3, $k)), "\n";
echo "xsalsa20 stream: ", bin2hex(sodium_crypto_stream(70, str_repeat('n', 24), $k)), "\n";
var_dump(sodium_crypto_stream_xor(sodium_crypto_stream_xor('round trip', str_repeat('n', 24), $k), str_repeat('n', 24), $k));
var_dump(strlen(sodium_crypto_secretbox_keygen()), strlen(sodium_crypto_aead_xchacha20poly1305_ietf_keygen()), strlen(sodium_crypto_auth_keygen()));

// argument checks
$calls = [
    fn () => sodium_crypto_secretbox('x', 'short', $k),
    fn () => sodium_crypto_secretbox('x', str_repeat('n', 24), 'k'),
    fn () => sodium_crypto_secretbox_open('x', str_repeat('n', 24), 'k'),
    fn () => sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('x', '', 'n', $k),
    fn () => sodium_crypto_aead_xchacha20poly1305_ietf_decrypt('x', '', str_repeat('n', 24), 'k'),
    fn () => sodium_crypto_aead_chacha20poly1305_ietf_encrypt('x', '', str_repeat('n', 24), $k),
    fn () => sodium_crypto_aead_aes256gcm_decrypt('x', '', str_repeat('n', 12), 'k'),
    fn () => sodium_crypto_auth('x', 'k'),
    fn () => sodium_crypto_auth_verify('x', 'm', $k),
    fn () => sodium_crypto_auth_verify(str_repeat('x', 32), 'm', 'k'),
    fn () => sodium_crypto_stream_xchacha20(0, str_repeat('n', 24), $k),
    fn () => sodium_memcmp('a', 'bb'),
    fn () => sodium_compare('a', 'bb'),
    fn () => sodium_bin2base64('x', 2),
    fn () => sodium_base642bin('x!', 1),
    fn () => sodium_base642bin('eA', 1),
    fn () => sodium_base642bin('eA==', 3),
    fn () => sodium_base642bin('eB==', 1),
    fn () => sodium_hex2bin('zz'),
    fn () => sodium_hex2bin('abc'),
    fn () => sodium_pad('x', 0),
    fn () => sodium_unpad('abc', 8),
    fn () => sodium_unpad(str_repeat('a', 8), 8),
];
foreach ($calls as $i => $f) {
    try {
        $f();
        echo "$i: no exception\n";
    } catch (\Throwable $e) {
        echo "$i: ", get_class($e), ': ', $e->getMessage(), "\n";
    }
}
var_dump($e instanceof Exception, new SodiumException('x') instanceof Exception);
try {
    sodium_crypto_secretbox('x', 'bad nonce', $k);
} catch (SodiumException $e) {
    echo 'thrown on line ', $e->getLine() === __LINE__ - 2 ? 'of the call' : $e->getLine(), "\n";
}

// helpers
var_dump(sodium_memcmp('ab', 'ab'), sodium_memcmp('ab', 'ac'));
var_dump(sodium_compare("\x01\x02", "\x02\x01"), sodium_compare("\x02\x01", "\x01\x02"), sodium_compare('same', 'same'));
foreach ([SODIUM_BASE64_VARIANT_ORIGINAL, SODIUM_BASE64_VARIANT_ORIGINAL_NO_PADDING, SODIUM_BASE64_VARIANT_URLSAFE, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING] as $id) {
    foreach (['', 'f', 'fo', 'foo', "\xfb\xff\xfe", "\xfb\xff"] as $s) {
        $b = sodium_bin2base64($s, $id);
        echo "$id ", json_encode($b), ' ', var_export(sodium_base642bin($b, $id) === $s, true), "\n";
    }
}
var_dump(sodium_base642bin('e A==', SODIUM_BASE64_VARIANT_ORIGINAL, ' '), sodium_base642bin(" Zm9v\n", SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, " \n"));
var_dump(sodium_bin2hex("\x00\xffab"), sodium_hex2bin('aa:bb', ':'), bin2hex(sodium_hex2bin('00FF')));
$x = 'secret';
sodium_memzero($x);
var_dump($x);
foreach (["\xff\xff\x01", "\xff\xff\xff", "\x00"] as $n) {
    sodium_increment($n);
    echo bin2hex($n), "\n";
}
$a = "\xff\x01";
sodium_add($a, "\x02\x00");
echo bin2hex($a), "\n";
foreach ([1, 3, 8, 16] as $bs) {
    foreach (['', 'abc', 'abcdefgh'] as $s) {
        $p = sodium_pad($s, $bs);
        echo "$bs ", bin2hex($p), ' ', var_export(sodium_unpad($p, $bs) === $s, true), "\n";
    }
}
var_dump(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, SODIUM_CRYPTO_SECRETBOX_MACBYTES,
    SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES, SODIUM_CRYPTO_AUTH_BYTES);
