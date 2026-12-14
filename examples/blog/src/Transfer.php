<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;
use Phpn\I18n;

/**
 * Export and import of every post as a ZIP archive:
 *
 *   manifest.json        {"format": "phpn-blog", "version": 1, "exported_at": ..., "posts": [...], "images": [...]}
 *   posts/<slug>.md      front matter (one "key: value" a line, every value JSON, so it is YAML too) + the Markdown
 *   images/<name>        the uploaded files (covers, gallery images, images of the text) under their stored names
 *
 * The import is idempotent by slug: a post whose slug exists is updated, any other one created; an image already
 * stored under its name for the same post with the same bytes is used again, one whose name is taken by something
 * else is stored under a new name and the post's links follow. Everything is checked before anything is written: the
 * archive's size and entries (Zip::read(): safe names only, size limits, CRC), the manifest, each post's fields and
 * each image's bytes (Uploads::inspect()). Errors come back as a list (422) and nothing is imported.
 */
final class Transfer
{
    public const FORMAT = 'phpn-blog';
    public const VERSION = 1;
    /** the most posts and entries an archive may have */
    public const MAX_POSTS = 2000;
    public const MAX_ENTRIES = 10000;
    private const MAX_MANIFEST = 4 * 1048576;
    private const MAX_POST_FILE = 1048576;
    private const POST_FILE = '#^posts/([a-z0-9]+(?:-[a-z0-9]+)*)\.md$#';
    private const IMAGE_FILE = '#^images/([a-f0-9]{32}\.(?:jpg|png|webp|gif))$#';
    /** front matter keys, in the order they are written */
    private const KEYS = ['title', 'slug', 'status', 'published_at', 'publish_at', 'created_at', 'updated_at', 'author', 'tags', 'cover', 'gallery'];

    public function __construct(private Posts $posts, private Uploads $uploads, private int $maxBytes)
    {
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /** the archive of every post with its images */
    public function export(string $siteTitle): string
    {
        $byPost = [];
        foreach ($this->uploads->allForPosts() as $u) {
            $byPost[$u['post_id']][] = $u;
        }
        $files = [];
        $manifest = ['format' => self::FORMAT, 'version' => self::VERSION, 'exported_at' => Post::iso(Database::now()), 'site' => $siteTitle, 'posts' => [], 'images' => []];
        $images = [];
        foreach ($this->posts->everything() as $post) {
            $own = [];
            $gallery = [];
            foreach ($byPost[$post->id] ?? [] as $u) {
                $data = $this->uploads->data($u['name']);
                if ($data === null) {
                    continue; // the file is gone: nothing to export
                }
                $path = 'images/' . $u['name'];
                $images[$path] = $data;
                $own[] = $path;
                if ($u['gallery_position'] !== null) {
                    $gallery[] = ['file' => $path, 'alt' => $u['alt']];
                }
            }
            $file = "posts/{$post->slug}.md";
            $meta = [
                'title' => $post->title,
                'slug' => $post->slug,
                'status' => $post->status,
                'published_at' => $post->publishedAt,
                'publish_at' => $post->publishAt,
                'created_at' => $post->createdAt,
                'updated_at' => $post->updatedAt,
                'author' => $post->author,
                'tags' => array_column($post->tags, 'name'),
                'cover' => $post->cover !== null && in_array('images/' . $post->cover, $own, true) ? 'images/' . $post->cover : null,
                'gallery' => $gallery,
            ];
            $files[$file] = self::frontMatter($meta) . "\n" . $post->body . "\n";
            $manifest['posts'][] = ['file' => $file, 'slug' => $post->slug, 'title' => $post->title, 'status' => $post->status,
                'publish_at' => $post->publishAt, 'tags' => $meta['tags'], 'images' => $own];
        }
        foreach ($images as $path => $data) {
            $manifest['images'][] = ['file' => $path, 'bytes' => strlen($data), 'sha256' => hash('sha256', $data)];
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return Zip::build(['manifest.json' => $json . "\n"] + $files + $images);
    }

    /** "---", a "key: <JSON>" line for each field, "---" */
    public static function frontMatter(array $meta): string
    {
        $out = "---\n";
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $meta)) {
                $out .= $key . ': ' . json_encode($meta[$key], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            }
        }
        return $out . "---\n";
    }

