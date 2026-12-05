<?php
// phpn push notifications, server side (docs/server/push.md): FCM HTTP v1 (Android, also iOS/web through Firebase),
// APNs (iOS, token-based auth) and Web Push (browsers, UnifiedPush on Android: RFC 8030 + 8291 aes128gcm + 8292 VAPID).
//
//   Push::fcm('firebase-service-account.json');                  // project_id, client_email, private_key
//   Push::apns(keyId: 'ABC123', teamId: 'TEAM42', key: 'AuthKey_ABC123.p8', bundleId: 'com.example.app');
//   Push::send($token, title: 'Report ready', body: 'Tap to open', data: ['id' => 7]);
//   Push::toUser($user->id, title: '...', body: '...');           // every registered device of a user
//   Push::routes($server, '/api/devices', middleware: 'auth');    // POST {token, platform} / DELETE {token}
//   Push::vapid($publicKey, $privateKey, 'mailto:ops@example.com'); // Web Push (keys: phpn push:vapid)
//   Push::webpush($subscription, ['title' => 'Hi', 'body' => '…']); // a browser / UnifiedPush subscription
//
//   Push::fake();  ...  Push::sent();                             // tests: nothing leaves the process
//   Push::log();                                                  // development: messages go to STDERR
//
// FCM: a service-account JWT (RS256) is exchanged for an OAuth2 access token (cached ~1 hour), then
// POST https://fcm.googleapis.com/v1/projects/<id>/messages:send. APNs: a provider JWT (ES256, cached 50 minutes),
// POST https://api.push.apple.com/3/device/<token> over HTTP/2 — native builds (libcurl) only; elsewhere set
// Push::$transport. Web Push: the payload is encrypted for the subscription (ECDH P-256 + HKDF + AES-128-GCM) and
// POSTed to its endpoint with a VAPID JWT (ES256); a subscription (JSON {endpoint, keys: {p256dh, auth}}) is a device
// token like the others (its endpoint is the key). Tokens the services report as invalid are removed from the registry.

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Web\Db;

final class Push
{
    /** service account (FCM): project_id, client_email, private_key, token_uri */
    public static ?array $fcm = null;
    /** APNs: keyId, teamId, key (PEM), bundleId, production */
    public static ?array $apns = null;
    /** 'live' (default when configured), 'log' (STDERR), 'fake' (recorded) */
    public static string $driver = 'live';
    /** @var list<array{token: string, platform: string, title: string, body: string, data: array, payload: array}> */
    private static array $sent = [];
    /** where Push::log() writes (null: STDERR) */
    public static ?string $logFile = null;
    /**
     * the HTTP client: fn (string $method, string $url, array $headers, string $body, bool $http2): array{0: int, 1: string}
     * (status, body). Default: phpn's http() transport; HTTP/2 through libcurl.
     */
    public static ?\Closure $transport = null;
    /** device registry table and connection (null: db()) */
    public static string $table = 'push_devices';
    public static ?Db $db = null;
    private static ?array $fcmToken = null;
    private static ?array $apnsJwt = null;
    private static bool $tableReady = false;
    /** Web Push VAPID: publicKey (65 bytes), privateKey (32 bytes) — raw, not base64 — and subject (mailto: / https:) */
    public static ?array $vapid = null;
    /** VAPID JWTs per audience (push service origin): [jwt, expires] */
    private static array $vapidJwt = [];

    /** FCM: the service-account JSON (a file path, the JSON text, or the decoded array) */
    public static function fcm(string|array $serviceAccount): void
    {
        if (is_string($serviceAccount)) {
            $text = str_starts_with(ltrim($serviceAccount), '{') ? $serviceAccount : @file_get_contents($serviceAccount);
            if (!is_string($text)) {
                throw new \RuntimeException("cannot read the FCM service account file: $serviceAccount");
            }
            $serviceAccount = json_decode($text, true);
        }
        if (!is_array($serviceAccount) || !isset($serviceAccount['project_id'], $serviceAccount['client_email'], $serviceAccount['private_key'])) {
            throw new \InvalidArgumentException('FCM service account needs project_id, client_email and private_key');
        }
        $serviceAccount['token_uri'] ??= 'https://oauth2.googleapis.com/token';
        self::$fcm = $serviceAccount;
        self::$fcmToken = null;
    }

    /** APNs token auth: the .p8 key (path or PEM text), its key id, your team id and the app's bundle id */
    public static function apns(string $keyId, string $teamId, string $key, string $bundleId, bool $production = true): void
    {
        if (!str_contains($key, '-----BEGIN')) {
            $pem = @file_get_contents($key);
            if (!is_string($pem)) {
                throw new \RuntimeException("cannot read the APNs key: $key");
            }
            $key = $pem;
        }
        self::$apns = ['keyId' => $keyId, 'teamId' => $teamId, 'key' => $key, 'bundleId' => $bundleId, 'production' => $production];
        self::$apnsJwt = null;
    }

