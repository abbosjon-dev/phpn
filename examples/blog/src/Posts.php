<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/** Posts and their tags: queries, pagination, search and changes. */
final class Posts
{
    public const RULES = ['title' => 'required|max:200', 'slug' => 'max:220|slug', 'body' => 'required|max:100000', 'tags' => 'max:300',
        'excerpt' => 'max:500', 'seo_title' => 'max:200', 'seo_description' => 'max:300'];

    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const PUBLISHED = 'published';
    public const STATUSES = [self::DRAFT, self::SCHEDULED, self::PUBLISHED];

    /** the columns of a post: the author's name, the cover image's size, the approved and the pending comments */
    private const COLUMNS = "SELECT p.*, u.name AS author, u.slug AS author_slug,
        cu.width AS cover_width, cu.height AS cover_height, cu.variants AS cover_variants,
        (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'approved') AS comment_count,
        (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'pending') AS pending_count";

    private const JOINS = ' LEFT JOIN users u ON u.id = p.user_id LEFT JOIN uploads cu ON cu.name = p.cover';
    private const SELECT = self::COLUMNS . ' FROM posts p' . self::JOINS;

    public function __construct(private Database $db)
    {
    }

    /**
     * The columns of a post in a language: in another language than the default the translation's text comes along
     * (tr_*; hydrate() puts it in place), and posts without a translation are left out (an inner join).
     */
    private static function columns(string $locale): string
    {
        return self::COLUMNS . ($locale === Locales::DEFAULT ? '' : ', tr.locale AS tr_locale, tr.title AS tr_title, tr.slug AS tr_slug, tr.body AS tr_body,
            tr.excerpt AS tr_excerpt, tr.seo_title AS tr_seo_title, tr.seo_description AS tr_seo_description');
    }

    /** the joins of a post in a language (the translation's) */
    private static function joins(string $locale): string
    {
        return self::JOINS . self::translationJoin($locale);
    }

    /** "" for the default language, otherwise the join to the translation (the locale is one of Locales::ALL) */
    private static function translationJoin(string $locale, string $alias = 'tr'): string
    {
        if ($locale === Locales::DEFAULT) {
            return '';
        }
        if (!Locales::valid($locale)) {
            throw new \InvalidArgumentException("unknown language: $locale");
        }
        return " JOIN post_translations $alias ON $alias.post_id = p.id AND $alias.locale = '$locale'";
    }

    private static function select(string $locale): string
    {
        return self::columns($locale) . ' FROM posts p' . self::joins($locale);
    }

    /**
     * One page of posts, newest first; in another language only the posts translated into it.
     * @return Page<Post>
     */
    public function paginate(int $page, int $perPage, ?string $tag = null, bool $drafts = false, ?int $author = null, string $locale = Locales::DEFAULT): Page
    {
        $where = $drafts ? [] : ['p.published = 1'];
        $params = [];
        if ($author !== null) {
            $where[] = 'p.user_id = ?';
            $params[] = $author;
        }
        if ($tag !== null) {
            $where[] = 'p.id IN (SELECT pt.post_id FROM post_tag pt JOIN tags t ON t.id = pt.tag_id WHERE t.slug = ?)';
            $params[] = $tag;
        }
        $cond = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)$this->db->value('SELECT COUNT(*) FROM posts p' . self::translationJoin($locale) . $cond, $params);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all(self::select($locale) . "$cond ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT ? OFFSET ?",
            [...$params, $perPage, ($page - 1) * $perPage]);
        return new Page($this->hydrate($rows), $page, $perPage, $total);
    }

