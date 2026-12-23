<?php

declare(strict_types=1);

namespace Blog;

/**
 * Settings changed in the admin (migration 018): name => text value in the `settings` table, read once per request.
 * Also the content version that the feed and sitemap caches follow (touchContent()).
 */
final class Settings
{
    /** @var ?array<string, string> */
    private ?array $values = null;

    public function __construct(private Database $db)
    {
    }

    public function get(string $name, ?string $default = null): ?string
    {
        if ($this->values === null) {
            $this->values = [];
            if ($this->db->hasTable('settings')) {
                foreach ($this->db->all('SELECT name, value FROM settings') as $r) {
                    $this->values[(string)$r['name']] = (string)$r['value'];
                }
            }
        }
        return $this->values[$name] ?? $default;
    }

    /** @param array<string, string> $values */
    public function set(array $values): void
    {
        foreach ($values as $name => $value) {
            self::put($this->db, $name, $value);
            if ($this->values !== null) {
                $this->values[$name] = $value;
            }
        }
    }

    /** forget what was read (the next get() reads the table again) */
    public function refresh(): void
    {
        $this->values = null;
    }

    private static function put(Database $db, string $name, string $value): void
    {
        $db->run('INSERT INTO settings (name, value, updated_at) VALUES (?, ?, ?)
            ON CONFLICT (name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at', [$name, $value, Database::now()]);
    }

    /**
     * Something the feeds and the sitemap show changed (a post was created, edited, published, deleted, tagged; a
     * profile was saved): their cached copies and ETags are dropped (HttpCache). $removed: a post left the public
     * pages (deleted, unpublished), which makes the newest remaining change older, so the time is kept as the
     * lowest Last-Modified from now on. Before migration 018 it does nothing.
     */
    public static function touchContent(Database $db, bool $removed = false): void
    {
        try {
            self::put($db, HttpCache::VERSION, bin2hex(random_bytes(8)));
            if ($removed) {
                self::put($db, HttpCache::CHANGED_AT, (string)time());
            }
        } catch (\PDOException) {
            // no settings table yet (an older database being migrated): nothing is cached against it either
        }
    }
}
