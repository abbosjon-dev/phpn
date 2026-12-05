<?php
// A fake Web Push service for tests/cases/63_webpush (run by real PHP: php -S 127.0.0.1:<port> push_router.php).
// It is an independent reference implementation of the receiving side — PHP's own hash_hkdf() and the openssl
// extension, no phpn code — so it checks what Phpn\Push sends:
//   POST /push/<name>   decrypts the aes128gcm body (RFC 8291) with the user agent keys below (RFC 8291 appendix A),
//                       verifies the VAPID JWT (RFC 8292, ES256) and answers 201; /push/gone answers 410 (unsubscribed),
//                       a body that is not aes128gcm is kept as it is (a plain UnifiedPush message)
//   GET /last           what the last POST carried, as JSON
// The state lives in a file next to the test's temporary files ($PHPN_TEST_STATE).

const UA_PRIVATE = 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94';
const UA_PUBLIC = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';

function unb64(string $s): string
{
    return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

/** SubjectPublicKeyInfo PEM of a raw P-256 point */
function pub_pem(string $point): string
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** SEC 1 PEM of a raw P-256 private key (+ its public point) */
function priv_pem(string $d, string $point): string
{
    $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $point;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

/** r || s -> DER ECDSA-Sig-Value */
function sig_der(string $raw): string
{
    $out = '';
    foreach (str_split($raw, 32) as $int) {
        $int = ltrim($int, "\0");
        if ($int === '' || ord($int[0]) & 0x80) {
            $int = "\0" . $int;
        }
        $out .= "\x02" . chr(strlen($int)) . $int;
    }
    return "\x30" . chr(strlen($out)) . $out;
}

/** RFC 8291 decryption with openssl and hash_hkdf */
function decrypt(string $body): string
{
    $salt = substr($body, 0, 16);
    $rs = unpack('N', substr($body, 16, 4))[1];
    $idlen = ord($body[20]);
    $asPublic = substr($body, 21, $idlen);
    $ct = substr($body, 21 + $idlen);
    if ($idlen !== 65 || strlen($ct) > $rs) {
        throw new RuntimeException("unexpected header (idlen $idlen, rs $rs)");
    }
    $ua = unb64(UA_PUBLIC);
    $secret = openssl_pkey_derive(openssl_pkey_get_public(pub_pem($asPublic)), openssl_pkey_get_private(priv_pem(unb64(UA_PRIVATE), $ua)), 32);
    if ($secret === false) {
        throw new RuntimeException('ECDH failed');
    }
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $ua . $asPublic, unb64(AUTH));
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $plain = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($ct, -16));
    if ($plain === false) {
        throw new RuntimeException('AES-GCM authentication failed');
    }
    $plain = rtrim($plain, "\0");
    if (substr($plain, -1) !== "\x02") {
        throw new RuntimeException('bad padding delimiter');
    }
    return substr($plain, 0, -1);
}

/** checks "vapid t=<jwt>, k=<key>": [verdict, claims] */
function vapid(string $auth, string $origin): array
{
    if (!preg_match('/^vapid t=([\w-]+\.[\w-]+\.[\w-]+),\s*k=([\w-]+)$/', $auth, $m)) {
        return [$auth === '' ? 'none' : 'malformed', null];
    }
    [$h, $c, $s] = explode('.', $m[1]);
    $head = json_decode(unb64($h), true);
    $claims = json_decode(unb64($c), true);
    $ok = openssl_verify("$h.$c", sig_der(unb64($s)), pub_pem(unb64($m[2])), OPENSSL_ALGO_SHA256) === 1;
    $problems = [];
    if (!$ok) {
        $problems[] = 'signature';
    }
    if (($head['alg'] ?? '') !== 'ES256') {
        $problems[] = 'alg';
    }
    if (($claims['aud'] ?? '') !== $origin) {
        $problems[] = 'aud';
    }
    $ttl = (int)($claims['exp'] ?? 0) - time();
    if ($ttl <= 0 || $ttl > 86400) {
        $problems[] = 'exp';
    }
    if (!preg_match('/^(mailto:|https:)/', (string)($claims['sub'] ?? ''))) {
        $problems[] = 'sub';
    }
    return [$problems ? 'bad: ' . implode(', ', $problems) : 'ok', $claims];
}

$state = getenv('PHPN_TEST_STATE') ?: sys_get_temp_dir() . '/phpn-push-router.json';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $path === '/last') {
    echo is_file($state) ? file_get_contents($state) : '{}';
    return true;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with($path, '/push/')) {
    $body = file_get_contents('php://input');
    $origin = 'http://' . $_SERVER['HTTP_HOST'];
    [$verdict, $claims] = vapid($_SERVER['HTTP_AUTHORIZATION'] ?? '', $origin);
    $encoding = $_SERVER['HTTP_CONTENT_ENCODING'] ?? '';
    $rec = ['path' => $path, 'encoding' => $encoding, 'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
        'ttl' => $_SERVER['HTTP_TTL'] ?? null, 'urgency' => $_SERVER['HTTP_URGENCY'] ?? null, 'topic' => $_SERVER['HTTP_TOPIC'] ?? null,
        'vapid' => $verdict, 'sub' => $claims['sub'] ?? null, 'bytes' => strlen($body)];
    try {
        $rec['payload'] = $encoding === 'aes128gcm' ? decrypt($body) : $body;
    } catch (Throwable $e) {
        $rec['payload'] = null;
        $rec['error'] = $e->getMessage();
    }
    file_put_contents($state, json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    if ($path === '/push/gone') {
        http_response_code(410);
        echo '{"error":"subscription expired"}';
        return true;
    }
    http_response_code(201);
    header('Location: ' . $origin . '/message/1');
    return true;
}
http_response_code(404);
echo '{"error":"not found"}';
return true;