    /**
     * Published posts matching a query: SQLite FTS5 (ranked, prefix match on every word) when the index exists,
     * otherwise LIKE (ILIKE on PostgreSQL) on title and body. In another language than the default only the
     * translations into it are searched.
     * @return Page<Post>
     */
    public function search(string $query, int $page, int $perPage, string $locale = Locales::DEFAULT): Page
    {
        $words = Search::words($query);
        if (!$words) {
            return new Page([], 1, $perPage, 0);
        }
        if ($locale !== Locales::DEFAULT) {
            return $this->searchTranslations($words, $page, $perPage, $locale);
        }
        if ($this->db->fullText()) {
            // each word quoted (no FTS syntax from the visitor) and prefix-matched: "nativ"* finds "native"
            $match = implode(' ', array_map(static fn (string $w): string => '"' . str_replace('"', '""', $w) . '"*', $words));
            $from = ' FROM posts_fts f JOIN posts p ON p.id = f.rowid WHERE posts_fts MATCH ? AND p.published = 1';
            $total = (int)$this->db->value("SELECT COUNT(*)$from", [$match]);
            $page = Page::clamp($page, $total, $perPage);
            $rows = $this->db->all(self::COLUMNS
                . str_replace(' WHERE', self::JOINS . ' WHERE', $from)
                . ' ORDER BY bm25(posts_fts, 5.0, 1.0) LIMIT ? OFFSET ?', [$match, $perPage, ($page - 1) * $perPage]);
            return new Page($this->hydrate($rows), $page, $perPage, $total);
        }
        $like = $this->db->driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $cond = [];
        $params = [];
        foreach ($words as $w) {
            $cond[] = "(p.title $like ? ESCAPE '!' OR p.body $like ? ESCAPE '!')";
            $pattern = '%' . strtr($w, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $pattern, $pattern);
        }
        $where = ' WHERE p.published = 1 AND ' . implode(' AND ', $cond);
        $total = (int)$this->db->value("SELECT COUNT(*) FROM posts p$where", $params);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all(self::SELECT . "$where ORDER BY p.published_at DESC LIMIT ? OFFSET ?", [...$params, $perPage, ($page - 1) * $perPage]);
        return new Page($this->hydrate($rows), $page, $perPage, $total);
    }

    /**
     * search() in a translation language: the translations' FTS5 index (post_translations_fts) when it exists,
     * otherwise LIKE / ILIKE on their title and body.
     * @param list<string> $words
     * @return Page<Post>
     */
    private function searchTranslations(array $words, int $page, int $perPage, string $locale): Page
    {
        $join = self::translationJoin($locale); // also checks $locale
        if ($this->db->driver === 'sqlite' && $this->db->hasTable('post_translations_fts')) {
            $match = implode(' ', array_map(static fn (string $w): string => '"' . str_replace('"', '""', $w) . '"*', $words));
            $from = " FROM post_translations_fts f JOIN post_translations tr ON tr.id = f.rowid AND tr.locale = '$locale' JOIN posts p ON p.id = tr.post_id";
            $where = ' WHERE post_translations_fts MATCH ? AND p.published = 1';
            $total = (int)$this->db->value("SELECT COUNT(*)$from$where", [$match]);
            $page = Page::clamp($page, $total, $perPage);
            $rows = $this->db->all(self::columns($locale) . $from . self::JOINS . $where . ' ORDER BY bm25(post_translations_fts, 5.0, 1.0) LIMIT ? OFFSET ?',
                [$match, $perPage, ($page - 1) * $perPage]);
            return new Page($this->hydrate($rows), $page, $perPage, $total);
        }
        $like = $this->db->driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $cond = [];
        $params = [];
        foreach ($words as $w) {
            $cond[] = "(tr.title $like ? ESCAPE '!' OR tr.body $like ? ESCAPE '!')";
            $pattern = '%' . strtr($w, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $pattern, $pattern);
        }
        $where = ' WHERE p.published = 1 AND ' . implode(' AND ', $cond);
        $total = (int)$this->db->value("SELECT COUNT(*) FROM posts p$join$where", $params);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all(self::select($locale) . "$where ORDER BY p.published_at DESC LIMIT ? OFFSET ?", [...$params, $perPage, ($page - 1) * $perPage]);
        return new Page($this->hydrate($rows), $page, $perPage, $total);
    }

    /** @return list<Post> the newest published posts (RSS) in a language */
    public function latest(int $limit, string $locale = Locales::DEFAULT): array
    {
        return $this->hydrate($this->db->all(self::select($locale) . ' WHERE p.published = 1 ORDER BY p.published_at DESC, p.id DESC LIMIT ?', [$limit]));
    }

    /** the post with this slug in a language (a translation's slug in the others) */
    public function findBySlug(string $slug, bool $drafts = false, string $locale = Locales::DEFAULT): ?Post
    {
        $column = $locale === Locales::DEFAULT ? 'p.slug' : 'tr.slug';
        $row = $this->db->one(self::select($locale) . " WHERE $column = ?" . ($drafts ? '' : ' AND p.published = 1'), [$slug]);
        return $row === null ? null : $this->hydrate([$row])[0];
    }

