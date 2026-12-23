<?php

declare(strict_types=1);

namespace App;

use Phpn\Http\HttpError;

/** Reading and changing posts. */
final class Posts
{
    /**
     * The columns the admin form edits, with their validation rules (required, max:N). To add a field: a migration
     * that adds the column, a property in Post, a line here and an input in templates/admin/form.php.
     */
    public const FIELDS = [
        'title' => 'required|max:200',
        'body' => 'required|max:50000',
    ];

    public const STATUSES = ['draft', 'scheduled', 'published'];

    public function __construct(private Database $db)
    {
    }

    /** @return list<Post> newest first; drafts only when $drafts */
    public function latest(int $limit = 50, bool $drafts = false): array
    {
        $where = $drafts ? '' : ' WHERE published = 1';
        $rows = $this->db->all("SELECT * FROM posts$where ORDER BY created_at DESC, id DESC LIMIT ?", [$limit]);
        return array_map(Post::fromRow(...), $rows);
    }

    /**
     * A part of the sitemap: published posts in a stable order (oldest first, so new posts only change the last part).
     * @return list<Post>
     */
    public function publishedSlice(int $offset, int $limit): array
    {
        return array_map(Post::fromRow(...), $this->db->all('SELECT * FROM posts WHERE published = 1 ORDER BY id LIMIT ? OFFSET ?', [$limit, $offset]));
    }

    /** @return list<string> the newest change of each part of $size published posts (the sitemap index) */
    public function sliceUpdates(int $size): array
    {
        $out = [];
        for ($offset = 0, $n = $this->publishedCount(); $offset < $n; $offset += $size) {
            $out[] = (string)$this->db->value('SELECT MAX(updated_at) FROM (SELECT updated_at FROM posts WHERE published = 1 ORDER BY id LIMIT ? OFFSET ?) part', [$size, $offset]);
        }
        return $out;
    }

    public function publishedCount(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM posts WHERE published = 1');
    }

    public function find(int $id): ?Post
    {
        $row = $this->db->one('SELECT * FROM posts WHERE id = ?', [$id]);
        return $row === null ? null : Post::fromRow($row);
    }

    public function findBySlug(string $slug, bool $drafts = false): ?Post
    {
        $row = $this->db->one('SELECT * FROM posts WHERE slug = ?' . ($drafts ? '' : ' AND published = 1'), [$slug]);
        return $row === null ? null : Post::fromRow($row);
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM posts');
    }

