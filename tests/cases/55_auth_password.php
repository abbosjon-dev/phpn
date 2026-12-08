<?php
// password_hash() / password_verify() / crypt() (bcrypt), hash_hmac(), hash_equals(), random_bytes():
// compared with real PHP — hashes made by PHP verify in phpn, and phpn's crypt() output equals PHP's byte for byte.

// made by PHP 8.3: password_hash($p, PASSWORD_BCRYPT, ['cost' => 4 | 5])
$fromPhp = [
    'secret' => '$2y$04$XV.u/Dvw7jDjADU8HnTKpeY7PQnnd8rfnjCkNoO1JsasEF.4G6AXe',
    'pässwörd ü' => '$2y$05$yyzZ9B98DdKoKDi68/uINeJXHbjLOoyyQ6cox1mVLtsKOcS8B6tie',
    str_repeat('x', 80) => '$2y$04$88jlH745Zwya2OcIAUtaGez7Qlka.8KysvQSfoFzmKIed3RYmQXKq',
    '' => '$2y$05$pB5r.RZTipfL4gK/EJYqG.3BYNXt1yyHaZrVB.zeBMHYT21BaDYOO',
];
foreach ($fromPhp as $password => $hash) {
    $password = (string)$password;
    echo strlen($password), ': ', var_export(password_verify($password, $hash), true), ' ',
        var_export(password_verify($password . '!', $hash), true), "\n";
}
// bcrypt uses the first 72 bytes only
var_dump(password_verify(str_repeat('x', 72) . 'tail', $fromPhp[str_repeat('x', 80)]));

// the same salt gives the same hash as PHP's crypt()
$salts = ['$2y$04$abcdefghijklmnopqrstuu', '$2a$05$abcdefghijklmnopqrstuu', '$2b$04$ABCDEFGHIJKLMNOPQRSTUV', '$2y$06$0123456789./0123456789'];
foreach ($salts as $salt) {
    foreach (['secret', 'pässwörd ü', '', str_repeat('ab', 50)] as $p) {
        echo crypt($p, $salt), "\n";
    }
}
echo crypt('x', '*0'), ' ', crypt('x', '$2y$03$abcdefghijklmnopqrstuu'), "\n";

// password_hash(): fresh salt every time, verifies, info, rehash
$h1 = password_hash('correct horse', PASSWORD_DEFAULT);
$h2 = password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 5]);
var_dump(strlen($h1), substr($h1, 0, 7), substr($h2, 0, 7), $h1 !== password_hash('correct horse', PASSWORD_DEFAULT));
var_dump(password_verify('correct horse', $h1), password_verify('correct horse', $h2), password_verify('wrong', $h1));
var_dump(password_get_info($h2), password_get_info('nope'));
var_dump(password_needs_rehash($h1, PASSWORD_DEFAULT), password_needs_rehash($h2, PASSWORD_DEFAULT),
    password_needs_rehash($h2, PASSWORD_BCRYPT, ['cost' => 5]), password_needs_rehash('nope', PASSWORD_DEFAULT));
var_dump(password_verify('x', 'garbage'), password_verify('x', ''));
foreach ([fn () => password_hash('x', PASSWORD_BCRYPT, ['cost' => 3]), fn () => password_hash('x', 'foo'), fn () => password_hash("a\0b", PASSWORD_DEFAULT)] as $f) {
    try {
        $f();
    } catch (ValueError $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
var_dump(PASSWORD_DEFAULT, PASSWORD_BCRYPT, PASSWORD_BCRYPT_DEFAULT_COST);

// HMAC (RFC 2104 / 4231 vectors and long keys)
echo hash_hmac('sha256', 'The quick brown fox jumps over the lazy dog', 'key'), "\n";
echo hash_hmac('sha1', 'The quick brown fox jumps over the lazy dog', 'key'), "\n";
echo hash_hmac('md5', 'The quick brown fox jumps over the lazy dog', 'key'), "\n";
echo hash_hmac('sha256', '', ''), "\n";
echo hash_hmac('sha256', 'Test Using Larger Than Block-Size Key - Hash Key First', str_repeat("\xaa", 131)), "\n";
echo hash_hmac('SHA256', str_repeat('data', 100), str_repeat('k', 64)), "\n";
echo bin2hex(hash_hmac('sha1', 'abc', 'k', true)), "\n";
try {
    hash_hmac('crc32b', 'x', 'k');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}

// hash_equals
var_dump(hash_equals('abc', 'abc'), hash_equals('abc', 'abd'), hash_equals('abc', 'ab'), hash_equals('', ''));
try {
    hash_equals(123, 'x');
} catch (TypeError $e) {
    echo "TypeError\n";
}

// random_bytes / random_int / bin2hex
$a = random_bytes(32);
var_dump(strlen($a), strlen(bin2hex($a)), $a !== random_bytes(32), ctype_xdigit(bin2hex(random_bytes(5))));
$seen = [];
for ($i = 0; $i < 200; $i++) {
    $seen[random_int(1, 6)] = true; // random-ok: only checks that all six faces come up
}
ksort($seen);
echo implode(',', array_keys($seen)), "\n";
try {
    random_bytes(0);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
