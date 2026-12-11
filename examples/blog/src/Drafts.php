<?php

declare(strict_types=1);

namespace Blog;

/**
 * Autosaved editor content: one row per user and post ("new" for a post that was never saved). The editor's script
 * writes it every few seconds; saving the post for real removes it. Reopening the editor offers to restore it.
 */
final class Drafts
{
    /** longest values kept (the post's own limits are checked when it is saved) */
    private const LIMITS = ['title' => 200, 'slug' => 220, 'tags' => 300, 'body' => 100000];

    public function __construct(private Database $db)
    {
    }

    /** "new" or a post id */
    public static function key(?int $postId): string
    {
        return $postId === null ? 'new' : (string)$postId;
    }

    /**
     * @param array{title: string, slug: string, tags: string, body: string, published: bool} $values
     * @return string when it was saved (UTC, Y-m-d H:i:s)
     */
    public function save(int $userId, string $key, array $values): string
    {
        $row = [];
        foreach (self::LIMITS as $field => $max) {
            $row[$field] = mb_substr(str_replace("\r\n", "\n", (string)($values[$field] ?? '')), 0, $max);
        }
        $now = Database::now();
        $this->db->run('INSERT INTO drafts (user_id, post_key, title, slug, tags, body, published, saved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (user_id, post_key) DO UPDATE SET title = excluded.title, slug = excluded.slug, tags = excluded.tags,
            body = excluded.body, published = excluded.published, saved_at = excluded.saved_at',
            [$userId, $key, $row['title'], $row['slug'], $row['tags'], $row['body'], ($values['published'] ?? false) ? 1 : 0, $now]);
        return $now;
    }

    /** @return array{title: string, slug: string, tags: string, body: string, published: bool, saved_at: string}|null */
    public function find(int $userId, string $key): ?array
    {
        $r = $this->db->one('SELECT title, slug, tags, body, published, saved_at FROM drafts WHERE user_id = ? AND post_key = ?', [$userId, $key]);
        return $r === null ? null : ['title' => (string)$r['title'], 'slug' => (string)$r['slug'], 'tags' => (string)$r['tags'],
            'body' => (string)$r['body'], 'published' => (bool)(int)$r['published'], 'saved_at' => (string)$r['saved_at']];
    }

    public function delete(int $userId, string $key): void
    {
        $this->db->run('DELETE FROM drafts WHERE user_id = ? AND post_key = ?', [$userId, $key]);
    }

    /** the autosaved values differ from $values (title, slug, tags, body, published) */
    public static function differs(array $draft, array $values): bool
    {
        foreach (['title', 'slug', 'tags', 'body'] as $f) {
            if (trim(str_replace("\r\n", "\n", (string)$draft[$f])) !== trim(str_replace("\r\n", "\n", (string)$values[$f]))) {
                return true;
            }
        }
        return (bool)$draft['published'] !== (bool)$values['published'];
    }
}