    /**
     * Front matter and body of a post file. Values are JSON (as exported) or, written by hand, plain text
     * ("title: Hello"). Null when the file does not start with a front matter block.
     * @return array{array<string, mixed>, string}|null
     */
    public static function parsePost(string $text): ?array
    {
        $text = str_replace("\r\n", "\n", $text);
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        if (!preg_match('/\A---\n(.*?)\n---[ \t]*(?:\n|\z)(.*)\z/s', $text, $m)) {
            return null;
        }
        $meta = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (!preg_match('/^([a-z_]+):\s*(.*)$/', $line, $kv)) {
                return null;
            }
            $raw = trim($kv[2]);
            $value = json_decode($raw, true);
            if ($value === null && strtolower($raw) !== 'null') {
                $value = $raw === '' || $raw === '~' ? null : $raw; // plain YAML text
            }
            $meta[$kv[1]] = $value;
        }
        return [$meta, $m[2]];
    }

    /**
     * Checks an archive and imports it (see the class). $uploadMax: the largest image.
     * @return array{created: list<string>, updated: list<string>, images: int}
     * @throws HttpError 413 archive too large, 422 with `errors` (a list of messages) when anything is wrong
     */
    public function import(string $zip, ?int $userId): array
    {
        if (strlen($zip) > $this->maxBytes) {
            throw new HttpError(t('import.too_large', n: Uploads::megabytes($this->maxBytes)), 413);
        }
        $uploadMax = $this->uploads->maxBytes();
        try {
            $entries = Zip::read($zip, static fn (string $name): ?int => match (true) {
                $name === 'manifest.json' => self::MAX_MANIFEST,
                preg_match(self::POST_FILE, $name) === 1 => self::MAX_POST_FILE,
                preg_match(self::IMAGE_FILE, $name) === 1 => $uploadMax,
                default => null,
            }, self::MAX_ENTRIES, max($this->maxBytes * 4, 64 * 1048576));
        } catch (ZipError $e) {
            throw self::failed([I18n::get('import.zip_' . $e->reason, $e->params)]);
        }
        $posts = $this->check($entries);
        $result = ['created' => [], 'updated' => [], 'images' => 0];
        foreach ($posts as $data) {
            $existing = $this->posts->idBySlug($data['slug']);
            // the name each image will have: its own when it is free (or already this post's, with these bytes),
            // another one when it is taken; images imported before under another name are found by their bytes
            $have = [];
            foreach ($existing !== null ? $this->uploads->forPost($existing) : [] as $u) {
                $bytes = $this->uploads->data($u['name']);
                if ($bytes !== null) {
                    $have[sha1($bytes)] ??= $u['name'];
                }
            }
            $names = [];
            $store = [];
            foreach ($data['images'] as $path) {
                $want = substr($path, 7);
                $sha = sha1($entries[$path]);
                $owner = $this->uploads->owner($want);
                if ($existing !== null && $owner !== null && $owner['post_id'] === $existing && $owner['sha1'] === $sha) {
                    $names[$path] = $want; // imported before: the same file
                } elseif (isset($have[$sha])) {
                    $names[$path] = $have[$sha];
                } else {
                    $names[$path] = $owner === null && !in_array($want, $names, true) ? $want : bin2hex(random_bytes(16)) . '.' . pathinfo($want, PATHINFO_EXTENSION);
                    $store[$path] = true;
                }
            }
            // the text's links follow the names
            $body = $data['body'];
            foreach ($names as $path => $name) {
                if ($name !== substr($path, 7)) {
                    $body = str_replace('/uploads/' . substr($path, 7), "/uploads/$name", $body);
                }
            }
            [$post, $created] = $this->posts->import(['body' => $body] + $data, $userId);
            foreach (array_keys($store) as $path) {
                $u = $this->uploads->store(['name' => substr($path, 7), 'type' => '', 'data' => $entries[$path]], $post->id, $userId, $names[$path]);
                if ($u['name'] !== $names[$path]) {
                    // the name was taken meanwhile: follow the one it got
                    $post = $this->posts->import(['body' => str_replace("/uploads/{$names[$path]}", "/uploads/{$u['name']}", $post->body)] + $data, $userId)[0];
                    $names[$path] = $u['name'];
                }
                $result['images']++;
            }
            $cover = $data['cover'] !== null ? $names[$data['cover']] : null;
            if ($cover !== $post->cover) {
                $this->posts->setCover($post, $cover);
            }
            $this->uploads->setGallery($post->id, array_map(static fn (array $g): array => ['name' => $names[$g['file']], 'alt' => $g['alt']], $data['gallery']));
            $result[$created ? 'created' : 'updated'][] = $post->slug;
        }
        return $result;
    }

    /**
     * Every post of the archive, checked: [title, slug, body, tags, status, publish_at, published_at, created_at,
     * cover, gallery, images].
     * @param array<string, string> $entries
     * @return list<array<string, mixed>>
     */
    private function check(array $entries): array
    {
        $errors = [];
        $manifest = isset($entries['manifest.json']) ? json_decode($entries['manifest.json'], true) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || !is_array($manifest['posts'] ?? null)) {
            throw self::failed([t('import.no_manifest')]);
        }
        if (($manifest['version'] ?? null) !== self::VERSION) {
            throw self::failed([t('import.version', version: is_scalar($manifest['version'] ?? null) ? (string)$manifest['version'] : '?')]);
        }
        if (count($manifest['posts']) > self::MAX_POSTS) {
            throw self::failed([t('import.too_many', n: self::MAX_POSTS)]);
        }
        $posts = [];
        $slugs = [];
        foreach ($manifest['posts'] as $i => $item) {
            $file = is_array($item) && is_string($item['file'] ?? null) ? $item['file'] : '';
            $label = $file !== '' ? $file : '#' . ($i + 1);
            if (!preg_match(self::POST_FILE, $file, $fm) || !isset($entries[$file])) {
                $errors[] = t('import.missing_post', file: $label);
                continue;
            }
            $parsed = self::parsePost($entries[$file]);
            if ($parsed === null) {
                $errors[] = t('import.front_matter', file: $file);
                continue;
            }
            [$meta, $body] = $parsed;
            $fail = function (string $key, array $params = []) use (&$errors, $file): void {
                $errors[] = $file . ': ' . I18n::get("import.$key", $params);
            };
            $data = ['images' => []];
            $data['title'] = is_string($meta['title'] ?? null) ? trim($meta['title']) : '';
            if ($data['title'] === '' || mb_strlen($data['title']) > 200) {
                $fail('bad_title');
            }
            $data['slug'] = $fm[1];
            if (isset($meta['slug']) && $meta['slug'] !== $fm[1]) {
                $fail('bad_slug', ['slug' => is_scalar($meta['slug']) ? (string)$meta['slug'] : '?']);
            } elseif (strlen($fm[1]) > 220) {
                $fail('bad_slug', ['slug' => $fm[1]]);
            } elseif (isset($slugs[$fm[1]])) {
                $fail('duplicate', ['slug' => $fm[1]]);
            }
            $slugs[$fm[1]] = true;
            $data['body'] = trim($body);
            if ($data['body'] === '' || mb_strlen($data['body']) > 100000 || !mb_check_encoding($data['body'], 'UTF-8')) {
                $fail('bad_body');
            }
            $status = $meta['status'] ?? Posts::DRAFT;
            $data['status'] = is_string($status) && in_array($status, Posts::STATUSES, true) ? $status : Posts::DRAFT;
            if ($data['status'] !== $status) {
                $fail('bad_status', ['status' => is_scalar($status) ? (string)$status : '?']);
            }
            foreach (['publish_at', 'published_at', 'created_at'] as $key) {
                $value = $meta[$key] ?? null;
                $data[$key] = $value === null ? null : Posts::time($value);
                if ($value !== null && $data[$key] === null) {
                    $fail('bad_time', ['field' => $key]);
                }
            }
            if ($data['status'] === Posts::SCHEDULED && $data['publish_at'] === null) {
                $fail('no_publish_at');
            }
            $tags = $meta['tags'] ?? [];
            if (is_string($tags)) {
                $tags = explode(',', $tags);
            }
            if (!is_array($tags) || count($tags) > 50 || array_filter($tags, static fn (mixed $t): bool => !is_string($t)) !== []) {
                $fail('bad_tags');
                $tags = [];
            }
            $data['tags'] = Posts::tagList($tags);
            $image = function (mixed $path) use ($entries, $fail, &$data): ?string {
                if (!is_string($path) || !preg_match(self::IMAGE_FILE, $path) || !isset($entries[$path])) {
                    $fail('missing_image', ['image' => is_string($path) ? mb_substr($path, 0, 120) : '?']);
                    return null;
                }
                if (!in_array($path, $data['images'], true)) {
                    $info = Uploads::inspect($entries[$path]);
                    if ($info === null || Uploads::TYPES[$info['type']][1] !== pathinfo($path, PATHINFO_EXTENSION)) {
                        $fail('bad_image', ['image' => $path]);
                        return null;
                    }
                    $data['images'][] = $path;
                }
                return $path;
            };
            $data['cover'] = ($meta['cover'] ?? null) !== null ? $image($meta['cover']) : null;
            $data['gallery'] = [];
            $gallery = $meta['gallery'] ?? [];
            if (!is_array($gallery) || count($gallery) > Uploads::GALLERY_MAX) {
                $fail('bad_gallery', ['n' => Uploads::GALLERY_MAX]);
                $gallery = [];
            }
            foreach ($gallery as $g) {
                $path = $image(is_array($g) ? ($g['file'] ?? null) : $g);
                if ($path !== null && !in_array($path, array_column($data['gallery'], 'file'), true)) {
                    $data['gallery'][] = ['file' => $path, 'alt' => is_array($g) && is_string($g['alt'] ?? null) ? $g['alt'] : ''];
                }
            }
            // images the text links to, and the others the manifest lists for the post
            preg_match_all('#/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))#', $data['body'], $m);
            foreach (array_unique($m[1]) as $name) {
                if (isset($entries["images/$name"])) {
                    $image("images/$name");
                }
            }
            foreach (is_array($item['images'] ?? null) ? $item['images'] : [] as $path) {
                $image($path);
            }
            $posts[] = $data;
        }
        if ($errors) {
            throw self::failed($errors);
        }
        return $posts;
    }

    /** @param list<string> $errors */
    private static function failed(array $errors): HttpError
    {
        $shown = array_slice($errors, 0, 20);
        if (count($errors) > 20) {
            $shown[] = t('import.more_errors', n: count($errors) - 20);
        }
        $e = new HttpError(t('import.failed'), 422);
        $e->data = ['errors' => $shown];
        return $e;
    }
}
