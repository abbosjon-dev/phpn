<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/**
 * Comments on posts. A comment is pending (held for moderation), approved (shown under the post) or spam. The text
 * is plain text: render() escapes it, keeps the line breaks and turns http(s) addresses into links.
 */
final class Comments
{
    public const RULES = ['author' => 'required|min:2|max:80', 'email' => 'max:190|email', 'body' => 'required|min:2|max:2000'];

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const SPAM = 'spam';
    public const STATUSES = [self::PENDING, self::APPROVED, self::SPAM];

    public function __construct(private Database $db)
    {
    }

    /** @return list<array{id: int, author: string, body: string, created_at: string}> the approved comments, oldest first */
    public function forPost(int $postId): array
    {
        return array_map(self::shape(...), $this->db->all(
            'SELECT id, author, body, created_at FROM comments WHERE post_id = ? AND status = ? ORDER BY created_at, id', [$postId, self::APPROVED]));
    }

    /** @return list<array{id: int, author: string, body: string, created_at: string, status: string, post_title: string, post_slug: string}> */
    public function recent(int $limit): array
    {
        return array_map(static fn (array $r): array => self::shape($r) + ['status' => (string)$r['status'], 'post_title' => (string)$r['title'], 'post_slug' => (string)$r['slug']],
            $this->db->all('SELECT c.id, c.author, c.body, c.created_at, c.status, p.title, p.slug FROM comments c JOIN posts p ON p.id = c.post_id
                WHERE c.status <> ? ORDER BY c.created_at DESC, c.id DESC LIMIT ?', [self::SPAM, $limit]));
    }

    /**
     * One page of the comments with a status, newest first, for the moderation page.
     * @return Page<array{id: int, author: string, email: ?string, ip: ?string, body: string, created_at: string, status: string, post_title: string, post_slug: string}>
     */
    public function moderation(string $status, int $page, int $perPage): Page
    {
        $total = (int)$this->db->value('SELECT COUNT(*) FROM comments WHERE status = ?', [$status]);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all('SELECT c.*, p.title, p.slug FROM comments c JOIN posts p ON p.id = c.post_id WHERE c.status = ?
            ORDER BY c.created_at DESC, c.id DESC LIMIT ? OFFSET ?', [$status, $perPage, ($page - 1) * $perPage]);
        $items = array_map(static fn (array $r): array => self::shape($r) + [
            'email' => $r['email'] !== null ? (string)$r['email'] : null,
            'ip' => $r['ip'] !== null ? (string)$r['ip'] : null,
            'status' => (string)$r['status'],
            'reason' => isset($r['reason']) ? (string)$r['reason'] : null,
            'post_title' => (string)$r['title'],
            'post_slug' => (string)$r['slug'],
        ], $rows);
        return new Page($items, $page, $perPage, $total);
    }

    /** @return array{pending: int, approved: int, spam: int} */
    public function counts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM comments GROUP BY status') as $r) {
            $counts[(string)$r['status']] = (int)$r['n'];
        }
        return $counts;
    }

    /**
     * Validates a comment.
     * @param array{author?: mixed, email?: mixed, body?: mixed} $input
     * @return array{author: string, email: string, body: string}
     * @throws HttpError 422 with a message per field
     */
    public function validate(array $input): array
    {
        $data = [
            'author' => trim((string)($input['author'] ?? '')),
            'email' => trim((string)($input['email'] ?? '')),
            'body' => trim(str_replace(["\r\n", "\r"], "\n", (string)($input['body'] ?? ''))),
        ];
        $errors = Validator::check($data, self::RULES, ['body' => t('comment.body')]);
        if ($errors) {
            throw HttpError::validation($errors);
        }
        return $data;
    }

    /**
     * Validates and stores a comment.
     * @param array{author?: mixed, email?: mixed, body?: mixed} $input
     * @throws HttpError 422 with a message per field
     */
    public function add(Post $post, array $input, string $ip, string $status = self::APPROVED, ?string $reason = null, bool $notify = false): int
    {
        $data = $this->validate($input);
        return $this->db->insert('comments', [
            'post_id' => $post->id,
            'author' => $data['author'],
            'email' => $data['email'] !== '' ? $data['email'] : null,
            'body' => $data['body'],
            'ip' => $ip,
            'status' => in_array($status, self::STATUSES, true) ? $status : self::PENDING,
            'reason' => $reason,
            // an e-mail when it is approved: only asked for when it waits, and only with an address
            'notify' => $notify && $data['email'] !== '' && $status === self::PENDING ? 1 : 0,
            'locale' => locale(),
            'created_at' => Database::now(),
        ]);
    }

    /**
     * The comments with these ids (unknown ids are left out), newest first, with their post (bulk actions).
     * @param list<int> $ids
     * @return list<array{id: int, author: string, body: string, created_at: string, status: string, post_title: string}>
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        return array_map(static fn (array $r): array => self::shape($r) + ['status' => (string)$r['status'], 'post_title' => (string)$r['title']],
            $this->db->all('SELECT c.id, c.author, c.body, c.created_at, c.status, p.title FROM comments c JOIN posts p ON p.id = c.post_id
                WHERE c.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY c.created_at DESC, c.id DESC', $ids));
    }

    /** @return array{id: int, post_id: int, author: string, email: ?string, body: string, status: string, created_at: string}|null */
    public function find(int $id): ?array
    {
        $r = $this->db->one('SELECT id, post_id, author, email, body, status, created_at FROM comments WHERE id = ?', [$id]);
        return $r === null ? null : self::shape($r) + ['post_id' => (int)$r['post_id'], 'email' => $r['email'] !== null ? (string)$r['email'] : null,
            'status' => (string)$r['status']];
    }

    /** approve / mark as spam / put back in the queue; false when there is no such comment */
    public function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("unknown comment status: $status");
        }
        // SQLite and PostgreSQL count a matched row even when its status does not change
        return $this->db->run('UPDATE comments SET status = ? WHERE id = ?', [$status, $id])->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        return $this->db->run('DELETE FROM comments WHERE id = ?', [$id])->rowCount() > 0;
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM comments');
    }

    /**
     * A comment's text as HTML: everything escaped, paragraphs at blank lines, <br> at line breaks, and http(s)
     * addresses turned into links (rel="nofollow ugc noopener"). Other markup stays text: "**x**" is shown as typed.
     */
    public static function render(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        $paragraphs = [];
        foreach (preg_split('/\n[ \t]*\n\s*/', $text) ?: [] as $para) {
            $paragraphs[] = '<p>' . str_replace("\n", "<br>\n", self::autolink(trim($para))) . '</p>';
        }
        return implode("\n", $paragraphs);
    }

    /** escapes $text and links the http(s) URLs in it; punctuation at the end of a URL stays outside the link */
    public static function autolink(string $text): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $parts = preg_split('~(https?://[^\s<>"\'`]+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= $e($part);
                continue;
            }
            $url = $part;
            $tail = '';
            // "see https://example.com/x." or "(https://example.com)": the dot / bracket is not part of the URL
            while (preg_match('~[.,;:!?)\]}*]$~', $url) && !(str_ends_with($url, ')') && substr_count($url, '(') >= substr_count($url, ')'))) {
                $tail = substr($url, -1) . $tail;
                $url = substr($url, 0, -1);
            }
            if (!preg_match('~^https?://[^/?#.]+\.[^/?#]*[a-z0-9]~i', $url) && !preg_match('~^https?://(localhost|\[[0-9a-f:]+\])~i', $url)) {
                $out .= $e($part); // "http://" alone, or no host: text
                continue;
            }
            $shown = mb_strlen($url) > 60 ? mb_substr($url, 0, 57) . '…' : $url;
            $out .= '<a href="' . $e($url) . '" rel="nofollow ugc noopener">' . $e($shown) . '</a>' . $e($tail);
        }
        return $out;
    }

    private static function shape(array $r): array
    {
        return ['id' => (int)$r['id'], 'author' => (string)$r['author'], 'body' => (string)$r['body'], 'created_at' => (string)$r['created_at']];
    }
}