    /**
     * Publishes the scheduled posts whose time has come (their date becomes that time). App calls it before each
     * request, so no cron job is needed; when nothing is due it is one small query.
     */
    public function publishDue(): int
    {
        $now = Database::now();
        $next = $this->db->value("SELECT MIN(publish_at) FROM posts WHERE status = 'scheduled'");
        if ($next === null || (string)$next > $now) {
            return 0;
        }
        return $this->db->run("UPDATE posts SET status = 'published', published = 1, created_at = publish_at, publish_at = NULL
            WHERE status = 'scheduled' AND publish_at <= ?", [$now])->rowCount();
    }

    /** one more view of a post */
    public function addView(Post $post): void
    {
        $this->db->run('UPDATE posts SET views = views + 1 WHERE id = ?', [$post->id]);
    }

    /** @return array<string, int> status => number of posts */
    public function statusCounts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM posts GROUP BY status') as $r) {
            $counts[(string)$r['status']] = (int)$r['n'];
        }
        return $counts;
    }

    /** @return list<Post> the published posts read most often */
    public function mostViewed(int $limit = 10): array
    {
        return array_map(Post::fromRow(...), $this->db->all('SELECT * FROM posts WHERE published = 1 AND views > 0 ORDER BY views DESC, id DESC LIMIT ?', [$limit]));
    }

    /**
     * @param array<string, mixed> $input the FIELDS, plus status (draft, scheduled, published) and publish_at, or
     *   published (bool) without a status
     * @throws HttpError 422 with a message per invalid field
     */
    public function create(array $input): Post
    {
        $row = $this->validated($input);
        $now = Database::now();
        $row += ['slug' => $this->uniqueSlug(self::slugify($row['title'])), 'created_at' => $now, 'updated_at' => $now];
        return $this->find($this->db->insert('posts', $row));
    }

    /** @throws HttpError 422 with a message per invalid field */
    public function update(Post $post, array $input): Post
    {
        $row = $this->validated($input);
        $this->db->update('posts', $post->id, $row + ['updated_at' => Database::now()]);
        return $this->find($post->id);
    }

    /**
     * @param list<int> $ids
     * @return list<Post> the posts with these ids (unknown ones left out), newest first
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        return array_map(Post::fromRow(...), $this->db->all("SELECT * FROM posts WHERE id IN ($marks) ORDER BY created_at DESC, id DESC", $ids));
    }

    /**
     * A bulk action of the admin's post list on these posts: publish (now, scheduled ones too), unpublish (back to
     * draft) or delete. Returns how many posts it changed.
     * @param list<int> $ids
     */
    public function bulk(string $action, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        return match ($action) {
            'publish' => $this->db->run("UPDATE posts SET status = 'published', published = 1, publish_at = NULL, updated_at = ? WHERE status <> 'published' AND id IN ($marks)",
                [Database::now(), ...$ids])->rowCount(),
            'unpublish' => $this->db->run("UPDATE posts SET status = 'draft', published = 0, publish_at = NULL, updated_at = ? WHERE status <> 'draft' AND id IN ($marks)",
                [Database::now(), ...$ids])->rowCount(),
            'delete' => $this->db->run("DELETE FROM posts WHERE id IN ($marks)", $ids)->rowCount(),
            default => throw new \InvalidArgumentException("unknown bulk action $action"),
        };
    }

    public function delete(Post $post): void
    {
        $this->db->run('DELETE FROM posts WHERE id = ?', [$post->id]);
    }

    /** "Hello, World!" -> "hello-world" */
    public static function slugify(string $text): string
    {
        $slug = strtr(mb_strtolower($text), ['ʻ' => '', '‘' => '', '’' => '', "'" => '']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return substr($slug, 0, 200) ?: 'post';
    }

    private function uniqueSlug(string $slug): string
    {
        $candidate = $slug;
        for ($i = 2; $this->db->value('SELECT id FROM posts WHERE slug = ?', [$candidate]) !== null; $i++) {
            $candidate = "$slug-$i";
        }
        return $candidate;
    }

    /** @return array<string, string|int|null> the FIELDS (trimmed), status, published and publish_at, ready for the database */
    private function validated(array $input): array
    {
        $row = [];
        $errors = [];
        foreach (self::FIELDS as $field => $rules) {
            $value = trim(str_replace("\r\n", "\n", (string)($input[$field] ?? '')));
            foreach (explode('|', $rules) as $rule) {
                [$name, $arg] = explode(':', $rule, 2) + [1 => ''];
                $label = t("field.$field");
                if ($name === 'required' && $value === '') {
                    $errors[$field] = t('validation.required', field: $label);
                } elseif ($name === 'max' && mb_strlen($value) > (int)$arg) {
                    $errors[$field] = t('validation.max', field: $label, n: (int)$arg);
                }
                if (isset($errors[$field])) {
                    break;
                }
            }
            $row[$field] = $value;
        }
        $status = (string)($input['status'] ?? '');
        if ($status === '') {
            $status = !empty($input['published']) ? 'published' : 'draft';
        }
        $publishAt = null;
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = t('validation.status');
        } elseif ($status === 'scheduled') {
            // "2026-12-24T09:30" from the form's datetime-local field, in UTC
            $time = trim((string)($input['publish_at'] ?? ''));
            $at = preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $time) ? strtotime(str_replace('T', ' ', $time) . ' UTC') : false;
            if ($at === false) {
                $errors['publish_at'] = t('validation.publish_at');
            } elseif ($at <= time()) {
                $errors['publish_at'] = t('validation.publish_at_future');
            } else {
                $publishAt = gmdate('Y-m-d H:i:s', $at);
            }
        }
        if ($errors) {
            throw HttpError::validation($errors);
        }
        return $row + ['status' => $status, 'published' => $status === 'published' ? 1 : 0, 'publish_at' => $publishAt];
    }
}
