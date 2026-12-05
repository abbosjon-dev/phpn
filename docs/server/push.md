# Push notifications (server)

`Phpn\Push` sends notifications from the server: **FCM HTTP v1** (Android; iOS and web too when the app
uses Firebase), **APNs** (iOS, token-based) and **Web Push** (browsers, and Android phones through
[UnifiedPush](https://unifiedpush.org) — RFC 8030 with RFC 8291 encryption and RFC 8292 VAPID). How a phpn app
receives them (`push_subscribe()`, `on_push()`) is in [Notifications (app)](../ui/notifications.md#remote-push).

```php
// server.php
use Phpn\Push;

Push::fcm(getenv('FCM_CREDENTIALS'));        // the service-account JSON from the Firebase console (path, JSON or array)
Push::apns(keyId: 'ABC123DEFG', teamId: 'TEAM123456', key: 'AuthKey_ABC123DEFG.p8',
    bundleId: 'com.example.tasks', production: true);
Push::vapid(getenv('VAPID_PUBLIC_KEY'), getenv('VAPID_PRIVATE_KEY'), 'mailto:ops@example.com'); // Web Push (phpn push:vapid)
Push::routes($server, '/api/devices', middleware: 'auth');   // the app reports its token

// anywhere (best in a queued job: docs/server/queue-jobs.md)
Push::send($token, title: 'Report ready', body: 'Tap to open', data: ['report' => 7]);
Push::send([$t1, $t2], body: '…', options: ['badge' => 3, 'sound' => 'default', 'channel' => 'reminders']);
Push::toUser($user->id, title: 'New message', body: $text);   // every device registered for the user
Push::webpush($subscription, ['title' => 'Hi', 'body' => '…']);  // one browser / UnifiedPush subscription
```

The channel follows the token: a Web Push subscription or endpoint URL goes out as Web Push, 64 hex digits to
APNs (unless FCM is configured and the platform is not given as `apns`), anything else to FCM.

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
| `url`, `icon` | Web Push: the page a tap opens, the notification icon |
| `urgency`, `topic` | Web Push: `very-low` … `high` (`priority: high` maps to `high`); a topic replaces an undelivered message (`collapse` too) |

`data` values are sent as strings (FCM requires it; arrays as JSON). Without a title and body an APNs message is a
silent background notification (`content-available`).

## Web Push

```bash
phpn push:vapid            # VAPID_PUBLIC_KEY=B… VAPID_PRIVATE_KEY=…  (base64url, P-256; --json for JSON)
```

The public key goes into the app (`push_subscribe($publicKey)` — the tasks example fetches it from
`GET /api/push/key`), the private key stays on the server: `Push::vapid($public, $private, 'mailto:you@example.com')`.
A subscription is the JSON the browser (or phpn's UnifiedPush receiver on Android) produces —
`{"endpoint": "https://…", "keys": {"p256dh": "…", "auth": "…"}}` — and is registered like any device token:

```php
Push::register($subscriptionJson, 'web', $userId);   // stored by its endpoint, with its keys
Push::send($endpoint, title: 'Due today', body: 'Pay rent', data: ['task' => 3], options: ['url' => '/task/3']);
Push::webpush($subscriptionJson, 'any text or array', ['ttl' => 3600, 'urgency' => 'high', 'topic' => 'task-3']);
```

`send()` builds the payload `{"title", "body", "data", "url"?, "tag"?, "icon"?}` (`Push::webpushPayload()`), which
the app's service worker and the Android receiver turn into a notification. Each message is encrypted for the
subscription (`Content-Encoding: aes128gcm`: a fresh P-256 key and salt per message, ECDH + HKDF-SHA256 +
AES-128-GCM, max ~4 KB of payload) and POSTed to the endpoint with `TTL` (default 4 weeks) and
`Authorization: vapid t=<ES256 JWT, 12 h>, k=<public key>`. 201/202 is success; 404/410 means the user unsubscribed
and the endpoint is removed from the registry. An endpoint registered without keys (a plain UnifiedPush endpoint)
gets the payload unencrypted. Building blocks for tests and own receivers: `Push::encrypt()`, `Push::decrypt()`,
`Push::subscription()`, `Push::vapidHeader()`, `Push::vapidKeys()`.

Web Push uses only HTTP/1.1 (no HTTP/2 needed), so it works from servers built for any target that has a signing backend.

## Device registry

`Push::register($token, 'android'|'ios'|'web', $userId)`, `Push::unregister($token)`, `Push::devices($userId)` keep
tokens in a `push_devices` table (created on first use; `Push::$db`, `Push::$table`; Web Push keys in its `p256dh`
and `auth` columns, added to an older table automatically). `Push::routes()` adds `POST {token, platform}` (201;
`token` may be a subscription's JSON, or send `{subscription: {...}, platform}`) and `DELETE {token}` (204) for the
app; the owner is the signed-in user (`auth()->id()`) or what `user: fn (Request $r) => …` returns. A token
registered again moves to the new user. The platform of a token not in the registry is guessed: an URL or a
subscription is Web Push, 64 hex digits is APNs, anything else FCM.

## How it works

- **FCM**: a JWT signed with the service account's RSA key (RS256) is exchanged at Google's OAuth2 endpoint for an
  access token (cached until a minute before it expires), then `POST https://fcm.googleapis.com/v1/projects/<id>/messages:send`.
- **APNs**: a provider JWT signed with the `.p8` EC key (ES256), reused for 50 minutes, then
  `POST https://api.push.apple.com/3/device/<token>` (`production: false`: the sandbox) with `apns-topic` = bundle id.
- **Web Push**: see above; ECDH, AES-GCM and the raw P-256 keys come from the same backend as the signatures.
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
scheduled daily by `RemindDueTasks`), and `tests/ReminderTest.php` checks it with `Push::fake()`. After sign-in the
app registers its token (`AuthStore::enablePush()`); `tests/PushTest.php` checks that a browser subscription, a
UnifiedPush endpoint, an APNs token and an FCM token of one user each get the reminder through their own channel.
`tests/cases/63_webpush` checks the encryption against the RFC 8291 test vector and sends to a fake push service
written in plain PHP + openssl, which decrypts the messages and verifies the VAPID JWT independently.
