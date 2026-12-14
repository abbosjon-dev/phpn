<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\HttpError;

/**
 * Images uploaded from the editor. The type is decided by the file's first bytes (JPEG, PNG, WebP or GIF), never by
 * its name or the browser's Content-Type, so SVG, HTML and anything else is refused. Each file is stored under a
 * random name (32 hex digits + the extension of the detected type) in the uploads directory (UPLOAD_DIR), recorded
 * in the `uploads` table, and served from /uploads/<name>. Uploads belong to a post and go when it is deleted.
 *
 * JPEG and PNG images wider than a thumbnail width (VARIANT_WIDTHS) also get resized copies, <name>-400.jpg and
 * <name>-1200.jpg, made with the GD functions (phpn's built-in image module; PHP's ext/gd works the same): turned
 * upright from the EXIF Orientation, scaled with area averaging, re-encoded without any metadata (no EXIF, no GPS).
 * Posts show them through srcset (responsive()). GIF (animations) and WebP are kept as uploaded.
 */
final class Uploads
{
    /** detected type => [MIME type, file extension] */
    public const TYPES = [
        'jpeg' => ['image/jpeg', 'jpg'],
        'png' => ['image/png', 'png'],
        'webp' => ['image/webp', 'webp'],
        'gif' => ['image/gif', 'gif'],
    ];
    /** the largest width or height accepted */
    public const MAX_DIMENSION = 12000;
    /** a stored file name; the only names /uploads/ answers for (with a -<width> suffix: a resized copy) */
    public const NAME_PATTERN = '/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/';
    public const VARIANT_PATTERN = '/^([a-f0-9]{32})(?:-(\d{2,4}))?\.(jpg|png|webp|gif)$/';
    /** the widths of the resized copies (only those narrower than the image) */
    public const VARIANT_WIDTHS = [400, 1200];
    /** larger images are not decoded for resizing (4 bytes a pixel in memory) */
    public const MAX_RESIZE_PIXELS = 40_000_000;
    /** JPEG quality of the copies */
    public const JPEG_QUALITY = 82;
    /** the square copies of an avatar (author profiles); the uploaded file itself is not kept */
    public const AVATAR_SIZES = [64, 256];

