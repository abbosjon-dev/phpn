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
     * @param array<string, mixed> $input the FIELDS, plus published (bool)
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

    /** @return array<string, string|int> the FIELDS (trimmed) and `published`, ready for the database */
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
        if ($errors) {
            throw HttpError::validation($errors);
        }
        return $row + ['published' => !empty($input['published']) ? 1 : 0];
    }
}