    /**
     * The translation's slug of the post whose default-language slug (current or old) is $slug, or null: /uz/posts/<the
     * English slug> answers 301 to the Uzbek address.
     */
    public function translatedSlug(string $slug, string $locale, bool $drafts = false): ?string
    {
        $published = $drafts ? '' : ' AND p.published = 1';
        $join = self::translationJoin($locale);
        $new = $this->db->value("SELECT tr.slug FROM posts p$join WHERE p.slug = ?$published", [$slug])
            ?? $this->db->value("SELECT tr.slug FROM post_slugs s JOIN posts p ON p.id = s.post_id$join WHERE s.slug = ?$published", [$slug]);
        return $new === null ? null : (string)$new;
    }

    /**
     * The current slug of the post that had $slug before it was renamed (post_slugs), or null; drafts only with
     * $drafts. /posts/<old slug> redirects there with 301.
     */
    public function renamedTo(string $slug, bool $drafts = false): ?string
    {
        $new = $this->db->value('SELECT p.slug FROM post_slugs s JOIN posts p ON p.id = s.post_id WHERE s.slug = ?'
            . ($drafts ? '' : ' AND p.published = 1'), [$slug]);
        return $new === null ? null : (string)$new;
    }

    /** @return list<string> the slugs a post had before (newest first) */
    public function oldSlugs(int $postId): array
    {
        return array_map('strval', array_column($this->db->all('SELECT slug FROM post_slugs WHERE post_id = ? ORDER BY created_at DESC, slug', [$postId]), 'slug'));
    }

    /**
     * Every published post for the sitemap: slug, last change and the translations (language => slug, last change),
     * oldest first.
     * @return list<array{slug: string, lastmod: string, translations: array<string, array{slug: string, lastmod: string}>}>
     */
    public function sitemapEntries(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT id, slug, updated_at, published_at FROM posts WHERE published = 1 ORDER BY published_at, id') as $r) {
            $out[(int)$r['id']] = ['slug' => (string)$r['slug'], 'lastmod' => max((string)$r['updated_at'], (string)$r['published_at']), 'translations' => []];
        }
        foreach ($this->db->all('SELECT t.post_id, t.locale, t.slug, t.updated_at FROM post_translations t JOIN posts p ON p.id = t.post_id
            WHERE p.published = 1 ORDER BY t.locale') as $t) {
            if (isset($out[(int)$t['post_id']]) && Locales::valid($t['locale'])) {
                $e = &$out[(int)$t['post_id']];
                $e['translations'][(string)$t['locale']] = ['slug' => (string)$t['slug'], 'lastmod' => max($e['lastmod'], (string)$t['updated_at'])];
                unset($e);
            }
        }
        return array_values($out);
    }

    public function find(int $id): ?Post
    {
        $row = $this->db->one(self::SELECT . ' WHERE p.id = ?', [$id]);
        return $row === null ? null : $this->hydrate([$row])[0];
    }

