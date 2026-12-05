<?php
// phpn: receiving remote push notifications in an app (runtime/mod_push.c; docs/ui/notifications.md).
//
//   on_push(function (array $e): void {
//       match ($e['type']) {
//           'token'   => http($server)->post('/api/devices', ['token' => $e['token'], 'platform' => $e['platform']]),
//           'message' => toast($e['title']),     // arrived while the app runs (in front: no system notification)
//           'open'    => go('/inbox'),           // the user tapped a notification
//           'error'   => error_log($e['error']), // no permission, no push service / distributor ...
//       };
//   });
//   push_subscribe($vapidPublicKey);   // web / Android (UnifiedPush): the VAPID public key; iOS: ignored
//
// Events are polled by the UI loop every frame (PhpnLoop); console programs call PhpnLoop::run().

/** the push event queue of the app */
final class PhpnPush
{
    /** @var list<\Closure> */
    public static array $handlers = [];
    private static bool $polling = false;

    public static function listen(\Closure $handler): void
    {
        self::$handlers[] = $handler;
        if (!self::$polling) {
            self::$polling = true;
            \PhpnLoop::$tasks[] = fn (): bool => self::poll();
        }
    }

    /** delivers the waiting events; true when there were any (the UI redraws) */
    public static function poll(): bool
    {
        $any = false;
        for ($i = 0; $i < 32 && ($raw = __push_poll()) !== null; $i++) {
            $e = self::event((string)$raw[0], (string)$raw[1]);
            foreach (self::$handlers as $h) {
                $h($e);
            }
            $any = true;
        }
        return $any;
    }

    /**
     * the event array of a raw [type, data] pair: token -> ['type' => 'token', 'token', 'platform'];
     * message / open -> ['type', 'title', 'body', 'data' (array), 'url' (?string), 'payload' (the text received)];
     * error -> ['type' => 'error', 'error']
     */
    public static function event(string $type, string $data): array
    {
        if ($type === 't') {
            return ['type' => 'token', 'token' => $data, 'platform' => push_platform()];
        }
        if ($type === 'e') {
            return ['type' => 'error', 'error' => $data];
        }
        $p = json_decode($data, true);
        $title = '';
        $body = $data;
        $extra = [];
        $url = null;
        if (is_array($p)) {
            $n = is_array($p['notification'] ?? null) ? $p['notification'] : $p; // FCM-style {"notification": {...}}
            $title = (string)($n['title'] ?? '');
            $body = (string)($n['body'] ?? $n['message'] ?? '');
            $extra = is_array($p['data'] ?? null) ? $p['data'] : array_diff_key($p, ['title' => 1, 'body' => 1, 'message' => 1, 'notification' => 1]);
            $url = isset($p['url']) ? (string)$p['url'] : (isset($extra['url']) && is_string($extra['url']) ? $extra['url'] : null);
        }
        return ['type' => $type === 'o' ? 'open' : 'message', 'title' => $title, 'body' => $body, 'data' => $extra, 'url' => $url, 'payload' => $data];
    }
}

/** handles push events (token, message, open, error): see the top of this file */
function on_push(\Closure $handler): void
{
    PhpnPush::listen($handler);
}
