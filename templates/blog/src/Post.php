<?php

declare(strict_types=1);

namespace App;

/** A blog post: one row of the `posts` table. */
final class Post
{
    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        public string $body,
        public bool $published,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)$row['id'],
            title: (string)$row['title'],
            slug: (string)$row['slug'],
            body: (string)$row['body'],
            published: (bool)(int)$row['published'],
            createdAt: (string)$row['created_at'],
            updatedAt: (string)$row['updated_at'],
        );
    }

    /** the first $length characters of the text, on a word boundary */
    public function excerpt(int $length = 180): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $this->body));
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut = mb_substr($text, 0, $length);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
    }

    /** the field values the admin form edits */
    public function values(): array
    {
        $values = [];
        foreach (array_keys(Posts::FIELDS) as $field) {
            $values[$field] = (string)$this->$field;
        }
        return $values + ['published' => $this->published];
    }
}
