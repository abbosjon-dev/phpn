<?php
// Phpn\Auth: Crypt with a raw Security::key() whose first or last byte is a space, tab, newline or NUL (a generated key
// starts or ends with one about one time in twenty): the key is used as it is, not trimmed
use Phpn\Crypt;
use Phpn\Security;
use Phpn\Auth;
foreach (["\0" . str_repeat('k', 30) . ' ', " key\t", "\nabc\n"] as $key) {
    Security::setKey($key);
    $nonce = str_repeat("\1", 16);
    $ks = hash_hmac('sha256', $nonce . '0', hash_hmac('sha256', 'phpn-crypt-enc', $key, true), true);
    $ct = 'secret' ^ substr($ks, 0, 6);
    $v1 = 'v1.' . base64_encode($nonce . $ct . hash_hmac('sha256', $nonce . $ct, hash_hmac('sha256', 'phpn-crypt-mac', $key, true), true));
    echo var_export(Crypt::decrypt($v1), true), ' ', Crypt::decrypt(Crypt::encrypt('x')), "\n";
}
