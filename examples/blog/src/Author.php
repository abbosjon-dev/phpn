<?php

declare(strict_types=1);

namespace Blog;

/**
 * Author profiles: the public page /authors/{slug} of every user, with a display name, a bio in Markdown (rendered
 * by Markdown, so raw HTML stays text), up to MAX_LINKS http(s) links and an avatar (two square copies made by
 * Uploads::storeAvatar()). Users edit their own profile at /admin/profile.
 */
final class Author
{
    /** @param list<string> $links */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public string $bio,
        public array $links,
        public ?string $avatar,
        public ?string $updatedAt,
    ) {
    }

    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)$row['id'],
            name: (string)$row['name'],
            slug: (string)$row['slug'],
            bio: (string)($row['bio'] ?? ''),
            links: array_values(array_filter(array_map('trim', explode("\n", (string)($row['links'] ?? ''))), static fn (string $l): bool => $l !== '')),
            avatar: isset($row['avatar']) && $row['avatar'] !== '' ? (string)$row['avatar'] : null,
            updatedAt: isset($row['updated_at']) ? (string)$row['updated_at'] : null,
        );
    }

    public function url(): string
    {
        return '/authors/' . rawurlencode($this->slug);
    }

    /** the avatar's square copy of $size pixels (Uploads::AVATAR_SIZES), or null without an avatar */
    public function avatarUrl(int $size): ?string
    {
        return $this->avatar !== null ? '/uploads/' . Uploads::variantName($this->avatar, $size) : null;
    }

    public function bioHtml(): string
    {
        return Markdown::toHtml($this->bio);
    }

    /** the bio as one line of plain text (meta description) */
    public function summary(int $length = 160): string
    {
        return Markdown::excerpt($this->bio, $length);
    }

    /** "https://github.com/someone" -> "github.com/someone" */
    public static function linkLabel(string $url): string
    {
        $label = (string)preg_replace('~^https?://(www\.)?~i', '', $url);
        return mb_strimwidth(rtrim($label, '/'), 0, 48, '…');
    }
}
