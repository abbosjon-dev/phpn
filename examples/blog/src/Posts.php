<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/** Posts and their tags: queries, pagination, search and changes. */
final class Posts
{
    public const RULES = ['title' => 'required|max:200', 'slug' => 'max:220|slug', 'body' => 'required|max:100000', 'tags' => 'max:300'];

    /** the columns of a post: the author's name, the approved and the pending comments */
    private const COLUMNS = "SELECT p.*, u.name AS author, u.slug AS author_slug,
        (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'approved') AS comment_count,
        (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id AND c.status = 'pending') AS pending_count";

    private const SELECT = self::COLUMNS . ' FROM posts p LEFT JOIN users u ON u.id = p.user_id';

    public function __construct(private Database $db)
    {
    }

    /**
     * One page of posts, newest first.
     * @return Page<Post>
     */
    public function paginate(int $page, int $perPage, ?string $tag = null, bool $drafts = false, ?int $author = null): Page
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
        $total = (int)$this->db->value("SELECT COUNT(*) FROM posts p$cond", $params);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all(self::SELECT . "$cond ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT ? OFFSET ?",
            [...$params, $perPage, ($page - 1) * $perPage]);
        return new Page($this->hydrate($rows), $page, $perPage, $total);
    }

    /**
     * Published posts matching a query: SQLite FTS5 (ranked, prefix match on every word) when the index exists,
     * otherwise LIKE (ILIKE on PostgreSQL) on title and body.
     * @return Page<Post>
     */
    public function search(string $query, int $page, int $perPage): Page
    {
        $words = Search::words($query);
        if (!$words) {
            return new Page([], 1, $perPage, 0);
        }
        if ($this->db->fullText()) {
            // each word quoted (no FTS syntax from the visitor) and prefix-matched: "nativ"* finds "native"
            $match = implode(' ', array_map(static fn (string $w): string => '"' . str_replace('"', '""', $w) . '"*', $words));
            $from = ' FROM posts_fts f JOIN posts p ON p.id = f.rowid WHERE posts_fts MATCH ? AND p.published = 1';
            $total = (int)$this->db->value("SELECT COUNT(*)$from", [$match]);
            $page = Page::clamp($page, $total, $perPage);
            $rows = $this->db->all(self::COLUMNS
                . str_replace(' WHERE', ' LEFT JOIN users u ON u.id = p.user_id WHERE', $from)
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

    /** @return list<Post> the newest published posts (RSS) */
    public function latest(int $limit): array
    {
        return $this->hydrate($this->db->all(self::SELECT . ' WHERE p.published = 1 ORDER BY p.published_at DESC, p.id DESC LIMIT ?', [$limit]));
    }

    public function findBySlug(string $slug, bool $drafts = false): ?Post
    {
        $row = $this->db->one(self::SELECT . ' WHERE p.slug = ?' . ($drafts ? '' : ' AND p.published = 1'), [$slug]);
        return $row === null ? null : $this->hydrate([$row])[0];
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
     * Every published post for the sitemap: slug and last change, oldest first.
     * @return list<array{slug: string, lastmod: string}>
     */
    public function sitemapEntries(): array
    {
        return array_map(static fn (array $r): array => ['slug' => (string)$r['slug'], 'lastmod' => max((string)$r['updated_at'], (string)$r['published_at'])],
            $this->db->all('SELECT slug, updated_at, published_at FROM posts WHERE published = 1 ORDER BY published_at, id'));
    }

    public function find(int $id): ?Post
    {
        $row = $this->db->one(self::SELECT . ' WHERE p.id = ?', [$id]);
        return $row === null ? null : $this->hydrate([$row])[0];
    }

    /** @return list<array{name: string, slug: string, count: int}> tags of published posts, most used first */
    public function tagCloud(int $limit = 20): array
    {
        $rows = $this->db->all('SELECT t.name, t.slug, COUNT(*) AS n FROM tags t JOIN post_tag pt ON pt.tag_id = t.id
            JOIN posts p ON p.id = pt.post_id AND p.published = 1 GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT ?', [$limit]);
        return array_map(static fn (array $r): array => ['name' => (string)$r['name'], 'slug' => (string)$r['slug'], 'count' => (int)$r['n']], $rows);
    }

    /**
     * Every tag that has published posts, by name, with the number of posts and the newest change of one of them
     * (the tag index, the sitemap).
     * @return list<array{name: string, slug: string, count: int, lastmod: string}>
     */
    public function tagIndex(): array
    {
        $rows = $this->db->all('SELECT t.name, t.slug, COUNT(*) AS n, MAX(CASE WHEN p.updated_at > p.published_at THEN p.updated_at ELSE p.published_at END) AS newest
            FROM tags t JOIN post_tag pt ON pt.tag_id = t.id JOIN posts p ON p.id = pt.post_id AND p.published = 1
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
                'published' => $data['published'] ? 1 : 0,
                'published_at' => $data['published'] ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->syncTags($id, $data['tags']);
            $db->run('DELETE FROM post_slugs WHERE slug = ?', [$data['slug']]); // a live post wins over an old address
            return $id;
        });
        return $this->find($id);
    }

    /** validates and changes a post; fields missing from $input keep their value */
    public function update(Post $post, array $input): Post
    {
        $input += ['title' => $post->title, 'slug' => $post->slug, 'body' => $post->body, 'tags' => $post->tagNames(), 'published' => $post->published];
        $data = $this->validated($input, $post->id);
        $this->db->transaction(function (Database $db) use ($post, $data): void {
            $db->update('posts', $post->id, [
                'title' => $data['title'],
                'slug' => $data['slug'],
                'body' => $data['body'],
                'published' => $data['published'] ? 1 : 0,
                // first publication sets the date; unpublishing keeps it for when the post comes back
                'published_at' => $post->publishedAt ?? ($data['published'] ? Database::now() : null),
                'updated_at' => Database::now(),
            ]);
            $this->syncTags($post->id, $data['tags']);
            if ($data['slug'] !== $post->slug) {
                // the old address keeps working: /posts/<old> -> 301 -> /posts/<new>
                $db->run('DELETE FROM post_slugs WHERE slug IN (?, ?)', [$post->slug, $data['slug']]);
                $db->run('INSERT INTO post_slugs (slug, post_id, created_at) VALUES (?, ?, ?)', [$post->slug, $post->id, Database::now()]);
            }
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
            $db->run('DELETE FROM posts WHERE id = ?', [$post->id]);
            $db->run('DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM post_tag)');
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

    /** @return array{title: string, slug: string, body: string, tags: list<string>, published: bool} */
    private function validated(array $input, ?int $id): array
    {
        $tags = $input['tags'] ?? '';
        $tagText = is_array($tags) ? implode(', ', array_map('strval', $tags)) : (string)$tags;
        $fields = [
            'title' => trim((string)($input['title'] ?? '')),
            'slug' => trim((string)($input['slug'] ?? '')),
            'body' => trim(str_replace("\r\n", "\n", (string)($input['body'] ?? ''))),
            'tags' => $tagText,
        ];
        $errors = Validator::check($fields, self::RULES);
        if ($fields['slug'] === '' && !isset($errors['title'])) {
            $fields['slug'] = $this->uniqueSlug(self::slugify($fields['title']), $id);
        } elseif (!isset($errors['slug']) && $this->db->value('SELECT id FROM posts WHERE slug = ? AND id <> ?', [$fields['slug'], $id ?? 0]) !== null) {
            $errors['slug'] = t('validation.taken', field: t('field.slug'));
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
        $published = $input['published'] ?? false;
        return [
            'title' => $fields['title'],
            'slug' => $fields['slug'],
            'body' => $fields['body'],
            'tags' => array_values($names),
            'published' => $published === true || in_array($published, ['1', 'on', 'true', 1], true),
        ];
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
        $posts = array_map(Post::fromRow(...), $rows);
        if (!$posts) {
            return [];
        }
        $byId = [];
        foreach ($posts as $p) {
            $byId[$p->id] = $p;
        }
        $marks = implode(', ', array_fill(0, count($byId), '?'));
        foreach ($this->db->all("SELECT pt.post_id, t.name, t.slug FROM post_tag pt JOIN tags t ON t.id = pt.tag_id
            WHERE pt.post_id IN ($marks) ORDER BY LOWER(t.name)", array_keys($byId)) as $r) {
            $byId[(int)$r['post_id']]->tags[] = ['name' => (string)$r['name'], 'slug' => (string)$r['slug']];
        }
        return $posts;
    }
}