    /** @return list<array{name: string, slug: string, count: int}> tags of published posts (in a language), most used first */
    public function tagCloud(int $limit = 20, string $locale = Locales::DEFAULT): array
    {
        $rows = $this->db->all('SELECT t.name, t.slug, COUNT(*) AS n FROM tags t JOIN post_tag pt ON pt.tag_id = t.id
            JOIN posts p ON p.id = pt.post_id AND p.published = 1' . self::translationJoin($locale) . ' GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT ?', [$limit]);
        return array_map(static fn (array $r): array => ['name' => (string)$r['name'], 'slug' => (string)$r['slug'], 'count' => (int)$r['n']], $rows);
    }

    /**
     * Every tag that has published posts, by name, with the number of posts and the newest change of one of them
     * (the tag index, the sitemap).
     * @return list<array{name: string, slug: string, count: int, lastmod: string}>
     */
    public function tagIndex(string $locale = Locales::DEFAULT): array
    {
        $rows = $this->db->all('SELECT t.name, t.slug, COUNT(*) AS n, MAX(CASE WHEN p.updated_at > p.published_at THEN p.updated_at ELSE p.published_at END) AS newest
            FROM tags t JOIN post_tag pt ON pt.tag_id = t.id JOIN posts p ON p.id = pt.post_id AND p.published = 1' . self::translationJoin($locale) . '
            GROUP BY t.id, t.name, t.slug');
        $tags = array_map(static fn (array $r): array => ['name' => (string)$r['name'], 'slug' => (string)$r['slug'], 'count' => (int)$r['n'],
            'lastmod' => (string)$r['newest']], $rows);
        usort($tags, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['slug']] <=> [mb_strtolower($b['name']), $b['slug']]);
        return $tags;
    }

    public function tagName(string $slug): ?string
    {
        $name = $this->db->value('SELECT name FROM tags WHERE slug = ?', [$slug]);
        return $name === null ? null : (string)$name;
    }

    /**
     * Validates and creates a post. $input: title, body, slug (optional: made from the title), tags ("a, b" or a
     * list), published (bool).
     * @throws HttpError 422 with a message per field
     */
    public function create(array $input, ?int $userId): Post
    {
        $data = $this->validated($input, null);
        $now = Database::now();
        $id = $this->db->transaction(function (Database $db) use ($data, $userId, $now): int {
            $id = $db->insert('posts', [
                'user_id' => $userId,
                'title' => $data['title'],
                'slug' => $data['slug'],
                'body' => $data['body'],
                'excerpt' => $data['excerpt'],
                'seo_title' => $data['seo_title'],
                'seo_description' => $data['seo_description'],
                'status' => $data['status'],
                'published' => $data['status'] === self::PUBLISHED ? 1 : 0,
                'published_at' => $data['status'] === self::PUBLISHED ? $now : null,
                'publish_at' => $data['publish_at'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->syncTags($id, $data['tags']);
            $db->run('DELETE FROM post_slugs WHERE slug = ?', [$data['slug']]); // a live post wins over an old address
            Settings::touchContent($db);
            return $id;
        });
        return $this->find($id);
    }

    /** validates and changes a post; fields missing from $input keep their value */
    public function update(Post $post, array $input): Post
    {
        if (!isset($input['status']) && !isset($input['published'])) {
            // neither given: the post keeps its status (and its time when scheduled)
            $input += ['status' => $post->status, 'publish_at' => $post->publishAt];
        }
        $input += ['title' => $post->title, 'slug' => $post->slug, 'body' => $post->body, 'tags' => $post->tagNames(),
            'excerpt' => $post->excerptText, 'seo_title' => $post->seoTitle, 'seo_description' => $post->seoDescription];
        $data = $this->validated($input, $post->id, $post->scheduled() ? $post->publishAt : null);
        $this->db->transaction(function (Database $db) use ($post, $data): void {
            $published = $data['status'] === self::PUBLISHED;
            $db->update('posts', $post->id, [
                'title' => $data['title'],
                'slug' => $data['slug'],
                'body' => $data['body'],
                'excerpt' => $data['excerpt'],
                'seo_title' => $data['seo_title'],
                'seo_description' => $data['seo_description'],
                'status' => $data['status'],
                'published' => $published ? 1 : 0,
                // first publication sets the date; unpublishing keeps it for when the post comes back
                'published_at' => $post->publishedAt ?? ($published ? Database::now() : null),
                'publish_at' => $data['publish_at'],
                'updated_at' => Database::now(),
            ]);
            $this->syncTags($post->id, $data['tags']);
            if ($data['slug'] !== $post->slug) {
                // the old address keeps working: /posts/<old> -> 301 -> /posts/<new>
                $db->run('DELETE FROM post_slugs WHERE slug IN (?, ?)', [$post->slug, $data['slug']]);
                $db->run('INSERT INTO post_slugs (slug, post_id, created_at) VALUES (?, ?, ?)', [$post->slug, $post->id, Database::now()]);
            }
            Settings::touchContent($db, $post->published && !$published);
        });
        return $this->find($post->id);
    }

    public function delete(Post $post): void
    {
        $this->db->transaction(function (Database $db) use ($post): void {
            // explicit, so it does not depend on foreign key enforcement
            $db->run('DELETE FROM comments WHERE post_id = ?', [$post->id]);
            $db->run('DELETE FROM post_tag WHERE post_id = ?', [$post->id]);
            $db->run('DELETE FROM post_slugs WHERE post_id = ?', [$post->id]);
            $db->run('DELETE FROM post_translations WHERE post_id = ?', [$post->id]);
            $db->run('DELETE FROM posts WHERE id = ?', [$post->id]);
            $db->run('DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM post_tag)');
            Settings::touchContent($db, $post->published);
        });
    }

    /** "Hello, World!" -> "hello-world" */
    public static function slugify(string $text, string $fallback = 'post'): string
    {
        $slug = strtr(mb_strtolower($text), ['ʻ' => '', '’' => '', "'" => '']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return substr($slug, 0, 200) ?: $fallback;
    }

    /** a tag's URL name; tags without Latin letters or digits get a short hash */
    private static function tagSlug(string $name): string
    {
        return self::slugify($name, substr(md5(mb_strtolower($name)), 0, 8));
    }

    /**
     * The status from `status` (draft, scheduled, published) or, without it, from `published` (true: published,
     * otherwise draft); `publish_at` is needed for scheduled and must lie in the future, unless it is $keep (the time
     * the post is scheduled for already). Times: "2026-12-24T09:30" (the editor), "2026-12-24 09:30:00",
     * "2026-12-24T09:30:00Z", all UTC.
     * @return array{title: string, slug: string, body: string, tags: list<string>, status: string, publish_at: ?string, excerpt: string, seo_title: string, seo_description: string}
     */
    private function validated(array $input, ?int $id, ?string $keep = null): array
    {
        $tags = $input['tags'] ?? '';
        $tagText = is_array($tags) ? implode(', ', array_map('strval', $tags)) : (string)$tags;
        $fields = [
            'title' => trim((string)($input['title'] ?? '')),
            'slug' => trim((string)($input['slug'] ?? '')),
            'body' => trim(str_replace("\r\n", "\n", (string)($input['body'] ?? ''))),
            'tags' => $tagText,
            'excerpt' => trim(str_replace("\r\n", "\n", (string)($input['excerpt'] ?? ''))),
            'seo_title' => trim((string)($input['seo_title'] ?? '')),
            'seo_description' => trim(str_replace(["\r\n", "\n"], ' ', (string)($input['seo_description'] ?? ''))),
        ];
        $errors = Validator::check($fields, self::RULES);
        if ($fields['slug'] === '' && !isset($errors['title'])) {
            $fields['slug'] = $this->uniqueSlug(self::slugify($fields['title']), $id);
        } elseif (!isset($errors['slug']) && $this->db->value('SELECT id FROM posts WHERE slug = ? AND id <> ?', [$fields['slug'], $id ?? 0]) !== null) {
            $errors['slug'] = t('validation.taken', field: t('field.slug'));
        }
        $published = $input['published'] ?? false;
        $status = $input['status'] ?? null;
        if ($status === null || $status === '') {
            $status = $published === true || in_array($published, ['1', 'on', 'true', 1], true) ? self::PUBLISHED : self::DRAFT;
        }
        $publishAt = null;
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            $errors['status'] = t('validation.status');
            $status = self::DRAFT;
        } elseif ($status === self::SCHEDULED) {
            $publishAt = self::time($input['publish_at'] ?? null);
            if ($publishAt !== null && $keep !== null && substr($publishAt, 0, 16) === substr($keep, 0, 16)) {
                $publishAt = $keep; // the editor shows minutes: the same minute keeps the time the post had
            }
            if ($publishAt === null) {
                $raw = $input['publish_at'] ?? null;
                $errors['publish_at'] = t($raw === null || (is_string($raw) && trim($raw) === '') ? 'validation.publish_at_required' : 'validation.publish_at_format');
            } elseif ($publishAt <= Database::now() && $publishAt !== $keep) {
                $errors['publish_at'] = t('validation.publish_at_future');
            }
        }
        if ($errors) {
            throw HttpError::validation($errors);
        }
        $names = [];
        foreach (explode(',', $tagText) as $t) {
            $t = trim(preg_replace('/\s+/', ' ', $t) ?? '');
            if (preg_match('/[\p{L}\p{N}]/u', $t)) {
                $t = mb_substr($t, 0, 50);
                $names[mb_strtolower($t)] ??= $t; // "PHP" and "php" are one tag
            }
        }
        return [
            'title' => $fields['title'],
            'slug' => $fields['slug'],
            'body' => $fields['body'],
            'tags' => array_values($names),
            'status' => $status,
            'publish_at' => $publishAt,
            'excerpt' => $fields['excerpt'],
            'seo_title' => $fields['seo_title'],
            'seo_description' => $fields['seo_description'],
        ];
    }

    /** "2026-12-24T09:30", "2026-12-24 09:30:00", "2026-12-24T09:30:00Z" (UTC) -> "2026-12-24 09:30:00"; null if none */
    public static function time(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]00:?00)?$/', trim($value), $m)) {
            return null;
        }
        [$y, $mo, $d, $h, $mi, $sec] = [(int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4], (int)$m[5], (int)($m[6] ?? 0)];
        if ($y < 2000 || $y > 9999 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $sec > 59) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $sec);
    }

