<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/** Comments on posts. */
final class Comments
{
    public const RULES = ['author' => 'required|min:2|max:80', 'email' => 'max:190|email', 'body' => 'required|min:2|max:2000'];

    public function __construct(private Database $db)
    {
    }

    /** @return list<array{id: int, author: string, body: string, created_at: string}> oldest first */
    public function forPost(int $postId): array
    {
        return array_map(self::shape(...), $this->db->all(
            'SELECT id, author, body, created_at FROM comments WHERE post_id = ? ORDER BY created_at, id', [$postId]));
    }

    /** @return list<array{id: int, author: string, body: string, created_at: string, post_title: string, post_slug: string}> */
    public function recent(int $limit): array
    {
        return array_map(static fn (array $r): array => self::shape($r) + ['post_title' => (string)$r['title'], 'post_slug' => (string)$r['slug']],
            $this->db->all('SELECT c.id, c.author, c.body, c.created_at, p.title, p.slug FROM comments c JOIN posts p ON p.id = c.post_id
                ORDER BY c.created_at DESC, c.id DESC LIMIT ?', [$limit]));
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
            'body' => trim(str_replace("\r\n", "\n", (string)($input['body'] ?? ''))),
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
    public function add(Post $post, array $input, string $ip): int
    {
        $data = $this->validate($input);
        return $this->db->insert('comments', [
            'post_id' => $post->id,
            'author' => $data['author'],
            'email' => $data['email'] !== '' ? $data['email'] : null,
            'body' => $data['body'],
            'ip' => $ip,
            'created_at' => Database::now(),
        ]);
    }

    public function delete(int $id): bool
    {
        return $this->db->run('DELETE FROM comments WHERE id = ?', [$id])->rowCount() > 0;
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM comments');
    }

    private static function shape(array $r): array
    {
        return ['id' => (int)$r['id'], 'author' => (string)$r['author'], 'body' => (string)$r['body'], 'created_at' => (string)$r['created_at']];
    }
}