    /** tests: record messages instead of sending them */
    public static function fake(): void
    {
        self::$driver = 'fake';
        self::$sent = [];
    }

    /** development: print messages (STDERR or a file) instead of sending them */
    public static function log(?string $file = null): void
    {
        self::$driver = 'log';
        self::$logFile = $file;
    }

    /** @return list<array{token: string, platform: string, title: string, body: string, data: array, payload: array}> recorded (fake / log) */
    public static function sent(?string $token = null): array
    {
        if ($token === null) {
            return self::$sent;
        }
        $out = [];
        foreach (self::$sent as $m) {
            if ($m['token'] === $token) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /**
     * send one notification to one token or a list of tokens.
     * $platform: android | ios | web (null: the registry's, else a 64-hex-digit token is APNs, anything else FCM).
     * $options: sound, badge (iOS), image, ttl (seconds), collapse (key), priority (high | normal), channel (Android
     * channel id), android / apns / webpush (merged into that part of the FCM message), headers (APNs).
     * @return list<array{token: string, platform: string, ok: bool, status: int, id: ?string, error: ?string}>
     */
    public static function send(string|array $to, string $title = '', string $body = '', array $data = [], ?string $platform = null,
                                array $options = []): array
    {
        $out = [];
        foreach ((array)$to as $token) {
            $token = (string)$token;
            $p = $platform ?? self::platformOf($token);
            $out[] = self::sendOne($token, $p, $title, $body, $data, $options);
        }
        return $out;
    }

    /** every registered device of a user */
    public static function toUser(int|string $userId, string $title = '', string $body = '', array $data = [], array $options = []): array
    {
        $out = [];
        foreach (self::devices($userId) as $d) {
            $out[] = self::sendOne($d['token'], $d['platform'], $title, $body, $data, $options);
        }
        return $out;
    }

    private static function sendOne(string $token, string $platform, string $title, string $body, array $data, array $options): array
    {
        if (str_starts_with($token, '{') || str_starts_with($token, 'https://') || str_starts_with($token, 'http://')) {
            return self::sendWeb($token, $platform, $title, $body, $data, $options);
        }
        $apple = $platform === 'ios' && self::$fcm === null || $platform === 'apns';
        $payload = $apple ? self::apnsPayload($title, $body, $data, $options) : ['message' => self::fcmMessage($token, $title, $body, $data, $options)];
        $platform = $platform === 'apns' ? 'ios' : $platform;
        if (self::$driver === 'fake' || self::$driver === 'log') {
            self::$sent[] = ['token' => $token, 'platform' => $platform, 'title' => $title, 'body' => $body, 'data' => $data, 'payload' => $payload];
            if (self::$driver === 'log') {
                $line = '[push] ' . ($apple ? 'apns' : 'fcm') . " $platform " . substr($token, 0, 16) . '… ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                self::$logFile !== null ? file_put_contents(self::$logFile, $line, FILE_APPEND) : fwrite(STDERR, $line);
            }
            return ['token' => $token, 'platform' => $platform, 'ok' => true, 'status' => 200, 'id' => 'fake-' . count(self::$sent), 'error' => null];
        }
        try {
            $r = $apple ? self::postApns($token, $payload, $options) : self::postFcm($payload);
        } catch (\Throwable $e) {
            return ['token' => $token, 'platform' => $platform, 'ok' => false, 'status' => 0, 'id' => null, 'error' => $e->getMessage()];
        }
        $r = ['token' => $token, 'platform' => $platform] + $r;
        if (!$r['ok'] && in_array($r['error'], ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND', 'BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic'], true)
            && ($r['status'] === 404 || $r['status'] === 410 || $r['status'] === 400)) {
            try {
                self::unregister($token);
            } catch (\Throwable $e) {
                // no registry table: nothing to clean up
            }
        }
        return $r;
    }

    /** android / ios / web: the registry's platform for a token, else a guess (APNs tokens are 64 hex digits) */
    public static function platformOf(string $token): string
    {
        try {
            $sub = str_starts_with($token, '{') ? self::subscription($token) : null;
            $rows = self::table()->where('token', $sub['endpoint'] ?? $token)->limit(1)->all();
            if ($rows) {
                return (string)$rows[0]['platform'];
            }
        } catch (\Throwable $e) {
            // no database: guess
        }
        if (str_starts_with($token, '{') || str_starts_with($token, 'https://') || str_starts_with($token, 'http://')) {
            return 'web';
        }
        return preg_match('/^[0-9a-fA-F]{64}$/', $token) ? 'ios' : 'android';
    }

    /** the FCM HTTP v1 "message" object */
    public static function fcmMessage(string $token, string $title, string $body, array $data = [], array $options = []): array
    {
        $m = ['token' => $token];
        $n = [];
        if ($title !== '') {
            $n['title'] = $title;
        }
        if ($body !== '') {
            $n['body'] = $body;
        }
        if (isset($options['image'])) {
            $n['image'] = (string)$options['image'];
        }
        if ($n) {
            $m['notification'] = $n;
        }
        if ($data) {
            $d = [];
            foreach ($data as $k => $v) {
                $d[(string)$k] = is_string($v) ? $v : (is_int($v) || is_float($v) || is_bool($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v) : json_encode($v));
            }
            $m['data'] = $d; // FCM data values must be strings
        }
        $android = [];
        if (isset($options['priority'])) {
            $android['priority'] = $options['priority'] === 'high' ? 'HIGH' : 'NORMAL';
        }
        if (isset($options['ttl'])) {
            $android['ttl'] = (int)$options['ttl'] . 's';
        }
        if (isset($options['collapse'])) {
            $android['collapse_key'] = (string)$options['collapse'];
        }
        $an = [];
        if (isset($options['channel'])) {
            $an['channel_id'] = (string)$options['channel'];
        }
        if (isset($options['sound'])) {
            $an['sound'] = (string)$options['sound'];
        }
        if ($an) {
            $android['notification'] = $an;
        }
        if (isset($options['android']) && is_array($options['android'])) {
            $android = self::merge($android, $options['android']);
        }
        if ($android) {
            $m['android'] = $android;
        }
        $aps = [];
        if (isset($options['sound'])) {
            $aps['sound'] = (string)$options['sound'];
        }
        if (isset($options['badge'])) {
            $aps['badge'] = (int)$options['badge'];
        }
        $apns = $aps ? ['payload' => ['aps' => $aps]] : [];
        if (isset($options['apns']) && is_array($options['apns'])) {
            $apns = self::merge($apns, $options['apns']);
        }
        if ($apns) {
            $m['apns'] = $apns;
        }
        if (isset($options['webpush']) && is_array($options['webpush'])) {
            $m['webpush'] = $options['webpush'];
        }
        return $m;
    }

    /** nested arrays merged key by key ($b wins), like array_replace_recursive() */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = is_array($v) && isset($a[$k]) && is_array($a[$k]) ? self::merge($a[$k], $v) : $v;
        }
        return $a;
    }

    /** the APNs JSON payload: {"aps": {"alert": {...}, "sound": ..., "badge": ...}, ...data} */
    public static function apnsPayload(string $title, string $body, array $data = [], array $options = []): array
    {
        $alert = [];
        if ($title !== '') {
            $alert['title'] = $title;
        }
        if ($body !== '') {
            $alert['body'] = $body;
        }
        $aps = [];
        if ($alert) {
            $aps['alert'] = $alert;
        } else {
            $aps['content-available'] = 1; // a silent (background) notification
        }
        if ($alert || isset($options['sound'])) {
            $aps['sound'] = (string)($options['sound'] ?? 'default');
        }
        if (isset($options['badge'])) {
            $aps['badge'] = (int)$options['badge'];
        }
        $out = ['aps' => $aps];
        foreach ($data as $k => $v) {
            if ($k !== 'aps') {
                $out[(string)$k] = $v;
            }
        }
        return $out;
    }

    private static function http(string $method, string $url, array $headers, string $body, bool $http2): array
    {
        $t = self::$transport;
        if ($t !== null) {
            $r = $t($method, $url, $headers, $body, $http2);
            return [(int)$r[0], (string)$r[1]];
        }
        $r = $http2 ? \Phpn\Net\__fetch_send_h2($method, $url, $headers, $body, 15.0) : \Phpn\Net\__fetch_send($method, $url, $headers, $body, 15.0);
        return [(int)$r[0], (string)$r[2]];
    }

    /** the OAuth2 access token for FCM (service-account JWT grant), cached until a minute before it expires */
    public static function fcmAccessToken(): string
    {
        $sa = self::$fcm ?? throw new \RuntimeException('FCM is not configured: Push::fcm(service-account.json)');
        $now = Clock::now();
        if (self::$fcmToken !== null && self::$fcmToken[1] > $now + 60) {
            return self::$fcmToken[0];
        }
        $jwt = Jwt::encode([
            'iss' => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $sa['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], (string)$sa['private_key'], 'RS256', isset($sa['private_key_id']) ? ['kid' => (string)$sa['private_key_id']] : []);
        [$status, $body] = self::http('POST', (string)$sa['token_uri'], ['Content-Type' => 'application/x-www-form-urlencoded'],
            'grant_type=' . rawurlencode('urn:ietf:params:oauth:grant-type:jwt-bearer') . '&assertion=' . $jwt, false);
        $j = json_decode($body, true);
        if ($status !== 200 || !is_array($j) || !isset($j['access_token'])) {
            $err = is_array($j) ? (string)($j['error_description'] ?? $j['error'] ?? '') : '';
            throw new \RuntimeException("FCM OAuth2 token request failed (HTTP $status)" . ($err !== '' ? ": $err" : ''));
        }
        self::$fcmToken = [(string)$j['access_token'], $now + (int)($j['expires_in'] ?? 3600)];
        return self::$fcmToken[0];
    }

    private static function postFcm(array $payload): array
    {
        $sa = self::$fcm ?? throw new \RuntimeException('FCM is not configured: Push::fcm(service-account.json)');
        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string)$sa['project_id']) . '/messages:send';
        [$status, $body] = self::http('POST', $url, ['Authorization' => 'Bearer ' . self::fcmAccessToken(),
            'Content-Type' => 'application/json; charset=UTF-8'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);
        $j = json_decode($body, true);
        if ($status === 200) {
            return ['ok' => true, 'status' => 200, 'id' => is_array($j) ? (string)($j['name'] ?? '') : '', 'error' => null];
        }
        $err = 'HTTP ' . $status;
        if (is_array($j) && isset($j['error'])) {
            $err = (string)($j['error']['status'] ?? $err);
            foreach ((array)($j['error']['details'] ?? []) as $d) {
                if (is_array($d) && isset($d['errorCode'])) {
                    $err = (string)$d['errorCode']; // UNREGISTERED, INVALID_ARGUMENT, QUOTA_EXCEEDED ...
                }
            }
        }
        return ['ok' => false, 'status' => $status, 'id' => null, 'error' => $err];
    }

    /** the APNs provider token (ES256), reused for 50 minutes (Apple refuses tokens older than an hour) */
    public static function apnsToken(): string
    {
        $c = self::$apns ?? throw new \RuntimeException('APNs is not configured: Push::apns(keyId:, teamId:, key:, bundleId:)');
        $now = Clock::now();
        if (self::$apnsJwt !== null && self::$apnsJwt[1] > $now - 3000) {
            return self::$apnsJwt[0];
        }
        $jwt = Jwt::encode(['iss' => $c['teamId'], 'iat' => $now], $c['key'], 'ES256', ['kid' => $c['keyId']]);
        self::$apnsJwt = [$jwt, $now];
        return $jwt;
    }

    private static function postApns(string $token, array $payload, array $options): array
    {
        $c = self::$apns ?? throw new \RuntimeException('APNs is not configured: Push::apns(keyId:, teamId:, key:, bundleId:)');
        $host = $c['production'] ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com';
        $alert = isset($payload['aps']['alert']);
        $headers = [
            'authorization' => 'bearer ' . self::apnsToken(),
            'apns-topic' => $c['bundleId'],
            'apns-push-type' => $alert ? 'alert' : 'background',
            'apns-priority' => $alert ? '10' : '5',
            'content-type' => 'application/json',
        ];
        if (isset($options['ttl'])) {
            $headers['apns-expiration'] = (string)(Clock::now() + (int)$options['ttl']);
        }
        if (isset($options['collapse'])) {
            $headers['apns-collapse-id'] = (string)$options['collapse'];
        }
        foreach ((array)($options['headers'] ?? []) as $k => $v) {
            $headers[(string)$k] = (string)$v;
        }
        [$status, $body] = self::http('POST', "$host/3/device/" . rawurlencode($token), $headers,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
        if ($status === 200) {
            return ['ok' => true, 'status' => 200, 'id' => null, 'error' => null];
        }
        $j = json_decode($body, true);
        return ['ok' => false, 'status' => $status, 'id' => null, 'error' => is_array($j) ? (string)($j['reason'] ?? "HTTP $status") : "HTTP $status"];
    }

    // ---------- Web Push (RFC 8030 / 8291 / 8292): browsers, UnifiedPush ----------

    /**
     * the application server's VAPID key pair (base64url, as `phpn push:vapid` prints it: public 65 bytes, private 32)
     * and a contact the push service can reach you at (mailto:… or https://…)
     */
    public static function vapid(string $publicKey, string $privateKey, string $subject = 'mailto:admin@localhost'): void
    {
        $pub = Jwt::unb64($publicKey);
        $priv = Jwt::unb64($privateKey);
        if (strlen($pub) !== 65 || $pub[0] !== "\x04" || strlen($priv) !== 32) {
            throw new \InvalidArgumentException('VAPID keys: a 65-byte public key and a 32-byte private key (base64url), see phpn push:vapid');
        }
        if (substr(__phpn_p256($priv), 32) !== $pub) {
            throw new \InvalidArgumentException('VAPID keys: the public key does not belong to the private key');
        }
        self::$vapid = ['publicKey' => $pub, 'privateKey' => $priv, 'subject' => $subject];
        self::$vapidJwt = [];
    }

    /** a new VAPID key pair: ['publicKey' => base64url, 'privateKey' => base64url] (the public one goes into the app) */
    public static function vapidKeys(): array
    {
        $k = __phpn_p256('');
        return ['publicKey' => Jwt::b64(substr($k, 32)), 'privateKey' => Jwt::b64(substr($k, 0, 32))];
    }

    /** the PEM (SEC 1 "EC PRIVATE KEY") of a raw P-256 key pair, for Jwt::encode(…, 'ES256') */
    public static function p256Pem(string $privateKey, string $publicKey): string
    {
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $privateKey . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00" . $publicKey;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /** the Authorization header of a Web Push request: "vapid t=<ES256 JWT>, k=<public key>" (RFC 8292) */
    public static function vapidHeader(string $endpoint): string
    {
        $v = self::$vapid ?? throw new \RuntimeException('VAPID is not configured: Push::vapid($publicKey, $privateKey, $subject)');
        $u = parse_url($endpoint);
        $aud = ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
        $now = Clock::now();
        if (!isset(self::$vapidJwt[$aud]) || self::$vapidJwt[$aud][1] < $now + 3600) {
            $exp = $now + 12 * 3600; // at most 24 hours (RFC 8292)
            $jwt = Jwt::encode(['aud' => $aud, 'exp' => $exp, 'sub' => $v['subject']], self::p256Pem($v['privateKey'], $v['publicKey']), 'ES256');
            self::$vapidJwt[$aud] = [$jwt, $exp];
        }
        return 'vapid t=' . self::$vapidJwt[$aud][0] . ', k=' . Jwt::b64($v['publicKey']);
    }

    /**
     * a subscription as ['endpoint', 'p256dh' (65 raw bytes), 'auth' (16 raw bytes)] — from the browser's
     * PushSubscription JSON ({endpoint, keys: {p256dh, auth}}, as text or decoded) or that array; null if it is not one.
     * An endpoint without keys (a plain UnifiedPush endpoint) has p256dh and auth null.
     */
    public static function subscription(string|array $s): ?array
    {
        if (is_string($s)) {
            if (str_starts_with($s, 'https://') || str_starts_with($s, 'http://')) {
                return ['endpoint' => $s, 'p256dh' => null, 'auth' => null];
            }
            $s = json_decode($s, true);
            if (!is_array($s)) {
                return null;
            }
        }
        $endpoint = (string)($s['endpoint'] ?? '');
        if (!preg_match('#^https?://#', $endpoint)) {
            return null;
        }
        $keys = is_array($s['keys'] ?? null) ? $s['keys'] : $s;
        $p256dh = isset($keys['p256dh']) ? (strlen((string)$keys['p256dh']) === 65 ? (string)$keys['p256dh'] : Jwt::unb64((string)$keys['p256dh'])) : null;
        $auth = isset($keys['auth']) ? (strlen((string)$keys['auth']) === 16 ? (string)$keys['auth'] : Jwt::unb64((string)$keys['auth'])) : null;
        if ($p256dh !== null && (strlen($p256dh) !== 65 || $p256dh[0] !== "\x04" || $auth === null || strlen($auth) < 16)) {
            return null;
        }
        return ['endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $p256dh === null ? null : $auth];
    }

    /** HKDF-SHA256 (RFC 5869) with an output of at most 32 bytes */
    private static function hkdf(string $salt, string $ikm, string $info, int $length): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
    }

    /** the content encryption key and nonce of an aes128gcm message (RFC 8291 section 3.4, RFC 8188 section 2.2) */
    private static function webpushKeys(string $ecdh, string $auth, string $uaPublic, string $asPublic, string $salt): array
    {
        $ikm = self::hkdf($auth, $ecdh, "WebPush: info\x00" . $uaPublic . $asPublic, 32);
        return [self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16), self::hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12)];
    }

    /**
     * the encrypted body of a Web Push message (Content-Encoding: aes128gcm, one record): salt (16) | record size (4) |
     * key id length (1) | the server's ephemeral public key (65) | AES-128-GCM ciphertext (with the 0x02 padding delimiter).
     * $p256dh, $auth: the subscription's keys (raw or base64url). $asPrivate and $salt are for tests (fixed values);
     * by default a new key pair and salt are made for every message. $pad: extra zero bytes that hide the length.
     */
    public static function encrypt(string $plaintext, string $p256dh, string $auth, ?string $asPrivate = null, ?string $salt = null, int $pad = 0): string
    {
        $ua = strlen($p256dh) === 65 ? $p256dh : Jwt::unb64($p256dh);
        $auth = strlen($auth) === 16 ? $auth : Jwt::unb64($auth);
        $rs = 4096;
        if (strlen($plaintext) + $pad + 17 > $rs) {
            throw new \LengthException('Web Push payload too large: at most ' . ($rs - 17) . ' bytes (push services accept ~4 KB)');
        }
        $pair = __phpn_p256($asPrivate ?? '');
        $asPublic = substr($pair, 32);
        $salt ??= random_bytes(16);
        [$cek, $nonce] = self::webpushKeys(__phpn_ecdh(substr($pair, 0, 32), $ua), $auth, $ua, $asPublic, $salt);
        $record = __phpn_aes_gcm(true, $cek, $nonce, $plaintext . "\x02" . str_repeat("\x00", $pad));
        return $salt . chr($rs >> 24 & 0xff) . chr($rs >> 16 & 0xff) . chr($rs >> 8 & 0xff) . chr($rs & 0xff) . chr(65) . $asPublic . $record;
    }

    /**
     * decrypts an aes128gcm Web Push body with the receiver's keys (raw or base64url): what a browser or a UnifiedPush
     * app does — useful in tests and for a phpn program that receives Web Push itself. Throws if it does not decrypt.
     */
    public static function decrypt(string $body, string $uaPrivate, string $uaPublic, string $auth): string
    {
        $uaPrivate = strlen($uaPrivate) === 32 ? $uaPrivate : Jwt::unb64($uaPrivate);
        $uaPublic = strlen($uaPublic) === 65 ? $uaPublic : Jwt::unb64($uaPublic);
        $auth = strlen($auth) === 16 ? $auth : Jwt::unb64($auth);
        if (strlen($body) < 21) {
            throw new \RuntimeException('not an aes128gcm message');
        }
        $salt = substr($body, 0, 16);
        $rs = (ord($body[16]) << 24) | (ord($body[17]) << 16) | (ord($body[18]) << 8) | ord($body[19]);
        $idlen = ord($body[20]);
        $asPublic = substr($body, 21, $idlen);
        if ($idlen !== 65 || $rs < 18) {
            throw new \RuntimeException('not a Web Push aes128gcm message (key id must be the 65-byte public key)');
        }
        [$cek, $nonce] = self::webpushKeys(__phpn_ecdh($uaPrivate, $asPublic), $auth, $uaPublic, $asPublic, $salt);
        $out = '';
        $records = str_split(substr($body, 21 + $idlen), $rs);
        foreach ($records as $i => $rec) {
            // the nonce of record $i: NONCE XOR $i (a 96-bit big-endian number; fewer than 2^31 records here)
            $iv = $nonce;
            for ($b = 11, $x = $i; $x > 0; $b--, $x >>= 8) {
                $iv[$b] = chr(ord($iv[$b]) ^ ($x & 0xff));
            }
            $plain = __phpn_aes_gcm(false, $cek, $iv, $rec);
            if ($plain === false) {
                throw new \RuntimeException('Web Push message does not decrypt (wrong keys or a damaged message)');
            }
            $plain = rtrim($plain, "\x00");
            $last = $i === count($records) - 1;
            if ($plain === '' || ord($plain[strlen($plain) - 1]) !== ($last ? 2 : 1)) {
                throw new \RuntimeException('Web Push message: bad padding');
            }
            $out .= substr($plain, 0, -1);
        }
        return $out;
    }

    /**
     * the JSON a phpn app (service worker, UnifiedPush receiver) turns into a notification:
     * {title, body, data, url?, tag?, icon?, image?}
     */
    public static function webpushPayload(string $title, string $body, array $data = [], array $options = []): array
    {
        $p = ['title' => $title, 'body' => $body];
        if ($data) {
            $p['data'] = $data;
        }
        foreach (['url', 'icon', 'image', 'badge'] as $k) {
            if (isset($options[$k])) {
                $p[$k] = (string)$options[$k];
            }
        }
        if (isset($options['collapse'])) {
            $p['tag'] = (string)$options['collapse'];
        }
        return $p;
    }

    /**
     * sends one Web Push message to a subscription (the browser's PushSubscription JSON, its decoded array, or the
     * endpoint of a registered device). $payload: text or an array (sent as JSON); '' sends a message without a body.
     * $options: ttl (seconds, default 4 weeks), urgency (very-low | low | normal | high), topic (a newer message
     * with the same topic replaces an undelivered one). An endpoint without keys gets the payload unencrypted
     * (UnifiedPush servers accept that).
     * @return array{token: string, platform: string, ok: bool, status: int, id: ?string, error: ?string}
     */
    public static function webpush(string|array $subscription, string|array $payload = '', array $options = []): array
    {
        $sub = self::subscription($subscription) ?? throw new \InvalidArgumentException('not a Web Push subscription (needs an endpoint URL)');
        if ($sub['p256dh'] === null && !str_starts_with((string)(is_string($subscription) ? $subscription : ''), '{')) {
            $sub = self::lookupSubscription($sub['endpoint']) ?? $sub;
        }
        $text = is_array($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $payload;
        $platform = (string)($options['platform'] ?? 'web');
        if (self::$driver === 'fake' || self::$driver === 'log') {
            $p = is_array($payload) ? $payload : ['text' => $payload];
            self::$sent[] = ['token' => $sub['endpoint'], 'platform' => $platform, 'title' => (string)($p['title'] ?? ''),
                'body' => (string)($p['body'] ?? ''), 'data' => is_array($p['data'] ?? null) ? $p['data'] : [], 'payload' => $p];
            if (self::$driver === 'log') {
                $line = "[push] webpush $platform " . substr($sub['endpoint'], 0, 40) . '… ' . $text . "\n";
                self::$logFile !== null ? file_put_contents(self::$logFile, $line, FILE_APPEND) : fwrite(STDERR, $line);
            }
            return ['token' => $sub['endpoint'], 'platform' => $platform, 'ok' => true, 'status' => 201, 'id' => 'fake-' . count(self::$sent), 'error' => null];
        }
        $headers = ['TTL' => (string)(int)($options['ttl'] ?? 2419200)];
        $urgency = $options['urgency'] ?? (($options['priority'] ?? '') === 'high' ? 'high' : null);
        if ($urgency !== null) {
            $headers['Urgency'] = (string)$urgency;
        }
        $topic = $options['topic'] ?? $options['collapse'] ?? null;
        if ($topic !== null && preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string)$topic)) {
            $headers['Topic'] = (string)$topic;
        }
        $body = '';
        if ($text !== '') {
            if ($sub['p256dh'] !== null) {
                $body = self::encrypt($text, $sub['p256dh'], (string)$sub['auth']);
                $headers['Content-Encoding'] = 'aes128gcm';
                $headers['Content-Type'] = 'application/octet-stream';
            } else {
                $body = $text;
                $headers['Content-Type'] = is_array($payload) ? 'application/json' : 'text/plain; charset=utf-8';
            }
        }
        if (self::$vapid !== null) {
            $headers['Authorization'] = self::vapidHeader($sub['endpoint']);
        }
        try {
            [$status, $resp] = self::http('POST', $sub['endpoint'], $headers, $body, false);
        } catch (\Throwable $e) {
            return ['token' => $sub['endpoint'], 'platform' => $platform, 'ok' => false, 'status' => 0, 'id' => null, 'error' => $e->getMessage()];
        }
        if ($status >= 200 && $status < 300) {
            return ['token' => $sub['endpoint'], 'platform' => $platform, 'ok' => true, 'status' => $status, 'id' => null, 'error' => null];
        }
        if ($status === 404 || $status === 410) {
            try {
                self::unregister($sub['endpoint']); // the subscription expired or was cancelled
            } catch (\Throwable $e) {
                // no registry table
            }
        }
        $err = trim(strip_tags($resp));
        return ['token' => $sub['endpoint'], 'platform' => $platform, 'ok' => false, 'status' => $status, 'id' => null,
            'error' => $status === 404 || $status === 410 ? 'Unsubscribed' : ($err !== '' ? substr($err, 0, 200) : "HTTP $status")];
    }

    /** send() for a subscription or an endpoint URL: the payload is webpushPayload() */
    private static function sendWeb(string $token, string $platform, string $title, string $body, array $data, array $options): array
    {
        try {
            return self::webpush($token, self::webpushPayload($title, $body, $data, $options), ['platform' => $platform] + $options);
        } catch (\Throwable $e) {
            return ['token' => $token, 'platform' => $platform, 'ok' => false, 'status' => 0, 'id' => null, 'error' => $e->getMessage()];
        }
    }

    /** the registered keys of an endpoint */
    private static function lookupSubscription(string $endpoint): ?array
    {
        try {
            $rows = self::table()->where('token', $endpoint)->limit(1)->all();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$rows || ($rows[0]['p256dh'] ?? null) === null || $rows[0]['p256dh'] === '') {
            return null;
        }
        return ['endpoint' => $endpoint, 'p256dh' => Jwt::unb64((string)$rows[0]['p256dh']), 'auth' => Jwt::unb64((string)$rows[0]['auth'])];
    }

    // ---------- device registry ----------

    /**
     * the registry table (created on first use): token (unique; a Web Push endpoint for subscriptions), platform,
     * user_id, p256dh and auth (Web Push keys, base64url), created_at, updated_at
     */
    public static function table(): \Phpn\Web\Query
    {
        $db = self::$db ?? Db::$default ?? \db();
        if (!self::$tableReady) {
            self::$tableReady = true;
            $prev = Schema::$db;
            Schema::$db = $db;
            try {
                if (!Schema::hasTable(self::$table)) {
                    Schema::create(self::$table, function (Blueprint $t): void {
                        $t->id();
                        $t->string('token', 500)->unique();
                        $t->string('platform', 10)->default('android');
                        $t->string('user_id', 64)->nullable();
                        $t->string('p256dh', 100)->nullable();
                        $t->string('auth', 50)->nullable();
                        $t->bigInteger('created_at');
                        $t->bigInteger('updated_at');
                        $t->index(['user_id']);
                    });
                } elseif (!Schema::hasColumn(self::$table, 'p256dh')) {
                    // a registry made before Web Push support
                    Schema::table(self::$table, function (Blueprint $t): void {
                        $t->string('p256dh', 100)->nullable();
                        $t->string('auth', 50)->nullable();
                    });
                }
            } finally {
                Schema::$db = $prev;
            }
        }
        return $db->from(self::$table);
    }

    /**
     * add or update a device token (a token moves to the new user when another one signs in on the device).
     * A Web Push subscription (the browser's PushSubscription JSON, or its decoded array) is stored by its endpoint,
     * with its keys; Push::send() to that endpoint then encrypts for them.
     */
    public static function register(string|array $token, string $platform = 'android', int|string|null $userId = null): void
    {
        $sub = is_array($token) || str_starts_with($token, '{') ? self::subscription($token) : null;
        if ((is_array($token) || str_starts_with($token, '{')) && $sub === null) {
            throw new \InvalidArgumentException('invalid Web Push subscription');
        }
        $token = $sub !== null ? $sub['endpoint'] : $token;
        if ($token === '' || strlen($token) > 500) {
            throw new \InvalidArgumentException('invalid device token');
        }
        if (!in_array($platform, ['android', 'ios', 'web'], true)) {
            throw new \InvalidArgumentException("platform must be android, ios or web: $platform");
        }
        $t = self::table();
        $now = Clock::now();
        $uid = $userId === null ? null : (string)$userId;
        $keys = $sub !== null && $sub['p256dh'] !== null ? ['p256dh' => Jwt::b64($sub['p256dh']), 'auth' => Jwt::b64((string)$sub['auth'])] : [];
        $rows = $t->where('token', $token)->limit(1)->all();
        if ($rows) {
            $t->update((int)$rows[0]['id'], ['platform' => $platform, 'user_id' => $uid, 'updated_at' => $now] + $keys);
        } else {
            $t->insert(['token' => $token, 'platform' => $platform, 'user_id' => $uid, 'created_at' => $now, 'updated_at' => $now] + $keys);
        }
    }

    public static function unregister(string $token): void
    {
        $sub = str_starts_with($token, '{') ? self::subscription($token) : null;
        foreach (self::table()->where('token', $sub['endpoint'] ?? $token)->all() as $r) {
            self::table()->delete((int)$r['id']);
        }
    }

    /** @return list<array{token: string, platform: string, user_id: ?string}> registered devices (of one user) */
    public static function devices(int|string|null $userId = null): array
    {
        $q = self::table();
        if ($userId !== null) {
            $q = $q->where('user_id', (string)$userId);
        }
        $out = [];
        foreach ($q->orderBy('id')->all() as $r) {
            $out[] = ['token' => (string)$r['token'], 'platform' => (string)$r['platform'], 'user_id' => $r['user_id'] === null ? null : (string)$r['user_id']];
        }
        return $out;
    }

    /**
     * routes for the app to report its token: POST $path {token, platform} -> 201, DELETE $path {token} -> 204.
     * token may be a Web Push subscription (its JSON text), or send it as {subscription: {endpoint, keys}, platform}.
     * $user(Request): the owner's id (default: the signed-in user, auth()->id(), when there is one).
     */
    public static function routes(Server $server, string $path = '/api/devices', string|array $middleware = [], ?\Closure $user = null): void
    {
        $server->post($path, function (Request $r) use ($user): Http\Response {
            $sub = $r->input('subscription');
            $token = is_array($sub) ? json_encode($sub, JSON_UNESCAPED_SLASHES) : trim((string)$r->input('token', ''));
            $platform = (string)$r->input('platform', 'android');
            if ($token === '' || !in_array($platform, ['android', 'ios', 'web'], true)) {
                return Http\Response::json(['error' => 'Validation failed', 'errors' => $token === ''
                    ? ['token' => 'token is required'] : ['platform' => 'platform must be one of: android, ios, web']], 422);
            }
            $parsed = str_starts_with($token, '{') ? self::subscription($token) : null;
            if (str_starts_with($token, '{') && $parsed === null) {
                return Http\Response::json(['error' => 'Validation failed', 'errors' => ['token' => 'invalid Web Push subscription']], 422);
            }
            $uid = $user !== null ? $user($r) : self::currentUser();
            self::register($token, $platform, $uid);
            return Http\Response::json(['token' => $parsed['endpoint'] ?? $token, 'platform' => $platform], 201);
        }, $middleware);
        $server->delete($path, function (Request $r): Http\Response {
            self::unregister(trim((string)$r->input('token', '')));
            return new Http\Response('', 204, []);
        }, $middleware);
    }

    private static function currentUser(): int|string|null
    {
        try {
            return \auth()->id();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
