<?php
// phpn test  — push channels: after sign-in the app reports its token (AuthStore::enablePush): an APNs device token
// (iOS), an FCM token, or a Web Push subscription (the browser build, UnifiedPush on Android). A reminder goes out
// through the channel the token belongs to. Push::fake() records instead of sending.

require __DIR__ . '/../server.php';

use Phpn\Push;

/** registers a user: [Authorization header, user id] */
function pushAccount(string $name): array
{
    $r = json_decode(post('/api/register', ['name' => $name, 'email' => strtolower($name) . '@push.example.com', 'password' => 'secret-' . $name])->body, true);
    return [['Authorization' => 'Bearer ' . $r['token']], $r['user']['id']];
}

/** a browser-style subscription (throwaway test keys) */
function subscription(string $endpoint): string
{
    return json_encode(['endpoint' => $endpoint, 'expirationTime' => null, 'keys' => [
        'p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg']]);
}

beforeEach(function () {
    Push::fake();
});

test('the app asks the server for its VAPID public key', function () {
    expect(get('/api/push/key'))->toHaveStatus(200)->toHaveJson(['publicKey' => '']); // none configured: no Web Push
    $pub = 'BAKJxVpcMJ3Xfg0pUL9eyxz2HYSBrcLEC_6IuFOd2pn08y4zoGJfm_y3XClST15f_jDMpApH2IRCvarzJzW6vzI';
    Push::vapid($pub, 'LDQwL5p4ctVnuVC8Xiyiv_VdxJpB_ex93sd9QJGqD5g', 'mailto:ops@example.com');
    expect(get('/api/push/key'))->toHaveJson(['publicKey' => $pub]);
    Push::$vapid = null;
});

test('a signed-in browser registers its Web Push subscription and gets the reminder', function () {
    [$auth, $id] = pushAccount('Pia');
    $r = post('/api/devices', ['token' => subscription('https://push.example.com/send/pia'), 'platform' => 'web'], $auth);
    expect($r)->toHaveStatus(201)->toHaveJson(['token' => 'https://push.example.com/send/pia', 'platform' => 'web']);
    expect(Push::devices($id))->toHaveCount(1);
    expect(Push::devices($id)[0]['token'])->toBe('https://push.example.com/send/pia');
    expect(post('/api/tasks', ['title' => 'Water plants', 'due' => date('Y-m-d')], $auth))->toHaveStatus(201);
    $sent = Push::sent('https://push.example.com/send/pia');
    expect($sent)->toHaveCount(1);
    expect($sent[0]['platform'])->toBe('web');
    expect($sent[0]['payload']['title'])->toBe('Due today');
    expect($sent[0]['payload']['body'])->toBe('Water plants');
});

test('each device of a user gets the reminder through its own channel', function () {
    [$auth, $id] = pushAccount('Ole');
    post('/api/devices', ['token' => subscription('https://ntfy.example.com/upOle?up=1'), 'platform' => 'android'], $auth); // UnifiedPush
    post('/api/devices', ['token' => str_repeat('a1', 32), 'platform' => 'ios'], $auth);                                  // APNs
    post('/api/devices', ['token' => 'fcm-registration-token', 'platform' => 'android'], $auth);                       // FCM
    expect(Push::devices($id))->toHaveCount(3);
    post('/api/tasks', ['title' => 'Call mom', 'due' => date('Y-m-d')], $auth);
    $sent = Push::sent();
    expect($sent)->toHaveCount(3);
    $byToken = [];
    foreach ($sent as $m) {
        $byToken[$m['token']] = $m;
    }
    expect($byToken['https://ntfy.example.com/upOle?up=1']['payload']['body'])->toBe('Call mom');   // Web Push JSON
    expect($byToken[str_repeat('a1', 32)]['payload']['aps']['alert']['body'])->toBe('Call mom');     // APNs payload
    expect($byToken['fcm-registration-token']['payload']['message']['notification']['body'])->toBe('Call mom'); // FCM
});

test('signing out removes the device; another user\'s reminders do not reach it', function () {
    [$auth] = pushAccount('Kai');
    [$auth2] = pushAccount('Lu');
    $sub = subscription('https://push.example.com/send/kai');
    post('/api/devices', ['token' => $sub, 'platform' => 'web'], $auth);
    expect(delete('/api/devices?' . http_build_query(['token' => $sub]), $auth))->toHaveStatus(204);
    post('/api/tasks', ['title' => 'Lu only', 'due' => date('Y-m-d')], $auth2);
    expect(Push::sent('https://push.example.com/send/kai'))->toHaveCount(0);
    expect(post('/api/devices', ['token' => '{"endpoint":"https://x.example","keys":{"p256dh":"bad"}}', 'platform' => 'web'], $auth))->toHaveStatus(422);
});
