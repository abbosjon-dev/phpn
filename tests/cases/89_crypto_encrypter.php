<?php
// Phpn\Encrypter, Crypt and AppKey (lib/Crypt.php): versioned payloads, contexts, key rotation with
// APP_PREVIOUS_KEYS, signed values and URLs, APP_KEY in a .env file.

use Phpn\AppKey;
use Phpn\Crypt;
use Phpn\DecryptException;
use Phpn\Encrypter;

$old = 'base64:' . base64_encode(str_repeat("\x01", 32));
$new = 'base64:' . base64_encode(str_repeat("\x02", 32));

$a = new Encrypter($old);
$p = $a->encrypt('JBSWY3DPEHPK3PXP', 'users.totp_secret:1');
echo 'format: ', substr($p, 0, 3), ' length ', strlen($p), ' payload=', var_export(Encrypter::isPayload($p), true),
    ' plain=', var_export(Encrypter::isPayload('JBSWY3DPEHPK3PXP'), true), "\n";
echo 'decrypt: ', $a->decrypt($p, 'users.totp_secret:1'), "\n";
echo 'fresh nonce: ', var_export($a->encrypt('x') !== $a->encrypt('x'), true), "\n";
foreach (['other context' => fn () => $a->decrypt($p, 'users.totp_secret:2'), 'no context' => fn () => $a->decrypt($p),
    'changed' => fn () => $a->decrypt(substr($p, 0, -2) . ($p[-2] === 'A' ? 'B' : 'A') . $p[-1], 'users.totp_secret:1'),
    'not a payload' => fn () => $a->decrypt('hello'), 'other key' => fn () => (new Encrypter($new))->decrypt($p, 'users.totp_secret:1')] as $what => $f) {
    try {
        $f();
        echo "$what: decrypted\n";
    } catch (DecryptException $e) {
        echo "$what: ", get_class($e), "\n";
    }
}
var_dump($a->tryDecrypt('v2:AAAA'), $a->encrypt('') !== '', $a->decrypt($a->encrypt('')));

// rotation: the new key first, the old one in APP_PREVIOUS_KEYS
$b = new Encrypter($new, [$old]);
echo 'old payload with the rotated keys: ', $b->decrypt($p, 'users.totp_secret:1'), ', needs rotation: ', var_export($b->needsRotation($p), true), "\n";
$q = $b->rotate($p, 'users.totp_secret:1');
echo 'rotated: needs rotation ', var_export($b->needsRotation($q), true), ', the old key alone: ', var_export($a->tryDecrypt($q, 'users.totp_secret:1'), true),
    ', the new key alone: ', (new Encrypter($new))->decrypt($q, 'users.totp_secret:1'), "\n";

// signatures (deterministic)
$s = $a->sign('42', 'cookie:remember');
echo "signed: $s\n";
var_dump($a->unsign($s, 'cookie:remember'), $a->unsign($s, 'cookie:other'), $a->unsign('43' . substr($s, 2), 'cookie:remember'),
    $a->unsign('no dot'), $b->unsign($s, 'cookie:remember'), (new Encrypter($new))->unsign($s, 'cookie:remember'));
echo 'with dots: ', $a->unsign($a->sign('a.b.c')), "\n";
$u = $a->signUrl('https://blog.test/unsubscribe?id=7&list=news#top', 2000000000);
echo "url: $u\n";
var_dump($a->verifyUrl($u, 1999999999), $a->verifyUrl($u, 2000000001), $a->verifyUrl(str_replace('id=7', 'id=8', $u), 0),
    $a->verifyUrl(str_replace('https://blog.test', 'http://other.test', $u), 0), $b->verifyUrl($u, 0), $a->verifyUrl('/unsubscribe?id=7', 0));
echo 'no expiry: ', $a->signUrl('/download/report.pdf'), "\n";
echo 'derived: ', bin2hex($a->deriveKey('session')), "\n";

// keys
$k = AppKey::generate();
echo 'generate: ', preg_match('~^base64:[A-Za-z0-9+/]{43}=$~', $k) ? 'base64:<44 chars>' : $k, ' raw ', strlen(AppKey::decode($k)), " bytes\n";
echo 'raw key: ', AppKey::decode('a long raw key, used as it is'), "\n";
foreach (['', 'base64:!!!'] as $bad) {
    try {
        AppKey::decode($bad);
    } catch (\InvalidArgumentException $e) {
        echo $e->getMessage(), "\n";
    }
}
putenv('APP_KEY');
try {
    Encrypter::fromEnv();
} catch (\RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
putenv("APP_KEY=$new");
putenv("APP_PREVIOUS_KEYS= $old ,");
var_dump(AppKey::current() === $new, AppKey::previous() === [$old]);
echo 'Crypt: ', Crypt::decrypt($p, 'users.totp_secret:1'), ' ', Crypt::decrypt(Crypt::encrypt('round trip')), ' ', var_export(Crypt::decrypt('junk'), true), "\n";
echo 'Crypt::decryptString: ', Crypt::decryptString(Crypt::encryptString('laravel style')), "\n";
Crypt::use(new Encrypter($old));
echo 'Crypt::use: ', Crypt::sign('x') === $a->sign('x') ? 'same as $a' : 'other', "\n";
Crypt::use(null);

// .env files
$dir = sys_get_temp_dir() . '/phpn-89-env-' . getmypid();
@mkdir($dir);
$env = "$dir/.env";
file_put_contents($env, "APP_NAME=Test\nAPP_KEY=\nDEBUG=1");
$k1 = AppKey::writeEnv($env);
echo 'empty APP_KEY filled: ', var_export(str_contains(file_get_contents($env), "APP_KEY=$k1\n"), true), "\n";
echo 'kept: ', var_export(AppKey::writeEnv($env) === $k1, true), "\n";
$k2 = AppKey::writeEnv($env, null, false, true);
echo 'rotated: ', var_export($k2 !== $k1 && str_contains(file_get_contents($env), "APP_PREVIOUS_KEYS=$k1\n"), true), "\n";
$k3 = AppKey::writeEnv($env, null, false, true);
echo 'rotated again: ', var_export(str_contains(file_get_contents($env), "APP_PREVIOUS_KEYS=$k2,$k1\n"), true), "\n";
echo str_replace([$k1, $k2, $k3], ['<k1>', '<k2>', '<k3>'], file_get_contents($env));
unlink($env);
echo 'new file: ', AppKey::writeEnv($env, 'base64:abc='), "\n";
echo file_get_contents($env);
unlink($env);
rmdir($dir);
