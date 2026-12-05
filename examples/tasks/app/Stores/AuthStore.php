<?php

namespace App\Stores;

use Phpn\Net\FetchError;
use Phpn\Store;
use Phpn\Sync;

/**
 * The account on the sync server (optional — the app works offline and without one, as before).
 * Sign in / register returns an API token; it is kept on the device in auth.json in the app's data directory
 * (the working directory: Android/iOS app sandbox, IndexedDB on the web, next to app.db on desktop) and set on the
 * server's http() client, so every request to that server — the sync client's too — sends "Authorization: Bearer".
 * Push notifications: after sign-in the app subscribes (push_subscribe(): APNs on iOS, UnifiedPush on Android, Web Push
 * in the browser) and reports the token to POST /api/devices, so the server's reminders reach this device.
 */
class AuthStore extends Store
{
    const FILE = 'auth.json';

    public string $server = '';
    public string $name = '';
    public string $email = '';
    public string $error = '';
    private string $token = '';
    /** the push token reported to the server (sent again only when it changes) */
    private string $pushToken = '';

    public function __construct()
    {
        on_push(function (array $e): void {
            $this->onPush($e);
        });
        $this->restore();
        if ($this->signedIn() && push_platform() !== 'web') {
            $this->enablePush(); // the browser asks for permission only after a tap (sign-in)
        }
    }

    public function signedIn(): bool
    {
        return $this->token !== '';
    }

    public function login(string $server, string $email, string $password): bool
    {
        return $this->authenticate($server, '/api/login', ['email' => $email, 'password' => $password, 'device' => 'app']);
    }

    public function register(string $server, string $name, string $email, string $password): bool
    {
        return $this->authenticate($server, '/api/register', ['name' => $name, 'email' => $email, 'password' => $password, 'device' => 'app']);
    }

    /** signs out: the server deletes the token (offline: it is only forgotten here) */
    public function logout(): void
    {
        if ($this->token !== '') {
            try {
                http($this->server)->post('/api/logout');
            } catch (FetchError $e) {
            }
            if ($this->pushToken !== '') {
                try {
                    http($this->server)->delete('/api/devices?' . http_build_query(['token' => $this->pushToken])); // no reminders for the next user
                } catch (FetchError $e) {
                }
                $this->pushToken = '';
            }
            $client = http($this->server);
            unset($client->headers['Authorization']);
        }
        $this->token = $this->name = $this->email = '';
        if (is_file(self::FILE)) {
            unlink(self::FILE);
        }
        $this->resetSync();
        toast(t('auth.signed_out'));
    }

    private function authenticate(string $server, string $path, array $data): bool
    {
        $this->error = '';
        try {
            $r = http($server)->post($path, $data);
        } catch (FetchError $e) {
            $fields = $e->fields();
            $this->error = match (true) {
                $e->offline() => t('sync.unreachable'),
                $fields !== [] => implode("\n", $fields),
                default => is_array($e->data) ? (string)($e->data['error'] ?? $e->getMessage()) : $e->getMessage(),
            };
            return false;
        }
        $this->server = $server;
        $this->token = (string)$r['token'];
        $this->name = (string)$r['user']['name'];
        $this->email = (string)$r['user']['email'];
        file_put_contents(self::FILE, json_encode(['server' => $server, 'token' => $this->token, 'name' => $this->name, 'email' => $this->email]));
        $this->apply();
        $this->resetSync();
        toast(t('auth.welcome', name: $this->name));
        $this->enablePush();
        return true;
    }

    /**
     * subscribes to push notifications; the token (now, or in a later 'token' event) goes to the server.
     * Web Push / UnifiedPush need the server's VAPID public key (empty when the server has none configured).
     */
    public function enablePush(): void
    {
        $key = '';
        if (push_platform() === 'web' || push_platform() === 'android') {
            try {
                $key = (string)(http($this->server)->get('/api/push/key')['publicKey'] ?? '');
            } catch (FetchError $e) {
                return; // offline: the next sign-in or start tries again
            }
            if ($key === '') {
                return; // the server sends no Web Push
            }
        }
        $token = push_subscribe($key);
        if ($token !== null) {
            $this->reportPushToken($token);
        }
    }

    private function onPush(array $e): void
    {
        if ($e['type'] === 'token') {
            $this->reportPushToken($e['token']);
        } elseif ($e['type'] === 'message' && $e['body'] !== '') {
            toast($e['title'] !== '' ? "{$e['title']}: {$e['body']}" : $e['body']); // arrived while the app is open
        }
    }

    private function reportPushToken(string $token): void
    {
        if ($token === $this->pushToken || !$this->signedIn()) {
            return;
        }
        try {
            http($this->server)->post('/api/devices', ['token' => $token, 'platform' => push_platform() ?: 'android']);
            $this->pushToken = $token;
        } catch (FetchError $e) {
            // offline: reported on the next start
        }
    }

    private function restore(): void
    {
        $saved = is_file(self::FILE) ? json_decode((string)file_get_contents(self::FILE), true) : null;
        if (!is_array($saved) || ($saved['token'] ?? '') === '') {
            return;
        }
        $this->server = (string)$saved['server'];
        $this->token = (string)$saved['token'];
        $this->name = (string)($saved['name'] ?? '');
        $this->email = (string)($saved['email'] ?? '');
        $this->apply();
    }

    /** http($server) is one shared client per address: the header reaches every later request to it */
    private function apply(): void
    {
        http($this->server)->withToken($this->token);
    }

    /** another account syncs other rows: the next sync pulls from the start (Phpn\Sync keeps a cursor per server) */
    private function resetSync(): void
    {
        try {
            Sync::setState(db(), "cursor:{$this->server}/api/sync", '0');
        } catch (\Throwable $e) {
            // no sync yet on this device
        }
    }
}
