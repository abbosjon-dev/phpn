# Push notifications (server)

`Phpn\Push` sends notifications to phones from the server: **FCM HTTP v1** (Android; iOS and web too when the app
uses Firebase) and **APNs** (iOS, token-based). For notifications the app shows itself, see
[Notifications (app)](../ui/notifications.md) — including what a phpn app can and cannot receive today.

```php
// server.php
use Phpn\Push;

Push::fcm(getenv('FCM_CREDENTIALS'));        // the service-account JSON from the Firebase console (path, JSON or array)
Push::apns(keyId: 'ABC123DEFG', teamId: 'TEAM123456', key: 'AuthKey_ABC123DEFG.p8',
    bundleId: 'com.example.tasks', production: true);
Push::routes($server, '/api/devices', middleware: 'auth');   // the app reports its token

// anywhere (best in a queued job: docs/server/queue-jobs.md)
Push::send($token, title: 'Report ready', body: 'Tap to open', data: ['report' => 7]);
Push::send([$t1, $t2], body: '…', options: ['badge' => 3, 'sound' => 'default', 'channel' => 'reminders']);
Push::toUser($user->id, title: 'New message', body: $text);   // every device registered for the user
```

`send()` returns one result per token: `['token', 'platform', 'ok', 'status', 'id', 'error']` (`error`: the
service's code, e.g. `UNREGISTERED`, `BadDeviceToken`). Tokens the service reports as gone are removed from the registry.

| Option | Meaning |
|---|---|
| `sound`, `badge` | iOS sound / badge number (FCM: passed in its `apns` part) |
| `image` | picture URL (FCM) |
| `priority` | `high` or `normal` (FCM Android) |
| `ttl` | seconds the service keeps an undelivered message |
| `collapse` | a newer message with the same key replaces the older one |
| `channel` | Android notification channel id |
| `android`, `apns`, `webpush` | arrays merged into that part of the FCM message |
| `headers` | extra APNs request headers |

`data` values are sent as strings (FCM requires it; arrays as JSON). Without a title and body an APNs message is a
silent background notification (`content-available`).

## Device registry

`Push::register($token, 'android'|'ios'|'web', $userId)`, `Push::unregister($token)`, `Push::devices($userId)` keep
tokens in a `push_devices` table (created on first use; `Push::$db`, `Push::$table`). `Push::routes()` adds
`POST {token, platform}` (201) and `DELETE {token}` (204) for the app; the owner is the signed-in user
(`auth()->id()`) or what `user: fn (Request $r) => …` returns. A token registered again moves to the new user.
The platform of a token not in the registry is guessed: 64 hex digits is APNs, anything else FCM.

## How it works

- **FCM**: a JWT signed with the service account's RSA key (RS256) is exchanged at Google's OAuth2 endpoint for an
  access token (cached until a minute before it expires), then `POST https://fcm.googleapis.com/v1/projects/<id>/messages:send`.
- **APNs**: a provider JWT signed with the `.p8` EC key (ES256), reused for 50 minutes, then
  `POST https://api.push.apple.com/3/device/<token>` (`production: false`: the sandbox) with `apns-topic` = bundle id.
- Signing is `Phpn\Jwt` (also usable on its own: `Jwt::encode($claims, $pem, 'RS256')`, `Jwt::decode($jwt, $publicPem)`,
  HS256 too) over `runtime/mod_sign.c`: the mbedTLS library phpn already builds for HTTPS (Android, Windows, and
  native when `~/.cache/phpn/native/mbedtls` exists), otherwise OpenSSL's libcrypto on native builds
  (`PHPN_SIGN=openssl` forces it). On targets with neither (web, iOS) `Jwt::sign()` throws.
- **APNs needs HTTP/2.** phpn's own HTTP client speaks HTTP/1.1; native builds send APNs requests through libcurl
  with HTTP/2. On other targets (a server built for Windows, say) APNs throws unless you plug in a transport —
  or send iOS notifications through FCM (Firebase relays them to APNs), which needs only HTTP/1.1.

```php
// a custom transport (an HTTP/2 proxy, a queue to another service, a test double)
Push::$transport = function (string $method, string $url, array $headers, string $body, bool $http2): array {
    // ...
    return [$status, $responseBody];
};
```

## Development and tests

```php
Push::log();          // print each message to STDERR (or Push::log('push.log'))
Push::fake();         // keep them in memory
post('/api/orders', [...]);
expect(Push::sent('device-token'))->toHaveCount(1);
expect(Push::sent()[0]['payload']['message']['notification']['title'])->toBe('Order received');
```

The payload builders are public: `Push::fcmMessage($token, $title, $body, $data, $options)` and
`Push::apnsPayload($title, $body, $data, $options)`.

The tasks example (`examples/tasks`) queues a reminder for tasks due today (`app/Jobs/SendTaskReminder.php`,
scheduled daily by `RemindDueTasks`), and `tests/ReminderTest.php` checks it with `Push::fake()`.
