<?php
// phpn push notifications, server side (docs/server/push.md): FCM HTTP v1 (Android, also iOS/web through Firebase)
// and APNs (iOS, token-based auth).
//
//   Push::fcm('firebase-service-account.json');                  // project_id, client_email, private_key
//   Push::apns(keyId: 'ABC123', teamId: 'TEAM42', key: 'AuthKey_ABC123.p8', bundleId: 'com.example.app');
//   Push::send($token, title: 'Report ready', body: 'Tap to open', data: ['id' => 7]);
//   Push::toUser($user->id, title: '...', body: '...');           // every registered device of a user
//   Push::routes($server, '/api/devices', middleware: 'auth');    // POST {token, platform} / DELETE {token}
//
//   Push::fake();  ...  Push::sent();                             // tests: nothing leaves the process
//   Push::log();                                                  // development: messages go to STDERR
//
// FCM: a service-account JWT (RS256) is exchanged for an OAuth2 access token (cached ~1 hour), then
// POST https://fcm.googleapis.com/v1/projects/<id>/messages:send. APNs: a provider JWT (ES256, cached 50 minutes),
// POST https://api.push.apple.com/3/device/<token> over HTTP/2 — native builds (libcurl) only; elsewhere set
// Push::$transport. Tokens the services report as invalid are removed from the device registry.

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
            $rows = self::table()->where('token', $token)->limit(1)->all();
            if ($rows) {
                return (string)$rows[0]['platform'];
            }
        } catch (\Throwable $e) {
            // no database: guess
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

    // ---------- device registry ----------

    /** the registry table (created on first use): token (unique), platform, user_id, created_at, updated_at */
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
                        $t->string('token', 255)->unique();
                        $t->string('platform', 10)->default('android');
                        $t->string('user_id', 64)->nullable();
                        $t->bigInteger('created_at');
                        $t->bigInteger('updated_at');
                        $t->index(['user_id']);
                    });
                }
            } finally {
                Schema::$db = $prev;
            }
        }
        return $db->from(self::$table);
    }

    /** add or update a device token (a token moves to the new user when another one signs in on the device) */
    public static function register(string $token, string $platform = 'android', int|string|null $userId = null): void
    {
        if ($token === '' || strlen($token) > 255) {
            throw new \InvalidArgumentException('invalid device token');
        }
        if (!in_array($platform, ['android', 'ios', 'web'], true)) {
            throw new \InvalidArgumentException("platform must be android, ios or web: $platform");
        }
        $t = self::table();
        $now = Clock::now();
        $uid = $userId === null ? null : (string)$userId;
        $rows = $t->where('token', $token)->limit(1)->all();
        if ($rows) {
            $t->update((int)$rows[0]['id'], platform: $platform, user_id: $uid, updated_at: $now);
        } else {
            $t->insert(['token' => $token, 'platform' => $platform, 'user_id' => $uid, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public static function unregister(string $token): void
    {
        foreach (self::table()->where('token', $token)->all() as $r) {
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
     * $user(Request): the owner's id (default: the signed-in user, auth()->id(), when there is one).
     */
    public static function routes(Server $server, string $path = '/api/devices', string|array $middleware = [], ?\Closure $user = null): void
    {
        $server->post($path, function (Request $r) use ($user): Http\Response {
            $token = trim((string)$r->input('token', ''));
            $platform = (string)$r->input('platform', 'android');
            if ($token === '' || !in_array($platform, ['android', 'ios', 'web'], true)) {
                return Http\Response::json(['error' => 'Validation failed', 'errors' => $token === ''
                    ? ['token' => 'token is required'] : ['platform' => 'platform must be one of: android, ios, web']], 422);
            }
            $uid = $user !== null ? $user($r) : self::currentUser();
            self::register($token, $platform, $uid);
            return Http\Response::json(['token' => $token, 'platform' => $platform], 201);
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