    public function __construct(private Database $db, private string $dir, private int $maxBytes)
    {
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * Validates and stores an uploaded file. $preferredName (an import keeping the names its posts link to) is used
     * when it is a stored-name pattern with the extension of the detected type and no upload has it yet.
     * @param array{name: string, type: string, data: string} $file
     * @return array{id: int, name: string, original: string, mime: string, size: int, width: int, height: int}
     * @throws HttpError 413 too large, 422 not an accepted image
     */
    public function store(array $file, ?int $postId, ?int $userId, ?string $preferredName = null): array
    {
        $data = $file['data'];
        $size = strlen($data);
        if ($size === 0) {
            throw new HttpError(t('upload.empty'), 422);
        }
        if ($size > $this->maxBytes) {
            throw new HttpError(t('upload.too_large', n: self::megabytes($this->maxBytes)), 413);
        }
        $info = self::inspect($data) ?? throw new HttpError(t('upload.bad_type'), 422);
        [$mime, $ext] = self::TYPES[$info['type']];
        $name = $preferredName !== null && preg_match(self::NAME_PATTERN, $preferredName) && str_ends_with($preferredName, ".$ext")
            && $this->db->value('SELECT 1 FROM uploads WHERE name = ?', [$preferredName]) === null && !is_file($this->path($preferredName))
            ? $preferredName : bin2hex(random_bytes(16)) . '.' . $ext;
        $this->ensureDir();
        // written under a temporary name, then renamed: a half-written file is never served
        $tmp = $this->dir . '/.' . $name . '.part';
        if (file_put_contents($tmp, $data) !== $size || !rename($tmp, $this->path($name))) {
            @unlink($tmp);
            throw new \RuntimeException("cannot write to the uploads directory {$this->dir}");
        }
        @chmod($this->path($name), 0644);
        $original = self::displayName($file['name'], $ext);
        [$width, $height, $variants] = $this->makeVariants($data, $name, $info); // after the file is written: EXIF is read from it
        $row = ['post_id' => $postId, 'user_id' => $userId, 'name' => $name, 'original' => $original, 'mime' => $mime, 'size' => $size,
            'width' => $width, 'height' => $height, 'variants' => implode(',', $variants), 'created_at' => Database::now()];
        try {
            $id = $this->db->insert('uploads', $row);
        } catch (\Throwable $e) {
            $this->unlinkAll($name, implode(',', $variants));
            throw $e;
        }
        return ['id' => $id, 'name' => $name, 'original' => $original, 'mime' => $mime, 'size' => $size, 'width' => $width, 'height' => $height,
            'variants' => array_map(fn (int $w): string => self::variantName($name, $w), $variants)];
    }

    /**
     * Validates an avatar and stores its square copies (AVATAR_SIZES): cut from the middle of the image, upright
     * from the EXIF Orientation, without metadata; PNG stays PNG (transparency), everything else becomes JPEG. The
     * uploaded file is not kept (it may carry GPS data). Returns the name to keep in users.avatar; /uploads/ serves
     * <name>-64.<ext> and <name>-256.<ext>.
     * @param array{name: string, type: string, data: string} $file
     * @throws HttpError 413 too large, 422 not an image that can be decoded
     */
    public function storeAvatar(array $file, int $userId): string
    {
        $data = $file['data'];
        if ($data === '') {
            throw new HttpError(t('upload.empty'), 422);
        }
        if (strlen($data) > $this->maxBytes) {
            throw new HttpError(t('upload.too_large', n: self::megabytes($this->maxBytes)), 413);
        }
        $info = self::inspect($data) ?? throw new HttpError(t('upload.bad_type'), 422);
        $img = $info['width'] * $info['height'] <= self::MAX_RESIZE_PIXELS && function_exists('imagecreatefromstring') ? @imagecreatefromstring($data) : false;
        if ($img === false) {
            throw new HttpError(t('upload.bad_type'), 422);
        }
        $ext = $info['type'] === 'png' ? 'png' : 'jpg';
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $this->ensureDir();
        if ($info['type'] === 'jpeg') {
            $tmp = $this->dir . '/.' . $name . '.exif.part'; // exif_read_data() reads a file
            file_put_contents($tmp, $data);
            $img = self::upright($img, self::orientation($tmp));
            @unlink($tmp);
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $side = min($w, $h);
        $sizes = [];
        foreach (self::AVATAR_SIZES as $size) {
            $square = imagecreatetruecolor($size, $size);
            if ($ext === 'png') {
                imagealphablending($square, false);
                imagesavealpha($square, true);
                imagefilledrectangle($square, 0, 0, $size - 1, $size - 1, imagecolorallocatealpha($square, 0, 0, 0, 127));
            } else {
                imagefilledrectangle($square, 0, 0, $size - 1, $size - 1, imagecolorallocate($square, 255, 255, 255));
            }
            imagecopyresampled($square, $img, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $size, $size, $side, $side);
            $target = $this->path(self::variantName($name, $size));
            $tmp = $this->dir . '/.' . self::variantName($name, $size) . '.part';
            $ok = $ext === 'png' ? imagepng($square, $tmp, 9) : imagejpeg($square, $tmp, self::JPEG_QUALITY);
            if (!$ok || !rename($tmp, $target)) {
                @unlink($tmp);
                $this->unlinkAll($name, implode(',', $sizes));
                throw new \RuntimeException("cannot write to the uploads directory {$this->dir}");
            }
            @chmod($target, 0644);
            $sizes[] = $size;
        }
        $variants = implode(',', $sizes);
        $this->db->insert('uploads', ['post_id' => null, 'user_id' => $userId, 'name' => $name, 'original' => 'avatar', 'mime' => $ext === 'png' ? 'image/png' : 'image/jpeg',
            'size' => (int)filesize($this->path(self::variantName($name, max($sizes)))), 'width' => $side, 'height' => $side, 'variants' => $variants,
            'created_at' => Database::now()]);
        return $name;
    }

    /** removes an avatar stored by storeAvatar(): the row and its copies */
    public function deleteAvatar(string $name): void
    {
        $row = $this->db->one("SELECT name, variants FROM uploads WHERE name = ? AND original = 'avatar' AND post_id IS NULL", [$name]);
        if ($row === null) {
            return;
        }
        $this->db->run('DELETE FROM uploads WHERE name = ?', [$name]);
        $this->unlinkAll((string)$row['name'], (string)$row['variants']);
    }

    /**
     * The first uploaded image of post HTML, as its largest resized copy (or the file itself) with its size: the
     * picture for link previews (og:image).
     * @return array{url: string, width: int, height: int}|null
     */
    public function firstImage(string $html): ?array
    {
        if (!preg_match('#<img src="/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))"#', $html, $m)) {
            return null;
        }
        $row = $this->db->one('SELECT name, width, height, variants FROM uploads WHERE name = ?', [$m[1]]);
        if ($row === null) {
            return null;
        }
        $variants = array_map('intval', array_filter(explode(',', (string)$row['variants'])));
        $w = (int)$row['width'];
        $h = (int)$row['height'];
        if ($variants === []) {
            return ['url' => '/uploads/' . $m[1], 'width' => $w, 'height' => $h];
        }
        $vw = max($variants);
        return ['url' => '/uploads/' . self::variantName($m[1], $vw), 'width' => $vw, 'height' => max(1, (int)round($h * $vw / max(1, $w)))];
    }

    /**
     * The resized copies of a JPEG or PNG: upright (EXIF Orientation), scaled to each of VARIANT_WIDTHS narrower than
     * the image, written without metadata. Returns the upright width and height and the widths made.
     * @param array{type: string, width: int, height: int} $info
     * @return array{int, int, list<int>}
     */
    private function makeVariants(string $data, string $name, array $info): array
    {
        $none = [$info['width'], $info['height'], []];
        if (!in_array($info['type'], ['jpeg', 'png'], true) || $info['width'] * $info['height'] > self::MAX_RESIZE_PIXELS
            || !function_exists('imagecreatefromstring')) {
            return $none;
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            return $none; // headers fine, image data broken: served as uploaded
        }
        $img = self::upright($img, $info['type'] === 'jpeg' ? self::orientation($this->path($name)) : 1);
        $w = imagesx($img);
        $h = imagesy($img);
        $made = [];
        foreach (self::VARIANT_WIDTHS as $vw) {
            if ($vw >= $w) {
                continue;
            }
            $copy = imagescale($img, $vw, max(1, (int)round($h * $vw / $w)));
            $tmp = $this->dir . '/.' . self::variantName($name, $vw) . '.part';
            if ($info['type'] === 'png') {
                imagealphablending($copy, false);
                imagesavealpha($copy, true);
                $ok = imagepng($copy, $tmp, 9);
            } else {
                $ok = imagejpeg($copy, $tmp, self::JPEG_QUALITY);
            }
            if (!$ok || !rename($tmp, $this->path(self::variantName($name, $vw)))) {
                @unlink($tmp);
                continue;
            }
            @chmod($this->path(self::variantName($name, $vw)), 0644);
            $made[] = $vw;
        }
        return [$w, $h, $made];
    }

    /** the EXIF Orientation (1-8) of a JPEG file; 1 when it has none */
    public static function orientation(string $path): int
    {
        $exif = @exif_read_data($path);
        $o = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    /** an image turned as EXIF Orientation $o says (2, 4, 5, 7 are mirrored; 5-8 swap width and height) */
    public static function upright(\GdImage $img, int $o): \GdImage
    {
        if (in_array($o, [2, 4, 5, 7], true)) {
            imageflip($img, $o === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        return match ($o) {
            3 => imagerotate($img, 180, 0),
            6, 7 => imagerotate($img, -90, 0), // clockwise
            5, 8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }

    public static function variantName(string $name, int $width): string
    {
        return substr($name, 0, 32) . "-$width." . pathinfo($name, PATHINFO_EXTENSION);
    }

    /**
     * Adds srcset, sizes, width and height to the <img> tags of rendered post HTML that show uploads with resized
     * copies: the browser picks the smallest copy that is sharp enough, and the page does not jump while it loads.
     */
    public function responsive(string $html): string
    {
        if (!preg_match_all('#<img src="/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))"#', $html, $m)) {
            return $html;
        }
        $names = array_values(array_unique($m[1]));
        $rows = [];
        foreach ($this->db->all('SELECT name, width, height, variants FROM uploads WHERE name IN (' . implode(',', array_fill(0, count($names), '?')) . ')', $names) as $r) {
            $rows[(string)$r['name']] = $r;
        }
        return (string)preg_replace_callback('#<img src="/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))"#', function (array $mm) use ($rows): string {
            $row = $rows[$mm[1]] ?? null;
            if ($row === null) {
                return $mm[0];
            }
            $w = (int)$row['width'];
            $h = (int)$row['height'];
            $variants = array_map('intval', array_filter(explode(',', (string)($row['variants'] ?? ''))));
            if ($variants === []) {
                return $mm[0] . " width=\"$w\" height=\"$h\"";
            }
            $set = array_map(fn (int $vw): string => '/uploads/' . self::variantName($mm[1], $vw) . " {$vw}w", $variants);
            if (max($variants) < 1200) {
                $set[] = "/uploads/{$mm[1]} {$w}w"; // no large copy: the original is the sharpest
            }
            $src = '/uploads/' . self::variantName($mm[1], max($variants));
            return "<img src=\"$src\" srcset=\"" . implode(', ', $set) . "\" sizes=\"(max-width: 760px) calc(100vw - 40px), 720px\" width=\"$w\" height=\"$h\"";
        }, $html);
    }

    /**
     * A stored upload or one of its resized copies (<name>-<width>.<ext>) by its file name
     * @return array{name: string, mime: string, size: int, path: string}|null
     */
    public function find(string $name): ?array
    {
        if (!preg_match(self::VARIANT_PATTERN, $name, $m)) {
            return null;
        }
        $base = "$m[1].$m[3]";
        $row = $this->db->one('SELECT name, mime, size, variants FROM uploads WHERE name = ?', [$base]);
        if ($row === null || (($m[2] ?? '') !== '' && !in_array($m[2], explode(',', (string)$row['variants']), true)) || !is_file($this->path($name))) {
            return null;
        }
        return ['name' => $name, 'mime' => (string)$row['mime'], 'size' => (int)filesize($this->path($name)), 'path' => $this->path($name)];
    }

    /**
     * A post's images, oldest first; `gallery`: whether it is in the post's gallery.
     * @return list<array{id: int, name: string, original: string, width: int, height: int, size: int, thumb: string, gallery: bool}>
     */
    public function forPost(int $postId): array
    {
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'original' => (string)$r['original'],
            'width' => (int)$r['width'], 'height' => (int)$r['height'], 'size' => (int)$r['size'],
            // the smallest copy for the editor's list
            'thumb' => self::thumb((string)$r['name'], (string)$r['variants']), 'gallery' => $r['gallery_position'] !== null],
            $this->db->all('SELECT id, name, original, width, height, size, variants, gallery_position FROM uploads WHERE post_id = ? ORDER BY id', [$postId]));
    }

    /** the smallest resized copy of an upload, or the file itself */
    private static function thumb(string $name, string $variants): string
    {
        return $variants !== '' ? self::variantName($name, (int)explode(',', $variants)[0]) : $name;
    }

    // ---- the gallery: uploads of a post with a gallery_position (migration 017), shown under the post

    /** the most images in a post's gallery */
    public const GALLERY_MAX = 60;
    /** the most images sent in one gallery upload */
    public const GALLERY_BATCH = 10;
    /** the longest alt text */
    public const ALT_MAX = 300;

    /**
     * A post's gallery in its order.
     * @return list<array{id: int, name: string, alt: string, width: int, height: int, size: int, thumb: string, src: string, srcset: string, full: string}>
     *   src: the copy for the grid; full: the largest copy (or the file itself) for the lightbox
     */
    public function gallery(int $postId): array
    {
        $rows = $this->db->all('SELECT id, name, alt, width, height, size, variants FROM uploads WHERE post_id = ? AND gallery_position IS NOT NULL
            ORDER BY gallery_position, id', [$postId]);
        return array_map(static function (array $r): array {
            $name = (string)$r['name'];
            $w = (int)$r['width'];
            $variants = array_map('intval', array_filter(explode(',', (string)$r['variants'])));
            $set = array_map(static fn (int $vw): string => '/uploads/' . self::variantName($name, $vw) . " {$vw}w", $variants);
            if ($variants === [] || max($variants) < 1200) {
                $set[] = "/uploads/$name {$w}w"; // no large copy: the original is the sharpest
            }
            return ['id' => (int)$r['id'], 'name' => $name, 'alt' => (string)$r['alt'], 'width' => $w, 'height' => (int)$r['height'],
                'size' => (int)$r['size'], 'thumb' => self::thumb($name, (string)$r['variants']),
                'src' => '/uploads/' . ($variants !== [] ? self::variantName($name, min($variants)) : $name),
                'srcset' => implode(', ', $set),
                'full' => '/uploads/' . ($variants !== [] && max($variants) >= 1200 ? self::variantName($name, max($variants)) : $name)];
        }, $rows);
    }

    /** puts a stored upload into a post's gallery, at the end */
    public function addToGallery(int $postId, string $name, string $alt): void
    {
        $next = (int)$this->db->value('SELECT COALESCE(MAX(gallery_position), 0) FROM uploads WHERE post_id = ?', [$postId]) + 1;
        $this->db->run('UPDATE uploads SET post_id = ?, gallery_position = ?, alt = ? WHERE name = ?', [$postId, $next, self::cleanAlt($alt), $name]);
    }

    public function galleryCount(int $postId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM uploads WHERE post_id = ? AND gallery_position IS NOT NULL', [$postId]);
    }

    /**
     * Saves the gallery editor: alt texts (id => text), the order (id => position; ties keep the current order) and
     * the images to remove (their files too). Ids of other posts' images are ignored.
     * @param array<mixed> $alts
     * @param array<mixed> $positions
     * @param array<mixed> $remove
     * @return int how many images were removed
     */
    public function saveGallery(int $postId, array $alts, array $positions, array $remove): int
    {
        $items = $this->db->all('SELECT id, name, gallery_position FROM uploads WHERE post_id = ? AND gallery_position IS NOT NULL ORDER BY gallery_position, id', [$postId]);
        $removeIds = array_map('intval', array_filter(array_values($remove), static fn (mixed $v): bool => is_string($v) && ctype_digit($v)));
        $removed = 0;
        $keep = [];
        foreach ($items as $i => $row) {
            $id = (int)$row['id'];
            if (in_array($id, $removeIds, true)) {
                $this->delete((string)$row['name']);
                $removed++;
                continue;
            }
            $pos = $positions[$id] ?? $positions[(string)$id] ?? null;
            $keep[] = ['id' => $id, 'order' => is_string($pos) && is_numeric($pos) ? (float)$pos : (float)($i + 1), 'i' => $i,
                'alt' => is_string($alts[$id] ?? $alts[(string)$id] ?? null) ? self::cleanAlt((string)($alts[$id] ?? $alts[(string)$id])) : null];
        }
        usort($keep, static fn (array $a, array $b): int => [$a['order'], $a['i']] <=> [$b['order'], $b['i']]);
        $this->db->transaction(function (Database $db) use ($keep): void {
            foreach ($keep as $n => $item) {
                if ($item['alt'] !== null) {
                    $db->run('UPDATE uploads SET gallery_position = ?, alt = ? WHERE id = ?', [$n + 1, $item['alt'], $item['id']]);
                } else {
                    $db->run('UPDATE uploads SET gallery_position = ? WHERE id = ?', [$n + 1, $item['id']]);
                }
            }
        });
        return $removed;
    }

    /**
     * Sets a post's gallery to these uploads in this order (an import): the others leave the gallery (they stay
     * uploads of the post).
     * @param list<array{name: string, alt: string}> $items
     */
    public function setGallery(int $postId, array $items): void
    {
        $this->db->transaction(function (Database $db) use ($postId, $items): void {
            $db->run('UPDATE uploads SET gallery_position = NULL WHERE post_id = ?', [$postId]);
            foreach ($items as $n => $item) {
                $db->run('UPDATE uploads SET gallery_position = ?, alt = ? WHERE post_id = ? AND name = ?', [$n + 1, self::cleanAlt($item['alt']), $postId, $item['name']]);
            }
        });
    }

    /** an alt text: one line, no control characters, at most ALT_MAX characters */
    public static function cleanAlt(string $alt): string
    {
        $alt = mb_check_encoding($alt, 'UTF-8') ? $alt : mb_convert_encoding($alt, 'UTF-8', 'UTF-8');
        $alt = trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $alt));
        return mb_substr($alt, 0, self::ALT_MAX);
    }

    /**
     * Every upload of every post, for an export: the file's bytes are read by data().
     * @return list<array{post_id: int, name: string, original: string, alt: string, gallery_position: ?int}>
     */
    public function allForPosts(): array
    {
        return array_map(static fn (array $r): array => ['post_id' => (int)$r['post_id'], 'name' => (string)$r['name'], 'original' => (string)$r['original'],
            'alt' => (string)$r['alt'], 'gallery_position' => $r['gallery_position'] !== null ? (int)$r['gallery_position'] : null],
            $this->db->all('SELECT post_id, name, original, alt, gallery_position FROM uploads WHERE post_id IS NOT NULL ORDER BY post_id, gallery_position, id'));
    }

    /** the bytes of a stored upload (the uploaded file, not a resized copy); null when the file is gone */
    public function data(string $name): ?string
    {
        if (!preg_match(self::NAME_PATTERN, $name) || !is_file($this->path($name))) {
            return null;
        }
        $data = file_get_contents($this->path($name));
        return $data === false ? null : $data;
    }

    /** @return array{post_id: ?int, sha1: ?string}|null the post of a stored upload and its file's SHA-1, null: no such upload */
    public function owner(string $name): ?array
    {
        $row = $this->db->one('SELECT post_id FROM uploads WHERE name = ?', [$name]);
        if ($row === null) {
            return null;
        }
        $data = $this->data($name);
        return ['post_id' => $row['post_id'] !== null ? (int)$row['post_id'] : null, 'sha1' => $data !== null ? sha1($data) : null];
    }

    /** gives uploads not attached to a post yet, that $body links to, to the post (images uploaded for a new post) */
    public function attach(int $postId, string $body, ?int $userId): void
    {
        preg_match_all('#/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))#', $body, $m);
        foreach (array_unique($m[1]) as $name) {
            // avatars (users.avatar) stay with their user
            $this->db->run('UPDATE uploads SET post_id = ? WHERE name = ? AND post_id IS NULL AND (user_id = ? OR user_id IS NULL)
                AND NOT EXISTS (SELECT 1 FROM users u WHERE u.avatar = uploads.name)', [$postId, $name, $userId]);
        }
    }

    /** gives an upload (a cover image stored before its new post existed) to a post */
    public function assign(string $name, int $postId): void
    {
        $this->db->run('UPDATE uploads SET post_id = ? WHERE name = ?', [$postId, $name]);
    }

    /** removes one upload of a post (a replaced cover image): the row, then the file and its copies */
    public function delete(string $name): void
    {
        $row = $this->db->one('SELECT name, variants FROM uploads WHERE name = ? AND NOT EXISTS (SELECT 1 FROM users u WHERE u.avatar = uploads.name)', [$name]);
        if ($row === null) {
            return;
        }
        $this->db->run('DELETE FROM uploads WHERE name = ?', [$name]);
        $this->unlinkAll((string)$row['name'], (string)$row['variants']);
    }

    /** removes a post's uploads: the rows, then the files; returns how many */
    public function deleteForPost(int $postId): int
    {
        $rows = $this->db->all('SELECT name, variants FROM uploads WHERE post_id = ?', [$postId]);
        $this->db->run('DELETE FROM uploads WHERE post_id = ?', [$postId]);
        foreach ($rows as $row) {
            $this->unlinkAll((string)$row['name'], (string)$row['variants']);
        }
        return count($rows);
    }

    /** removes an upload's file and its resized copies */
    private function unlinkAll(string $name, string $variants): void
    {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            return;
        }
        @unlink($this->path($name));
        foreach (array_filter(explode(',', $variants), 'ctype_digit') as $w) {
            @unlink($this->path(self::variantName($name, (int)$w)));
        }
    }

    /** the file of a stored name (checked against NAME_PATTERN by every caller: no path can be built from input) */
    private function path(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("cannot create the uploads directory {$this->dir}");
        }
    }

    /**
     * The type and size of an image from its bytes, or null when it is not a well-formed JPEG, PNG, WebP or GIF
     * (or is bigger than MAX_DIMENSION, or carries markup in its first bytes, as image/HTML polyglots do).
     * @return array{type: string, width: int, height: int}|null
     */
    public static function inspect(string $data): ?array
    {
        $info = match (true) {
            str_starts_with($data, "\x89PNG\r\n\x1a\n") => self::png($data),
            str_starts_with($data, "\xFF\xD8\xFF") => self::jpeg($data),
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => self::gif($data),
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => self::webp($data),
            default => null,
        };
        if ($info === null || $info['width'] < 1 || $info['height'] < 1 || $info['width'] > self::MAX_DIMENSION || $info['height'] > self::MAX_DIMENSION) {
            return null;
        }
        if (preg_match('/<(?:\?xml|!doctype|html|head|body|script|svg|iframe|object|embed)\b/i', substr($data, 0, 1024))) {
            return null;
        }
        return $info;
    }

    /** @return array{type: string, width: int, height: int}|null */
    private static function png(string $d): ?array
    {
        if (strlen($d) < 33 || substr($d, 12, 4) !== 'IHDR') {
            return null;
        }
        $v = unpack('Nw/Nh', substr($d, 16, 8));
        return ['type' => 'png', 'width' => (int)$v['w'], 'height' => (int)$v['h']];
    }

    /** @return array{type: string, width: int, height: int}|null */
    private static function gif(string $d): ?array
    {
        if (strlen($d) < 13) {
            return null;
        }
        $v = unpack('vw/vh', substr($d, 6, 4));
        return ['type' => 'gif', 'width' => (int)$v['w'], 'height' => (int)$v['h']];
    }

    /** the first start-of-frame marker (SOF0..SOF15 without DHT, JPG and DAC) holds the size */
    private static function jpeg(string $d): ?array
    {
        $n = strlen($d);
        $i = 2;
        while ($i + 9 < $n) {
            if ($d[$i] !== "\xFF") {
                return null;
            }
            $marker = ord($d[$i + 1]);
            if ($marker === 0xFF) {
                $i++; // fill byte
                continue;
            }
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $i += 2;
                continue;
            }
            $len = (ord($d[$i + 2]) << 8) | ord($d[$i + 3]);
            if ($len < 2) {
                return null;
            }
            if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                return ['type' => 'jpeg', 'width' => (ord($d[$i + 7]) << 8) | ord($d[$i + 8]), 'height' => (ord($d[$i + 5]) << 8) | ord($d[$i + 6])];
            }
            if ($marker === 0xDA || $marker === 0xD9) {
                return null; // image data before any frame header
            }
            $i += 2 + $len;
        }
        return null;
    }

