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

## Remote push: current status

Sending from the server works (FCM, APNs — [Push notifications (server)](../server/push.md)). **Receiving** them in a
phpn app is not built in yet:

- **Android**: an FCM registration token comes from Google Play services through the Firebase SDK
  (`FirebaseMessaging.getInstance().getToken()` and a `FirebaseMessagingService` subclass). A phpn APK is a
  NativeActivity without Java code or Gradle dependencies, so it cannot get a token or receive FCM messages today.
  Workable paths, none implemented: bundle Firebase (a `classes.dex` with firebase-messaging and its
  `google-services.json`) and call it over JNI; or use [UnifiedPush](https://unifiedpush.org/) with a distributor
  such as ntfy (no Google services; an HTTP endpoint per device that the server POSTs to); or poll / keep a WebSocket
  open while the app runs and call `notify()`.
- **iOS**: receiving APNs needs the Push Notifications capability (an entitlement in the Xcode project) and
  `registerForRemoteNotifications` in the app delegate to get the device token. The exported Xcode project has
  neither yet.
- **Web**: Web Push needs a service-worker `push` handler and VAPID-signed requests (ES256 + payload encryption)
  from the server; not implemented.

Until then, a phpn app that registers a token obtained another way (`POST /api/devices`) gets server pushes like any
other app.
