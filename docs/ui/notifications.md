# Notifications (app)

`notify()` shows a local notification — one the app posts itself, now:

```php
notify('Due today', 'Pay the rent');            // title, body
notify('Download finished', $name, 7);          // id: the same id replaces the previous notification
if (!notify('Hi')) { toast('Hi'); }             // false: it could not be shown here
```

| Platform | How | Notes |
|---|---|---|
| Android | `NotificationManager` over JNI, channel "phpn" (Android 8+) | `POST_NOTIFICATIONS` is added to the manifest and asked for on the first `notify()` on Android 13+; notifications posted before the user answers are dropped. A tap opens the app. Small icon: the app icon |
| iOS | `UNUserNotificationCenter` | authorization asked for on the first call; shown as a banner also while the app is in front. **Compiles only in CI, not yet run on a device** |
| Web | Notification API (a service worker's `showNotification()` in the installable build) | the browser asks for permission; denied → `false`. Chrome on Android needs the PWA build (service worker) |
| Linux | `notify-send` (libnotify) | `false` when it is not installed |
| macOS | `osascript -e 'display notification …'` | shown under "Script Editor" |
| Windows | notification-area balloon (`Shell_NotifyIcon`), a toast on Windows 10/11 | no toast actions; the icon is removed when the program exits |
| headless (tests) | a line on stderr: `[notification] title: body` | |

`PHPN_NOTIFY=log` prints instead of showing (any platform), `PHPN_NOTIFY=off` turns them off.

Not supported yet: scheduling a notification for later while the app is closed (Android `AlarmManager` needs a
`BroadcastReceiver` class, which the code-free NativeActivity APK does not have), actions/buttons, images.
While the app runs, check due items on a timer and call `notify()` — the tasks example shows a notification for each
open task due today (`TaskStore::remindDue()`).

## Remote push

The server sends with [`Phpn\Push`](../server/push.md); the app subscribes and gets the messages as events:

```php
on_push(function (array $e): void {
    match ($e['type']) {
        'token'   => http($server)->post('/api/devices', ['token' => $e['token'], 'platform' => $e['platform']]),
        'message' => toast("{$e['title']}: {$e['body']}"),  // arrived while the app is open: no system notification
        'open'    => go('/task/' . ($e['data']['task'] ?? '')), // the user tapped a notification (web, iOS)
        'error'   => error_log($e['error']),               // no permission, no push service / distributor ...
    };
});
$token = push_subscribe($vapidPublicKey);   // null: not known yet (a 'token' event follows) or not available
```

| Function | |
|---|---|
| `push_subscribe(string $vapidPublicKey = ''): ?string` | asks for permission and registers with the push service; the token for the server (a Web Push subscription JSON, an APNs device token in hex) or `null` |
| `push_token(): ?string` | the last known token, without registering |
| `push_platform(): string` | `web`, `android`, `ios` or `''` — the `platform` for `POST /api/devices` |
| `on_push(Closure $fn)` | events: `token` (`token`, `platform`), `message` / `open` (`title`, `body`, `data`, `url`, `payload`: the text received), `error` (`error`) |

Events are delivered by the UI loop (every frame); a console program calls `PhpnLoop::run()`. When the app is not
in front the system shows the notification itself (title and body of the payload) and a tap opens the app.

| Platform | Service | How | Status |
|---|---|---|---|
| Web | Web Push (the browser's push service) | the service worker of the installable build (`sw.js`) shows the notification, or forwards it to the open page; `notificationclick` focuses the app (or opens `url`) and sends `open`. The token is the `PushSubscription` JSON; `push_subscribe()` needs the server's VAPID public key | push → page → `on_push` checked in headless Chromium; subscribing needs a real browser (and https:// or http://localhost) |
| Android | [UnifiedPush](https://unifiedpush.org): a distributor app (ntfy, NextPush, Sunup, …) keeps the connection | the APK gets a small receiver (`runtime/android/push/`, `classes.dex`, ~16 KB) that registers with the distributor, decrypts the messages (RFC 8291) and shows a notification while the app is in the background. The token is a Web Push subscription JSON, so the server sends exactly as for a browser | builds into the APK; decryption tested on a JVM against `Phpn\Push`; not yet run against a distributor on a device |
| iOS | APNs | `registerForRemoteNotifications`; the exported Xcode project gets the `aps-environment` entitlement (`App.entitlements`) and the `remote-notification` background mode. The token is the device token in hex | compiled in CI only, not run on a device |
| Desktop, tests | none | `push_subscribe()` returns `$PHPN_PUSH_TOKEN` (and a `token` event) — to try the registration flow | |

Notes per platform:

- **Web**: browsers ask for permission only after a user action — call `push_subscribe()` from a tap (the tasks
  example does it right after sign-in). Without the service worker (a page that is not the installable build, or
  `file://`) the result is `null` with an `error` event. A message that arrives while a page of the app is visible
  is not shown by the system; `on_push` gets it. When the browser renews the subscription, a `token` event follows.
- **Android**: the user needs a distributor app (without one, `push_subscribe()` returns `null` and an `error`
  event says so); with several, the first one found is used. Registration happens again at every
  `push_subscribe()` (the UnifiedPush spec asks for it at each start); the endpoint comes in a `token` event (or
  as the result, once known). Android 13+ asks for `POST_NOTIFICATIONS` (added to the manifest). Messages that arrive
  while the process is not running are shown as notifications, but only messages received while the process lives
  reach `on_push`. **Firebase Cloud Messaging is not built in**: it needs Google's SDK (`firebase-messaging` and
  Play services in the APK, a `google-services.json`, a `FirebaseMessagingService`), which a code-free NativeActivity
  APK does not carry. An app can still register an FCM token it got another way, and `Push::send()` delivers to it.
- **iOS**: enable *Push Notifications* for the App ID in the Apple Developer account; the generated project
  asks for `aps-environment = development`, and an App Store / TestFlight export takes `production` from the
  distribution profile. The server needs `Push::apns(…)` (or FCM with your APNs key uploaded to Firebase).
  Alerts that arrive while the app is in front go to `on_push` (no banner); silent pushes (`content-available`)
  too. Not yet tried on a device.
