<?php

declare(strict_types=1);

namespace Blog;

/** A blog post as the site and the API see it. */
final class Post
{
    /** @param list<array{name: string, slug: string}> $tags */
    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        public string $body,
        public bool $published,
        public ?string $publishedAt,
        public string $createdAt,
        public string $updatedAt,
        public array $tags = [],
        public int $commentCount = 0,
        public ?string $author = null,
        /** comments waiting for moderation (the admin's list shows them) */
        public int $pendingCount = 0,
        /** the URL name of the author's page (/authors/{slug}) */
        public ?string $authorSlug = null,
    ) {
    }

    /** @param array<string, mixed> $row a row of `posts` (plus comment_count, author when selected) */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)$row['id'],
            title: (string)$row['title'],
            slug: (string)$row['slug'],
            body: (string)$row['body'],
            published: (bool)(int)$row['published'],
            publishedAt: $row['published_at'] !== null ? (string)$row['published_at'] : null,
            createdAt: (string)$row['created_at'],
            updatedAt: (string)$row['updated_at'],
            commentCount: (int)($row['comment_count'] ?? 0),
            author: isset($row['author']) ? (string)$row['author'] : null,
            pendingCount: (int)($row['pending_count'] ?? 0),
            authorSlug: isset($row['author_slug']) && $row['author_slug'] !== '' ? (string)$row['author_slug'] : null,
        );
    }

    public function html(): string
    {
        return Markdown::toHtml($this->body);
    }

    public function excerpt(int $length = 180): string
    {
        return Markdown::excerpt($this->body, $length);
    }

    /** the whole text without Markdown syntax (search snippets) */
    public function text(): string
    {
        return Markdown::plain((string)preg_replace('/^(```|~~~).*$/m', '', $this->body));
    }

    /** the date shown and sorted by: publication, or creation for drafts */
    public function date(): string
    {
        return $this->publishedAt ?? $this->createdAt;
    }

    /** reading time in minutes (about 200 words a minute) */
    public function minutes(): int
    {
        return max(1, (int)round(str_word_count(Markdown::plain($this->body)) / 200));
    }

    public function tagNames(): string
    {
        return implode(', ', array_column($this->tags, 'name'));
    }

    /** JSON for the API */
    public function toArray(string $baseUrl, bool $full = false): array
    {
        $data = [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'excerpt' => $this->excerpt(),
            'published' => $this->published,
            'published_at' => $this->publishedAt !== null ? self::iso($this->publishedAt) : null,
            'updated_at' => self::iso($this->updatedAt),
            'tags' => array_column($this->tags, 'name'),
            'comment_count' => $this->commentCount,
            'reading_minutes' => $this->minutes(),
            'url' => "$baseUrl/posts/{$this->slug}",
        ];
        if ($full) {
            $data['author'] = $this->author;
            $data['body'] = $this->body;
            $data['html'] = $this->html();
        }
        return $data;
    }

    /** the last change: the later of the publication and the last edit */
    public function modified(): string
    {
        return max($this->updatedAt, $this->date());
    }

    /** "2026-12-09 10:00:00" (UTC) -> "2026-12-09T10:00:00Z" */
    public static function iso(string $stored): string
    {
        return str_replace(' ', 'T', $stored) . 'Z';
    }
}