    /** lossy (VP8), lossless (VP8L) and extended (VP8X) WebP */
    private static function webp(string $d): ?array
    {
        if (strlen($d) < 30) {
            return null;
        }
        $chunk = substr($d, 12, 4);
        if ($chunk === 'VP8 ' && substr($d, 23, 3) === "\x9D\x01\x2A") {
            $v = unpack('vw/vh', substr($d, 26, 4));
            return ['type' => 'webp', 'width' => $v['w'] & 0x3FFF, 'height' => $v['h'] & 0x3FFF];
        }
        if ($chunk === 'VP8L' && $d[20] === "\x2F") {
            $b = unpack('V', substr($d, 21, 4))[1];
            return ['type' => 'webp', 'width' => ($b & 0x3FFF) + 1, 'height' => (($b >> 14) & 0x3FFF) + 1];
        }
        if ($chunk === 'VP8X') {
            $w = ord($d[24]) | ord($d[25]) << 8 | ord($d[26]) << 16;
            $h = ord($d[27]) | ord($d[28]) << 8 | ord($d[29]) << 16;
            return ['type' => 'webp', 'width' => $w + 1, 'height' => $h + 1];
        }
        return null;
    }

    /** the uploaded file's name as text for the image's alt text: no path, no markup characters, at most 80 */
    private static function displayName(string $name, string $ext): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $base);
        $base = trim((string)preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $base));
        $base = trim((string)preg_replace('/\s+/', ' ', $base), ' .');
        return mb_substr($base !== '' ? $base : "image.$ext", 0, 80);
    }

    public static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.');
    }
}