    /**
     * Publishes the scheduled posts whose time has come: they become published with publish_at as their
     * publication date, and the feeds and the sitemap are made again (Settings::touchContent(), HttpCache). Called
     * before requests are handled (App), so no cron job or worker is needed, and by `blog schedule:run`; when nothing
     * is due it costs one indexed MIN() query. Each post is published by one conditional UPDATE, so two runs at the
     * same time (several workers, a cron job) publish it once: only the run whose UPDATE changed the row lists it.
     * @return list<array{id: int, title: string, publish_at: string}> the posts this call published
     */
    public function publishDue(?string $now = null): array
    {
        $now ??= Database::now();
        $next = $this->db->value('SELECT MIN(publish_at) FROM posts WHERE status = ?', [self::SCHEDULED]);
        if ($next === null || (string)$next > $now) {
            return [];
        }
        $done = [];
        foreach ($this->db->all("SELECT id, title, publish_at FROM posts WHERE status = 'scheduled' AND publish_at <= ? ORDER BY publish_at, id", [$now]) as $r) {
            $n = $this->db->run("UPDATE posts SET status = 'published', published = 1, published_at = publish_at, publish_at = NULL
                WHERE id = ? AND status = 'scheduled' AND publish_at <= ?", [(int)$r['id'], $now])->rowCount();
            if ($n > 0) {
                $done[] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'publish_at' => (string)$r['publish_at']];
            }
        }
        if ($done) {
            Settings::touchContent($this->db);
        }
        return $done;
    }

