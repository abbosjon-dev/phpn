<?php
// phpn-test: no-web (server side: signing + a server) phpn-test: server push_router.php
// Web Push (RFC 8030 / 8291 / 8292): the aes128gcm encryption against the RFC 8291 test vector, decryption, VAPID JWTs,
// subscriptions in the device registry and the /api/devices route, and sending to a fake push service
// (push_router.php: a reference implementation in plain PHP + openssl that decrypts and verifies what arrives).
// Client side: on_push() / push_subscribe() with the stand-in token of platforms without a push service.
// Android/Windows need mbedTLS (tools/build-mbedtls.sh). The keys here are throwaway test keys.

use Phpn\Http\Request;
use Phpn\Jwt;
use Phpn\Push;
use Phpn\Server;
use Phpn\Web\Db;

function section(string $title): void
{
    echo "\n== $title ==\n";
}

$b = fn (string $s): string => Jwt::unb64($s);
$base = getenv('PHPN_TEST_SERVER') ?: 'http://127.0.0.1:1';

// ---------------------------------------------------------------- RFC 8291 appendix A
section('RFC 8291 test vector');
$plain = $b('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24');
$asPriv = $b('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
$uaPriv = $b('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94');
$uaPub = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
$salt = $b('DGv6ra1nlYgDCS1FRnbzlw');
$auth = 'BTBZMqHH6r4Tts7J_aSIgg';
$expected = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';
echo 'plaintext: ', $plain, "\n";
echo 'as_public: ', Jwt::b64(substr(__phpn_p256($asPriv), 32)), "\n";
echo 'ecdh_secret: ', Jwt::b64(__phpn_ecdh($asPriv, $b($uaPub))), "\n";
echo 'ecdh from the other side agrees: ', var_export(__phpn_ecdh($uaPriv, substr(__phpn_p256($asPriv), 32)) === __phpn_ecdh($asPriv, $b($uaPub)), true), "\n";
$body = Push::encrypt($plain, $uaPub, $auth, $asPriv, $salt);
echo 'body: ', Jwt::b64($body), "\n";
echo 'equals the RFC body: ', var_export(Jwt::b64($body) === $expected, true), "\n";
echo 'decrypted: ', Push::decrypt($b($expected), $uaPriv, $uaPub, $auth), "\n";

section('round trips');
$ua = __phpn_p256('');
$uaPriv2 = substr($ua, 0, 32);
$uaPub2 = substr($ua, 32);
$auth2 = random_bytes(16);
foreach (['', 'é ✓ 😀', str_repeat('x', 3000)] as $msg) {
    $enc = Push::encrypt($msg, $uaPub2, $auth2, pad: 7);
    echo strlen($msg), ' bytes -> ', strlen($enc), ' bytes, decrypts: ', var_export(Push::decrypt($enc, $uaPriv2, $uaPub2, $auth2) === $msg, true), "\n";
}
$a = Push::encrypt('same', $uaPub2, $auth2);
echo 'fresh key and salt per message: ', var_export($a !== Push::encrypt('same', $uaPub2, $auth2) && substr($a, 21, 65) !== substr($uaPub2, 0, 65), true), "\n";
foreach (['wrong auth' => fn () => Push::decrypt($a, $uaPriv2, $uaPub2, random_bytes(16)),
          'flipped byte' => fn () => Push::decrypt(substr($a, 0, -1) . chr(ord($a[strlen($a) - 1]) ^ 1), $uaPriv2, $uaPub2, $auth2),
          'too large' => fn () => Push::encrypt(str_repeat('x', 4080), $uaPub2, $auth2),
          'bad point' => fn () => __phpn_ecdh($uaPriv2, "\x04" . str_repeat("\x01", 64))] as $what => $f) {
    try {
        $f();
        echo "$what: no error\n";
    } catch (\Throwable $e) {
        echo "$what: ", get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo 'AES-256-GCM too: ', var_export(__phpn_aes_gcm(false, str_repeat('k', 32), str_repeat('n', 12), __phpn_aes_gcm(true, str_repeat('k', 32), str_repeat('n', 12), 'hello')) === 'hello', true), "\n";

// ---------------------------------------------------------------- VAPID
section('VAPID');
$vapidPub = 'BAKJxVpcMJ3Xfg0pUL9eyxz2HYSBrcLEC_6IuFOd2pn08y4zoGJfm_y3XClST15f_jDMpApH2IRCvarzJzW6vzI';
$vapidPriv = 'LDQwL5p4ctVnuVC8Xiyiv_VdxJpB_ex93sd9QJGqD5g';
try {
    Push::vapid($vapidPub, Jwt::b64(random_bytes(32)));
} catch (\InvalidArgumentException $e) {
    echo 'mismatched keys: ', $e->getMessage(), "\n";
}
Push::vapid($vapidPub, $vapidPriv, 'mailto:push-test@example.com');
$k = Push::vapidKeys();
echo 'new key pair: ', strlen($b($k['publicKey'])), ' + ', strlen($b($k['privateKey'])), " bytes\n";
$h = Push::vapidHeader('https://fcm.googleapis.com/fcm/send/abc:def');
echo 'header shape: ', preg_replace('/t=[\w-]+\.[\w-]+\.[\w-]+/', 't=<jwt>', $h), "\n";
preg_match('/t=([^,]+)/', $h, $m);
[$head] = explode('.', $m[1]);
echo 'jwt header: ', Jwt::unb64($head), "\n";
$claims = Jwt::decode($m[1], Push::p256Pem($b($vapidPriv), $b($vapidPub)), 'ES256');
echo 'claims: aud=', $claims['aud'], ' sub=', $claims['sub'], ' exp in 12 h: ', var_export(abs($claims['exp'] - time() - 43200) < 120, true), "\n";
echo 'signature: ', strlen(Jwt::unb64(explode('.', $m[1])[2])), " bytes (r || s)\n";
echo 'cached per origin: ', var_export($h === Push::vapidHeader('https://fcm.googleapis.com/other'), true), ', another origin: ',
    var_export($h !== Push::vapidHeader('https://updates.push.services.mozilla.com/wpush/v2/x'), true), "\n";

section('subscriptions');
$subJson = json_encode(['endpoint' => "$base/push/browser-1", 'expirationTime' => null, 'keys' => ['p256dh' => $uaPub, 'auth' => $auth]]);
$s = Push::subscription($subJson);
echo 'parsed: endpoint ', parse_url($s['endpoint'], PHP_URL_PATH), ', p256dh ', strlen($s['p256dh']), ' bytes, auth ', strlen($s['auth']), " bytes\n";
echo 'plain endpoint: ', json_encode(Push::subscription('https://ntfy.example.com/upAbc?up=1')), "\n";
foreach (['{"endpoint":"ftp://x"}', '{"keys":{}}', 'not json', '{"endpoint":"https://x","keys":{"p256dh":"AAAA","auth":"BBBB"}}'] as $bad) {
    echo json_encode($bad), ' -> ', var_export(Push::subscription($bad), true), "\n";
}

// ---------------------------------------------------------------- sending
section('sending to the fake push service');
Push::$db = new Db('sqlite::memory:');
Push::$driver = 'live';
$last = fn (): array => (array)http($base)->get('/last');
$show = function (array $r) use ($last): void {
    $r['token'] = parse_url($r['token'], PHP_URL_PATH);
    echo 'result: ', json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
    $l = $last();
    unset($l['bytes']);
    echo 'service got: ', json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
};
$show(Push::webpush($subJson, ['title' => 'Hello', 'body' => 'from phpn ✓'], ['ttl' => 60, 'urgency' => 'high', 'topic' => 'greeting']));
$show(Push::webpush(json_decode($subJson, true), 'plain text payload'));

Push::register($subJson, 'web', 7);
Push::register("$base/push/unifiedpush-plain", 'android', 7); // a UnifiedPush endpoint without keys
Push::register(json_encode(['endpoint' => "$base/push/gone", 'keys' => ['p256dh' => $uaPub, 'auth' => $auth]]), 'web', 8);
Push::register('fcm-token-1', 'android', 7);
foreach (Push::devices() as $d) {
    echo $d['platform'], ' ', str_starts_with($d['token'], 'http') ? parse_url($d['token'], PHP_URL_PATH) : $d['token'], ' user ', $d['user_id'], "\n";
}
echo 'platform guesses: ', Push::platformOf("$base/push/browser-1"), ' ', Push::platformOf('https://unknown.example/x'), ' ', Push::platformOf(str_repeat('ab', 32)), "\n";
// send() by endpoint: the registry's keys encrypt it
$show(Push::send("$base/push/browser-1", title: 'Due today', body: 'Pay rent', data: ['task' => 3], options: ['url' => '/task/3', 'collapse' => 'task-3'])[0]);
$show(Push::send("$base/push/unifiedpush-plain", title: 'Plain', body: 'unencrypted')[0]);
$show(Push::send("$base/push/gone", body: 'expired')[0]);
echo 'gone endpoint unregistered: ', var_export(!in_array("$base/push/gone", array_column(Push::devices(), 'token'), true), true), "\n";
Push::$vapid = null;
$show(Push::webpush($subJson, 'no VAPID'));
Push::vapid($vapidPub, $vapidPriv, 'https://example.com/contact');

section('fake driver');
Push::fake();
Push::toUser(7, title: 'Fake', body: 'recorded', data: ['n' => 1]);
foreach (Push::sent() as $m) {
    echo $m['platform'], ' ', str_starts_with($m['token'], 'http') ? parse_url($m['token'], PHP_URL_PATH) : $m['token'], ': ', json_encode($m['payload']), "\n";
}

section('device route');
$server = new Server(log: false);
Push::routes($server, '/api/devices', user: fn (Request $r) => 'u-1');
$sub2 = ['endpoint' => 'https://push.example.net/send/xyz', 'keys' => ['p256dh' => $uaPub, 'auth' => $auth]];
foreach ([['subscription' => $sub2, 'platform' => 'web'], ['token' => json_encode($sub2), 'platform' => 'android'],
          ['token' => '{"endpoint":"https://x.example","keys":{"p256dh":"AA"}}', 'platform' => 'web']] as $data) {
    $res = $server->handle(new Request('POST', '/api/devices', [], ['content-type' => 'application/json'], json_encode($data)));
    echo rtrim("POST {$res->status} {$res->body}"), "\n";
}
echo json_encode(Push::devices('u-1')), "\n";
$res = $server->handle(new Request('DELETE', '/api/devices', [], ['content-type' => 'application/json'], json_encode(['token' => json_encode($sub2)])));
echo "DELETE {$res->status}, left: ", count(Push::devices('u-1')), "\n";

// ---------------------------------------------------------------- client side
section('client');
echo 'platform known: ', var_export(in_array(push_platform(), ['', 'android', 'ios', 'web'], true), true), "\n";
var_dump(push_token());
$events = [];
on_push(function (array $e) use (&$events): void {
    $events[] = $e;
});
putenv('PHPN_PUSH_TOKEN=stand-in-token-1');
var_dump(push_subscribe($vapidPub));
PhpnLoop::run();
PhpnLoop::run(); // the token event comes once
foreach ($events as $e) {
    echo json_encode(['type' => $e['type'], 'token' => $e['token']]), "\n";
}
var_dump(push_token());
foreach ([['m', '{"title":"Due today","body":"Pay rent","data":{"task":3},"url":"/task/3"}'], ['m', 'just text'],
          ['o', '{"notification":{"title":"FCM style","body":"b"},"data":{"k":"v"}}'], ['m', '{"title":"T","body":"B","extra":1}'],
          ['e', 'no UnifiedPush distributor']] as [$t, $d]) {
    echo json_encode(PhpnPush::event($t, $d), JSON_UNESCAPED_SLASHES), "\n";
}
