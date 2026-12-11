<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Database;

/**
 * Server-side sessions in the database. The cookie holds a random token; the table stores its SHA-256, the user
 * and the CSRF token. Every process of a multi-process server sees the same sessions.
 */
final class Session
{
    public const COOKIE = 'blog_session';
    public const LIFETIME = 14 * 24 * 3600;

    /** whether the row must be written at the end of the request */
    public bool $dirty = false;
    /** the cookie must be (re)sent: a new session, or a new token after login */
    public bool $sendCookie = false;
    private bool $destroyed = false;

    /** @param array<string, mixed> $data */
    private function __construct(
        private Database $db,
        public string $token,
        public ?int $userId,
        public string $csrf,
        public array $data,
    ) {
    }

    /** the session of the request's cookie, or null when there is none (or it expired) */
    public static function load(Database $db, ?string $token): ?self
    {
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $db->one('SELECT user_id, csrf, data FROM sessions WHERE id = ? AND expires_at > ?', [hash('sha256', $token), time()]);
        if ($row === null) {
            return null;
        }
        $data = json_decode((string)$row['data'], true);
        return new self($db, $token, $row['user_id'] !== null ? (int)$row['user_id'] : null, (string)$row['csrf'], is_array($data) ? $data : []);
    }

    public static function start(Database $db): self
    {
        $s = new self($db, bin2hex(random_bytes(32)), null, bin2hex(random_bytes(32)), []);
        $s->dirty = $s->sendCookie = true;
        return $s;
    }

    /** login: a new token (no session fixation) and CSRF token */
    public function login(int $userId): void
    {
        $this->db->run('DELETE FROM sessions WHERE id = ?', [hash('sha256', $this->token)]);
        $this->token = bin2hex(random_bytes(32));
        $this->csrf = bin2hex(random_bytes(32));
        $this->userId = $userId;
        $this->dirty = $this->sendCookie = true;
    }

    /** a new token and CSRF token for the same (still anonymous) session: after the password step of a 2FA login */
    public function regenerate(): void
    {
        $this->db->run('DELETE FROM sessions WHERE id = ?', [hash('sha256', $this->token)]);
        $this->token = bin2hex(random_bytes(32));
        $this->csrf = bin2hex(random_bytes(32));
        $this->dirty = $this->sendCookie = true;
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function forget(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    public function destroy(): void
    {
        $this->db->run('DELETE FROM sessions WHERE id = ?', [hash('sha256', $this->token)]);
        $this->destroyed = true;
        $this->sendCookie = true;
    }

    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    public function validCsrf(?string $token): bool
    {
        return is_string($token) && hash_equals($this->csrf, $token);
    }

    /** a message shown once, on the next page */
    public function flash(string $message): void
    {
        $this->data['flash'] = $message;
        $this->dirty = true;
    }

    public function takeFlash(): ?string
    {
        $message = $this->data['flash'] ?? null;
        if ($message !== null) {
            unset($this->data['flash']);
            $this->dirty = true;
        }
        return is_string($message) ? $message : null;
    }

    /** writes the session (if changed) */
    public function save(): void
    {
        if (!$this->dirty || $this->destroyed) {
            return;
        }
        $id = hash('sha256', $this->token);
        $row = [$this->userId, $this->csrf, json_encode($this->data), time() + self::LIFETIME, $id];
        if ($this->db->run('UPDATE sessions SET user_id = ?, csrf = ?, data = ?, expires_at = ? WHERE id = ?', $row)->rowCount() === 0) {
            $this->db->run('INSERT INTO sessions (user_id, csrf, data, expires_at, id) VALUES (?, ?, ?, ?, ?)', $row);
        }
        if (random_int(1, 100) === 1) {
            $this->db->run('DELETE FROM sessions WHERE expires_at < ?', [time()]);
        }
        $this->dirty = false;
    }

    /** the Set-Cookie header value */
    public function cookie(bool $secure): string
    {
        $value = $this->destroyed ? '' : $this->token;
        $age = $this->destroyed ? 0 : self::LIFETIME;
        return self::COOKIE . "=$value; Path=/; Max-Age=$age; HttpOnly; SameSite=Lax" . ($secure ? '; Secure' : '');
    }
}