    /**
     * The posts of a calendar: scheduled ones by publish_at and published ones by published_at between $from and $to
     * (UTC, "Y-m-d H:i:s", $to excluded), in time order.
     * @return list<Post>
     */
    public function calendar(string $from, string $to): array
    {
        return $this->hydrate($this->db->all(self::SELECT . " WHERE (p.status = 'scheduled' AND p.publish_at >= ? AND p.publish_at < ?)
            OR (p.status = 'published' AND p.published_at >= ? AND p.published_at < ?)
            ORDER BY CASE WHEN p.status = 'scheduled' THEN p.publish_at ELSE p.published_at END, p.id", [$from, $to, $from, $to]));
    }

    /** @return array{draft: int, scheduled: int, published: int} */
    public function statusCounts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM posts GROUP BY status') as $r) {
            $counts[(string)$r['status']] = (int)$r['n'];
        }
        return $counts;
    }

    /** @return list<Post> the published posts read most often */
    public function mostViewed(int $limit): array
    {
        return $this->hydrate($this->db->all(self::SELECT . ' WHERE p.published = 1 AND p.views > 0 ORDER BY p.views DESC, p.id DESC LIMIT ?', [$limit]));
    }

    /** @return list<Post> the scheduled posts, the next one first */
    public function upcoming(int $limit): array
    {
        return $this->hydrate($this->db->all(self::SELECT . ' WHERE p.status = ? ORDER BY p.publish_at, p.id LIMIT ?', [self::SCHEDULED, $limit]));
    }

    /**
     * The posts with these ids (unknown ids are left out), newest first.
     * @param list<int> $ids
     * @return list<Post>
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        return $this->hydrate($this->db->all(self::SELECT . ' WHERE p.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
            ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC', $ids));
    }

    public function idBySlug(string $slug): ?int
    {
        $id = $this->db->value('SELECT id FROM posts WHERE slug = ?', [$slug]);
        return $id === null ? null : (int)$id;
    }

    /** @return list<Post> every post, drafts and scheduled ones too, oldest first (an export) */
    public function everything(): array
    {
        return $this->hydrate($this->db->all(self::SELECT . ' ORDER BY p.created_at, p.id'));
    }

    /**
     * Publishes posts now (bulk action): drafts and scheduled posts become published; a post published before keeps
     * its first publication date. Returns how many changed.
     * @param list<int> $ids
     */
    public function publishMany(array $ids): int
    {
        return $this->setStatusMany($ids, "status = 'published', published = 1, published_at = COALESCE(published_at, ?), publish_at = NULL, updated_at = ?",
            [Database::now(), Database::now()], "status <> 'published'");
    }

