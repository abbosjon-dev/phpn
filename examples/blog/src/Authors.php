<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/** Reading and changing author profiles. */
final class Authors
{
    public const MAX_LINKS = 5;
    public const RULES = ['name' => 'required|max:100', 'slug' => 'max:120|slug', 'bio' => 'max:5000', 'links' => 'max:2000'];
    private const COLUMNS = 'SELECT id, name, slug, bio, links, avatar, updated_at FROM users';

    public function __construct(private Database $db)
    {
    }

    public function find(int $id): ?Author
    {
        $row = $this->db->one(self::COLUMNS . ' WHERE id = ?', [$id]);
        return $row === null ? null : Author::fromRow($row);
    }

    public function findBySlug(string $slug): ?Author
    {
        $row = $this->db->one(self::COLUMNS . ' WHERE slug = ?', [$slug]);
        return $row === null ? null : Author::fromRow($row);
    }

    /**
     * Authors with at least one published post, and the last change of their page: the newest post or the profile
     * (sitemap).
     * @return list<array{slug: string, lastmod: string}>
     */
    public function withPosts(): array
    {
        $rows = $this->db->all("SELECT u.slug, u.updated_at, MAX(CASE WHEN p.updated_at > p.published_at THEN p.updated_at ELSE p.published_at END) AS newest
            FROM users u JOIN posts p ON p.user_id = u.id AND p.published = 1 GROUP BY u.id, u.slug, u.updated_at ORDER BY u.id");
        return array_map(static fn (array $r): array => ['slug' => (string)$r['slug'],
            'lastmod' => max((string)$r['newest'], (string)($r['updated_at'] ?? ''))], $rows);
    }

    /**
     * Validates and saves the profile fields: name, slug (empty: made from the name), bio, links (one a line).
     * @throws HttpError 422 with a message per field
     */
    public function update(Author $author, array $input): Author
    {
        $fields = [
            'name' => trim((string)($input['name'] ?? '')),
            'slug' => trim((string)($input['slug'] ?? '')),
            'bio' => trim(str_replace("\r\n", "\n", (string)($input['bio'] ?? ''))),
            'links' => trim(str_replace("\r\n", "\n", (string)($input['links'] ?? ''))),
        ];
        $errors = Validator::check($fields, self::RULES, ['name' => t('profile.name'), 'slug' => t('field.slug'), 'bio' => t('profile.bio'), 'links' => t('profile.links')]);
        if (!isset($errors['slug']) && !isset($errors['name'])) {
            if ($fields['slug'] === '') {
                $fields['slug'] = self::uniqueSlug($this->db, $fields['name'], '', $author->id);
            } elseif ($this->db->value('SELECT id FROM users WHERE slug = ? AND id <> ?', [$fields['slug'], $author->id]) !== null) {
                $errors['slug'] = t('validation.taken_author', field: t('field.slug'));
            }
        }
        $links = [];
        foreach (explode("\n", $fields['links']) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('~^https?://[^\s/?#<>"\'`]+[^\s<>"\'`]*$~i', $line) || filter_var($line, FILTER_VALIDATE_URL) === false || strlen($line) > 300) {
                $errors['links'] ??= t('profile.bad_link', url: mb_strimwidth($line, 0, 60, '…'));
            }
            $links[] = $line;
        }
        if (count($links) > self::MAX_LINKS) {
            $errors['links'] ??= t('profile.too_many_links', n: self::MAX_LINKS);
        }
        if ($errors) {
            throw HttpError::validation($errors);
        }
        $this->db->update('users', $author->id, ['name' => $fields['name'], 'slug' => $fields['slug'], 'bio' => $fields['bio'],
            'links' => implode("\n", array_values(array_unique($links))), 'updated_at' => Database::now()]);
        Settings::touchContent($this->db); // the name in feeds, the sitemap's author pages
        return $this->find($author->id);
    }

    /** sets (or with null removes) the avatar; returns the one it replaced */
    public function setAvatar(Author $author, ?string $name): ?string
    {
        $this->db->update('users', $author->id, ['avatar' => $name, 'updated_at' => Database::now()]);
        Settings::touchContent($this->db);
        return $author->avatar;
    }

    /** a URL name for a user that no other user has: from the name, else the e-mail's local part, else "author" */
    public static function uniqueSlug(Database $db, string $name, string $email, ?int $id): string
    {
        $base = Posts::slugify($name, Posts::slugify((string)strstr($email . '@', '@', true), 'author'));
        $base = substr($base, 0, 100);
        $slug = $base;
        for ($n = 2; $db->value('SELECT id FROM users WHERE slug = ? AND id <> ?', [$slug, $id ?? 0]) !== null; $n++) {
            $slug = "$base-$n";
        }
        return $slug;
    }
}
