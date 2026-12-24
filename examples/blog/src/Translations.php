<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/**
 * Post translations (migration 019): per post and language other than the default a title, slug, body, excerpt and
 * SEO title / description. Each remembers the hash of the original it was made from, so the editor can tell a
 * translation that is current from one whose original changed since (outdated) and from none at all (missing).
 */
final class Translations
{
    public const MISSING = 'missing';
    public const OUTDATED = 'outdated';
    public const CURRENT = 'current';

    /** the fields of a translation, as the editor names them (tr_<locale>_<field>) */
    public const FIELDS = ['title', 'slug', 'body', 'excerpt', 'seo_title', 'seo_description'];

    public const RULES = ['title' => 'required|max:200', 'slug' => 'max:220|slug', 'body' => 'required|max:100000',
        'excerpt' => 'max:500', 'seo_title' => 'max:200', 'seo_description' => 'max:300'];

    public function __construct(private Database $db)
    {
    }

    /** the hash a translation keeps of the original it translates: the default language's title and text */
    public static function sourceHash(Post $post): string
    {
        return hash('sha256', $post->title . "\n" . $post->body);
    }

    /**
     * The translations of a post.
     * @return array<string, array{locale: string, title: string, slug: string, body: string, excerpt: string, seo_title: string, seo_description: string, source_hash: string, updated_at: string}>
     */
    public function forPost(int $postId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT * FROM post_translations WHERE post_id = ? ORDER BY locale', [$postId]) as $r) {
            $out[(string)$r['locale']] = ['locale' => (string)$r['locale'], 'title' => (string)$r['title'], 'slug' => (string)$r['slug'], 'body' => (string)$r['body'],
                'excerpt' => (string)$r['excerpt'], 'seo_title' => (string)$r['seo_title'], 'seo_description' => (string)$r['seo_description'],
                'source_hash' => (string)$r['source_hash'], 'updated_at' => (string)$r['updated_at']];
        }
        return $out;
    }

    /**
     * Missing, outdated or current, per language other than the default.
     * @param Post $post the post in the default language
     * @param ?array<string, array{source_hash: string}> $translations forPost() when already read
     * @return array<string, string>
     */
    public function states(Post $post, ?array $translations = null): array
    {
        $translations ??= $this->forPost($post->id);
        $hash = self::sourceHash($post);
        $out = [];
        foreach (Locales::others() as $l) {
            $out[$l] = !isset($translations[$l]) ? self::MISSING : ($translations[$l]['source_hash'] === $hash ? self::CURRENT : self::OUTDATED);
        }
        return $out;
    }

    /**
     * The states of many posts at once (the admin's post list).
     * @param list<Post> $posts in the default language
     * @return array<int, array<string, string>> post id => language => state
     */
    public function statesMany(array $posts): array
    {
        if ($posts === []) {
            return [];
        }
        $ids = array_map(static fn (Post $p): int => $p->id, $posts);
        $hashes = [];
        foreach ($this->db->all('SELECT post_id, locale, source_hash FROM post_translations WHERE post_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
            $hashes[(int)$r['post_id']][(string)$r['locale']] = ['source_hash' => (string)$r['source_hash']];
        }
        $out = [];
        foreach ($posts as $p) {
            $out[$p->id] = $this->states($p, $hashes[$p->id] ?? []);
        }
        return $out;
    }

    /**
     * The editor's fields of every translation language: tr_<locale>_<field>.
     * @return array<string, array<string, string>> language => field => value
     */
    public static function input(callable $value): array
    {
        $out = [];
        foreach (Locales::others() as $l) {
            foreach (self::FIELDS as $f) {
                $v = $value("tr_{$l}_$f");
                $out[$l][$f] = is_string($v) ? $v : '';
            }
        }
        return $out;
    }

    /**
     * Checks the translations of the editor without saving them: errors keyed by the form's field names
     * (tr_uz_title ...). A language whose fields are all empty is fine (no translation; an existing one is removed).
     * @param array<string, array<string, string>> $input language => field => value
     * @return array<string, string>
     */
    public function validate(array $input, ?int $postId): array
    {
        $errors = [];
        foreach ($input as $l => $fields) {
            if (!Locales::valid($l) || $l === Locales::DEFAULT || self::blank($fields)) {
                continue;
            }
            $clean = self::clean($fields);
            foreach (Validator::check($clean, self::RULES) as $f => $message) {
                $errors["tr_{$l}_$f"] = $message;
            }
            if ($clean['slug'] !== '' && !isset($errors["tr_{$l}_slug"])
                && $this->db->value('SELECT id FROM post_translations WHERE locale = ? AND slug = ? AND post_id <> ?', [$l, $clean['slug'], $postId ?? 0]) !== null) {
                $errors["tr_{$l}_slug"] = t('validation.taken', field: t('field.slug'));
            }
        }
        return $errors;
    }

    /**
     * Saves the translations of a post (validate() first): new or changed ones get the hash of the post's current
     * original; empty languages are removed. Returns per language what happened: created, updated, deleted
     * (unchanged languages are left out).
     * @param Post $post the saved post, in the default language
     * @param array<string, array<string, string>> $input
     * @return array<string, string>
     */
    public function save(Post $post, array $input): array
    {
        $errors = $this->validate($input, $post->id);
        if ($errors) {
            throw HttpError::validation($errors);
        }
        $existing = $this->forPost($post->id);
        $hash = self::sourceHash($post);
        $now = Database::now();
        $changes = [];
        $this->db->transaction(function (Database $db) use ($post, $input, $existing, $hash, $now, &$changes): void {
            foreach ($input as $l => $fields) {
                if (!Locales::valid($l) || $l === Locales::DEFAULT) {
                    continue;
                }
                $old = $existing[$l] ?? null;
                if (self::blank($fields)) {
                    if ($old !== null) {
                        $db->run('DELETE FROM post_translations WHERE post_id = ? AND locale = ?', [$post->id, $l]);
                        $changes[$l] = 'deleted';
                    }
                    continue;
                }
                $row = self::clean($fields);
                if ($row['slug'] === '') {
                    $row['slug'] = $old['slug'] ?? $this->uniqueSlug(Posts::slugify($row['title']), $l, $post->id);
                }
                if ($old === null) {
                    $db->insert('post_translations', $row + ['post_id' => $post->id, 'locale' => $l, 'source_hash' => $hash, 'created_at' => $now, 'updated_at' => $now]);
                    $changes[$l] = 'created';
                    continue;
                }
                $same = true;
                foreach (self::FIELDS as $f) {
                    $same = $same && $old[$f] === $row[$f];
                }
                if (!$same) {
                    // saving the translation is what confirms it matches the current original
                    $db->run('UPDATE post_translations SET title = ?, slug = ?, body = ?, excerpt = ?, seo_title = ?, seo_description = ?, source_hash = ?, updated_at = ?
                        WHERE post_id = ? AND locale = ?', [$row['title'], $row['slug'], $row['body'], $row['excerpt'], $row['seo_title'], $row['seo_description'], $hash, $now, $post->id, $l]);
                    $changes[$l] = 'updated';
                }
            }
            if ($changes) {
                Settings::touchContent($db, in_array('deleted', $changes, true));
            }
        });
        return $changes;
    }

    /** marks a translation as matching the current original without changing its text ("still correct") */
    public function confirm(Post $post, string $locale): bool
    {
        return $this->db->run('UPDATE post_translations SET source_hash = ? WHERE post_id = ? AND locale = ?', [self::sourceHash($post), $post->id, $locale])->rowCount() > 0;
    }

    /** @param array<string, string> $fields */
    private static function blank(array $fields): bool
    {
        foreach (self::FIELDS as $f) {
            if (trim((string)($fields[$f] ?? '')) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, string> $fields
     * @return array{title: string, slug: string, body: string, excerpt: string, seo_title: string, seo_description: string}
     */
    private static function clean(array $fields): array
    {
        return [
            'title' => trim((string)($fields['title'] ?? '')),
            'slug' => trim((string)($fields['slug'] ?? '')),
            'body' => trim(str_replace("\r\n", "\n", (string)($fields['body'] ?? ''))),
            'excerpt' => trim(str_replace("\r\n", "\n", (string)($fields['excerpt'] ?? ''))),
            'seo_title' => trim((string)($fields['seo_title'] ?? '')),
            'seo_description' => trim(str_replace(["\r\n", "\n"], ' ', (string)($fields['seo_description'] ?? ''))),
        ];
    }

    private function uniqueSlug(string $base, string $locale, int $postId): string
    {
        $slug = $base;
        for ($n = 2; $this->db->value('SELECT id FROM post_translations WHERE locale = ? AND slug = ? AND post_id <> ?', [$locale, $slug, $postId]) !== null; $n++) {
            $slug = "$base-$n";
        }
        return $slug;
    }
}