    /** takes posts offline (bulk action): they become drafts; the publication date is kept for when they come back */
    public function unpublishMany(array $ids): int
    {
        return $this->setStatusMany($ids, "status = 'draft', published = 0, publish_at = NULL, updated_at = ?", [Database::now()], "status <> 'draft'", true);
    }

    /** @param list<int> $ids */
    private function setStatusMany(array $ids, string $set, array $params, string $unless, bool $removes = false): int
    {
        if ($ids === []) {
            return 0;
        }
        $n = $this->db->run("UPDATE posts SET $set WHERE $unless AND id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')', [...$params, ...$ids])->rowCount();
        if ($n > 0) {
            Settings::touchContent($this->db, $removes);
        }
        return $n;
    }

    /**
     * Adds a tag to posts (bulk action); their other tags stay. Returns the tag's name as stored (an existing tag of
     * another letter case keeps its own) and how many posts got it.
     * @param list<int> $ids
     * @return array{string, int}
     */
    public function addTag(array $ids, string $name): array
    {
        $name = mb_substr(trim((string)preg_replace('/\s+/', ' ', $name)), 0, 50);
        return $this->db->transaction(function (Database $db) use ($ids, $name): array {
            $tagId = $this->tagId($name);
            $added = 0;
            foreach ($ids as $id) {
                $added += $db->run('INSERT INTO post_tag (post_id, tag_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$id, $tagId])->rowCount();
                $db->run('UPDATE posts SET updated_at = ? WHERE id = ?', [Database::now(), $id]);
            }
            Settings::touchContent($db);
            return [(string)$db->value('SELECT name FROM tags WHERE id = ?', [$tagId]), $added];
        });
    }

    /** whether a bulk action's tag name can be a tag: a letter or digit in it, at most 50 characters */
    public static function validTagName(string $name): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $name) === 1 && mb_strlen(trim($name)) <= 50 && !str_contains($name, ',');
    }

    /**
     * Creates or updates (the same slug) a post from an import. $data was checked by Transfer: title, slug, body,
     * tags (list), status, publish_at, published_at, created_at (null: now). A scheduled post whose time has passed
     * is published by the next request (publishDue()). Returns the post and whether it is new.
     * @return array{Post, bool}
     */
    public function import(array $data, ?int $userId): array
    {
        $old = $this->db->one('SELECT id, title, body, status, published_at, publish_at FROM posts WHERE slug = ?', [$data['slug']]);
        $existing = $old['id'] ?? null;
        $now = Database::now();
        $published = $data['status'] === self::PUBLISHED;
        // no date in the archive: an existing post keeps its own
        $publishedAt = $data['published_at'] ?? ($old['published_at'] ?? null) ?? ($published ? $now : null);
        $id = $this->db->transaction(function (Database $db) use ($data, $existing, $old, $userId, $now, $published, $publishedAt): int {
            $row = ['title' => $data['title'], 'body' => $data['body'], 'status' => $data['status'], 'published' => $published ? 1 : 0,
                'published_at' => $publishedAt, 'publish_at' => $data['status'] === self::SCHEDULED ? $data['publish_at'] : null];
            if ($existing !== null) {
                $same = $old !== null && (string)$old['title'] === $row['title'] && (string)$old['body'] === $row['body'] && (string)$old['status'] === $row['status']
                    && $old['published_at'] === $row['published_at'] && $old['publish_at'] === $row['publish_at'];
                $db->update('posts', (int)$existing, $row + ($same ? [] : ['updated_at' => $now]));
                $id = (int)$existing;
            } else {
                $id = $db->insert('posts', $row + ['user_id' => $userId, 'slug' => $data['slug'], 'created_at' => $data['created_at'] ?? $now, 'updated_at' => $now]);
                $db->run('DELETE FROM post_slugs WHERE slug = ?', [$data['slug']]);
            }
            $this->syncTags($id, $data['tags']);
            Settings::touchContent($db, $old !== null && (string)$old['status'] === self::PUBLISHED && !$published);
            return $id;
        });
        return [$this->find($id), $existing === null];
    }

