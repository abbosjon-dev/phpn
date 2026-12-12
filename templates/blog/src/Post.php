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
        /** draft, scheduled or published */
        public string $status,
        /** when a scheduled post goes live (UTC, Y-m-d H:i:s) */
        public ?string $publishAt,
        public int $views,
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
            status: (string)$row['status'],
            publishAt: $row['publish_at'] !== null ? (string)$row['publish_at'] : null,
            views: (int)$row['views'],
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
        // the time as the editor's datetime-local field shows it
        return $values + ['status' => $this->status, 'publish_at' => $this->publishAt !== null ? str_replace(' ', 'T', substr($this->publishAt, 0, 16)) : ''];
    }
}
