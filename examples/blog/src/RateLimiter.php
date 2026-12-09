<?php

declare(strict_types=1);

namespace Blog;

/**
 * Fixed-window rate limiting in the database (shared by all server processes):
 * $limiter->hit("comment:$ip", 3, 60) is false once a client has used its 3 attempts of the current minute.
 */
final class RateLimiter
{
    public function __construct(private Database $db)
    {
    }

    /** counts one attempt; false when it is over the limit of the current window */
    public function hit(string $bucket, int $max, int $seconds): bool
    {
        $now = time();
        // single statements (no read-then-write transaction), so concurrent processes cannot lose a hit
        $this->db->run('DELETE FROM rate_limits WHERE bucket = ? AND reset_at <= ?', [$bucket, $now]);
        $this->db->run('INSERT INTO rate_limits (bucket, hits, reset_at) VALUES (?, 1, ?)
            ON CONFLICT (bucket) DO UPDATE SET hits = rate_limits.hits + 1', [$bucket, $now + $seconds]);
        return (int)$this->db->value('SELECT hits FROM rate_limits WHERE bucket = ?', [$bucket]) <= $max;
    }

    /** seconds until the bucket's window ends (0: not limited) */
    public function retryAfter(string $bucket): int
    {
        return max(0, (int)$this->db->value('SELECT reset_at FROM rate_limits WHERE bucket = ?', [$bucket]) - time());
    }

    public function clear(string $bucket): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
    }

    /** removes finished windows */
    public function prune(): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE reset_at <= ?', [time()]);
    }
}