    /**
     * The tag names of a list or "a, b" text as a post keeps them: trimmed, at most 50 characters, with a letter or
     * digit, "PHP" and "php" once.
     * @param list<string>|string $tags
     * @return list<string>
     */
    public static function tagList(array|string $tags): array
    {
        $names = [];
        foreach (is_array($tags) ? $tags : explode(',', $tags) as $t) {
            $t = trim(preg_replace('/\s+/', ' ', (string)$t) ?? '');
            if (preg_match('/[\p{L}\p{N}]/u', $t)) {
                $t = mb_substr($t, 0, 50);
                $names[mb_strtolower($t)] ??= $t;
            }
        }
        return array_values($names);
    }

    /** sets or removes (null) a post's cover image; returns the cover it had */
    public function setCover(Post $post, ?string $name): ?string
    {
        $this->db->run('UPDATE posts SET cover = ?, updated_at = ? WHERE id = ?', [$name, Database::now(), $post->id]);
        Settings::touchContent($this->db);
        return $post->cover;
    }

    private function uniqueSlug(string $base, ?int $id): string
    {
        $slug = $base;
        for ($n = 2; $this->db->value('SELECT id FROM posts WHERE slug = ? AND id <> ?', [$slug, $id ?? 0]) !== null; $n++) {
            $slug = "$base-$n";
        }
        return $slug;
    }

    /** @param list<string> $names */
    private function syncTags(int $postId, array $names): void
    {
        $this->db->run('DELETE FROM post_tag WHERE post_id = ?', [$postId]);
        foreach ($names as $name) {
            $tagId = $this->tagId($name);
            $this->db->run('INSERT INTO post_tag (post_id, tag_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$postId, (int)$tagId]);
        }
        $this->db->run('DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM post_tag)');
    }

    /**
     * The tag named $name (any letter case), created when there is none. A tag's slug is made once, when the tag is
     * created, and never changes; tags whose names make the same slug ("C" and "C++") get -2, -3, ...
     */
    private function tagId(string $name): int
    {
        $base = self::tagSlug($name);
        $key = mb_strtolower($name);
        $taken = [];
        foreach ($this->db->all("SELECT id, name, slug FROM tags WHERE slug = ? OR slug LIKE ? ESCAPE '!'", [$base, strtr($base, ['!' => '!!', '%' => '!%', '_' => '!_']) . '-%']) as $r) {
            if (mb_strtolower((string)$r['name']) === $key) {
                return (int)$r['id'];
            }
            $taken[(string)$r['slug']] = true;
        }
        $slug = $base;
        for ($n = 2; isset($taken[$slug]); $n++) {
            $slug = substr($base, 0, 54) . "-$n";
        }
        return $this->db->insert('tags', ['name' => $name, 'slug' => $slug]);
    }

    /**
     * Posts from rows, with their tags loaded in one query.
     * @return list<Post>
     */
    private function hydrate(array $rows): array
    {
        $posts = [];
        foreach ($rows as $row) {
            $post = Post::fromRow($row);
            $post->alternates = [Locales::DEFAULT => $post->slug];
            if (isset($row['tr_title'])) {
                $post = $post->translated(['locale' => $row['tr_locale'], 'title' => $row['tr_title'], 'slug' => $row['tr_slug'], 'body' => $row['tr_body'],
                    'excerpt' => $row['tr_excerpt'], 'seo_title' => $row['tr_seo_title'], 'seo_description' => $row['tr_seo_description']]);
            }
            $posts[] = $post;
        }
        if (!$posts) {
            return [];
        }
        $byId = [];
        foreach ($posts as $p) {
            $byId[$p->id] = $p;
        }
        try {
            $marks = implode(', ', array_fill(0, count($byId), '?'));
            foreach ($this->db->all("SELECT post_id, locale, slug FROM post_translations WHERE post_id IN ($marks) ORDER BY locale", array_keys($byId)) as $r) {
                if (Locales::valid($r['locale'])) {
                    $byId[(int)$r['post_id']]->alternates[(string)$r['locale']] = (string)$r['slug'];
                }
            }
        } catch (\PDOException) {
            // before migration 019: no translations
        }
        $marks = implode(', ', array_fill(0, count($byId), '?'));
        foreach ($this->db->all("SELECT pt.post_id, t.name, t.slug FROM post_tag pt JOIN tags t ON t.id = pt.tag_id
            WHERE pt.post_id IN ($marks) ORDER BY LOWER(t.name)", array_keys($byId)) as $r) {
            $byId[(int)$r['post_id']]->tags[] = ['name' => (string)$r['name'], 'slug' => (string)$r['slug']];
        }
        return $posts;
    }
}
