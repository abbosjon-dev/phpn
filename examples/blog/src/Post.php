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
        /** draft, scheduled or published (Posts::STATUSES) */
        public string $status = 'draft',
        /** when a scheduled post goes live (UTC, Y-m-d H:i:s) */
        public ?string $publishAt = null,
        /** the cover image: an upload's file name, with its upright size and the widths of its resized copies */
        public ?string $cover = null,
        public int $coverWidth = 0,
        public int $coverHeight = 0,
        /** @var list<int> */
        public array $coverVariants = [],
        public int $views = 0,
        /** the language of title, slug, body, excerpt and the SEO fields (a translation's, or the default language) */
        public string $locale = Locales::DEFAULT,
        /** a written excerpt ('' : made from the text) */
        public string $excerptText = '',
        /** the title and description for search engines and link previews ('' : the title, the excerpt) */
        public string $seoTitle = '',
        public string $seoDescription = '',
        /** @var array<string, string> language => slug of every version of the post (the default language first) */
        public array $alternates = [],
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
            status: (string)($row['status'] ?? ((int)$row['published'] ? 'published' : 'draft')),
            publishAt: isset($row['publish_at']) && $row['publish_at'] !== '' ? (string)$row['publish_at'] : null,
            // a cover whose upload row is gone counts as none
            cover: isset($row['cover'], $row['cover_width']) && $row['cover'] !== '' ? (string)$row['cover'] : null,
            coverWidth: (int)($row['cover_width'] ?? 0),
            coverHeight: (int)($row['cover_height'] ?? 0),
            coverVariants: array_map('intval', array_values(array_filter(explode(',', (string)($row['cover_variants'] ?? ''))))),
            views: (int)($row['views'] ?? 0),
            excerptText: (string)($row['excerpt'] ?? ''),
            seoTitle: (string)($row['seo_title'] ?? ''),
            seoDescription: (string)($row['seo_description'] ?? ''),
        );
    }

    /**
     * The post in another language: the translation's title, slug, body, excerpt and SEO fields (the rest — dates,
     * tags, author, cover — is shared by every language).
     * @param array{locale: string, title: string, slug: string, body: string, excerpt: string, seo_title: string, seo_description: string} $tr
     */
    public function translated(array $tr): self
    {
        $p = clone $this;
        $p->locale = (string)$tr['locale'];
        $p->title = (string)$tr['title'];
        $p->slug = (string)$tr['slug'];
        $p->body = (string)$tr['body'];
        $p->excerptText = (string)$tr['excerpt'];
        $p->seoTitle = (string)$tr['seo_title'];
        $p->seoDescription = (string)$tr['seo_description'];
        return $p;
    }

    /** the post's address in its language: /posts/hello, /uz/posts/salom */
    public function path(): string
    {
        return Locales::prefix($this->locale) . '/posts/' . rawurlencode($this->slug);
    }

    /**
     * The addresses of every version of the post, for hreflang links and the language switcher.
     * @return array<string, string> language => path
     */
    public function alternatePaths(): array
    {
        $out = [];
        foreach ($this->alternates as $locale => $slug) {
            $out[$locale] = Locales::prefix($locale) . '/posts/' . rawurlencode($slug);
        }
        return $out;
    }

    /** the title for search engines and link previews */
    public function metaTitle(): string
    {
        return $this->seoTitle !== '' ? $this->seoTitle : $this->title;
    }

    /** the description for search engines and link previews */
    public function metaDescription(): string
    {
        return $this->seoDescription !== '' ? $this->seoDescription : $this->excerpt(160);
    }

    public function html(): string
    {
        return Markdown::toHtml($this->body);
    }

    public function excerpt(int $length = 180): string
    {
        if ($this->excerptText !== '') {
            return mb_strlen($this->excerptText) > $length ? rtrim(mb_substr($this->excerptText, 0, $length - 1)) . '…' : $this->excerptText;
        }
        return Markdown::excerpt($this->body, $length);
    }

    /** the whole text without Markdown syntax (search snippets) */
    public function text(): string
    {
        return Markdown::plain((string)preg_replace('/^(```|~~~).*$/m', '', $this->body));
    }

    /** the date shown and sorted by: publication, the planned publication of a scheduled post, or creation */
    public function date(): string
    {
        return $this->status === 'scheduled' && $this->publishAt !== null ? $this->publishAt : ($this->publishedAt ?? $this->createdAt);
    }

    public function scheduled(): bool
    {
        return $this->status === 'scheduled';
    }

    /**
     * The cover image as a URL: the smallest resized copy at least $width pixels wide (or the largest copy, or the
     * file itself when it has none), with its width and height.
     * @return array{url: string, width: int, height: int}|null
     */
    public function coverImage(int $width = 1200): ?array
    {
        if ($this->cover === null) {
            return null;
        }
        $w = $this->coverWidth;
        $h = $this->coverHeight;
        $variants = $this->coverVariants;
        sort($variants);
        foreach ($variants as $vw) {
            if ($vw >= $width) {
                return ['url' => '/uploads/' . Uploads::variantName($this->cover, $vw), 'width' => $vw, 'height' => max(1, (int)round($h * $vw / max(1, $w)))];
            }
        }
        // no copy that wide: the file itself (an image narrower than $width has no copies)
        return ['url' => '/uploads/' . $this->cover, 'width' => $w, 'height' => $h];
    }

    /** srcset of the cover: its resized copies, and the file itself when there is no 1200 pixel copy */
    public function coverSrcset(): string
    {
        if ($this->cover === null) {
            return '';
        }
        $set = array_map(fn (int $vw): string => '/uploads/' . Uploads::variantName($this->cover, $vw) . " {$vw}w", $this->coverVariants);
        if ($this->coverVariants === [] || max($this->coverVariants) < 1200) {
            $set[] = "/uploads/{$this->cover} {$this->coverWidth}w";
        }
        return implode(', ', $set);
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
            'status' => $this->status,
            'published_at' => $this->publishedAt !== null ? self::iso($this->publishedAt) : null,
            'publish_at' => $this->publishAt !== null ? self::iso($this->publishAt) : null,
            'cover' => $this->cover !== null ? $baseUrl . $this->coverImage()['url'] : null,
            'updated_at' => self::iso($this->updatedAt),
            'tags' => array_column($this->tags, 'name'),
            'comment_count' => $this->commentCount,
            'reading_minutes' => $this->minutes(),
            'url' => $baseUrl . $this->path(),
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
