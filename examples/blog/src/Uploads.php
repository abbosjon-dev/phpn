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
 * Resizing needs an image library (GD), which phpn does not have: images are stored as uploaded, their width and
 * height read from the file headers, and the pages scale them with CSS.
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
    /** a stored file name; the only names /uploads/ answers for */
    public const NAME_PATTERN = '/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/';

    public function __construct(private Database $db, private string $dir, private int $maxBytes)
    {
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * Validates and stores an uploaded file.
     * @param array{name: string, type: string, data: string} $file
     * @return array{id: int, name: string, original: string, mime: string, size: int, width: int, height: int}
     * @throws HttpError 413 too large, 422 not an accepted image
     */
    public function store(array $file, ?int $postId, ?int $userId): array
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
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $this->ensureDir();
        // written under a temporary name, then renamed: a half-written file is never served
        $tmp = $this->dir . '/.' . $name . '.part';
        if (file_put_contents($tmp, $data) !== $size || !rename($tmp, $this->path($name))) {
            @unlink($tmp);
            throw new \RuntimeException("cannot write to the uploads directory {$this->dir}");
        }
        @chmod($this->path($name), 0644);
        $original = self::displayName($file['name'], $ext);
        $row = ['post_id' => $postId, 'user_id' => $userId, 'name' => $name, 'original' => $original, 'mime' => $mime, 'size' => $size,
            'width' => $info['width'], 'height' => $info['height'], 'created_at' => Database::now()];
        try {
            $id = $this->db->insert('uploads', $row);
        } catch (\Throwable $e) {
            @unlink($this->path($name));
            throw $e;
        }
        return ['id' => $id, 'name' => $name, 'original' => $original, 'mime' => $mime, 'size' => $size, 'width' => $info['width'], 'height' => $info['height']];
    }

    /** @return array{name: string, mime: string, size: int, path: string}|null a stored upload by its file name */
    public function find(string $name): ?array
    {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            return null;
        }
        $row = $this->db->one('SELECT name, mime, size FROM uploads WHERE name = ?', [$name]);
        if ($row === null || !is_file($this->path($name))) {
            return null;
        }
        return ['name' => (string)$row['name'], 'mime' => (string)$row['mime'], 'size' => (int)$row['size'], 'path' => $this->path($name)];
    }

    /** @return list<array{id: int, name: string, original: string, width: int, height: int, size: int}> a post's images, oldest first */
    public function forPost(int $postId): array
    {
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'original' => (string)$r['original'],
            'width' => (int)$r['width'], 'height' => (int)$r['height'], 'size' => (int)$r['size']],
            $this->db->all('SELECT id, name, original, width, height, size FROM uploads WHERE post_id = ? ORDER BY id', [$postId]));
    }

    /** gives uploads not attached to a post yet, that $body links to, to the post (images uploaded for a new post) */
    public function attach(int $postId, string $body, ?int $userId): void
    {
        preg_match_all('#/uploads/([a-f0-9]{32}\.(?:jpg|png|webp|gif))#', $body, $m);
        foreach (array_unique($m[1]) as $name) {
            $this->db->run('UPDATE uploads SET post_id = ? WHERE name = ? AND post_id IS NULL AND (user_id = ? OR user_id IS NULL)', [$postId, $name, $userId]);
        }
    }

    /** removes a post's uploads: the rows, then the files; returns how many */
    public function deleteForPost(int $postId): int
    {
        $names = array_column($this->db->all('SELECT name FROM uploads WHERE post_id = ?', [$postId]), 'name');
        $this->db->run('DELETE FROM uploads WHERE post_id = ?', [$postId]);
        foreach ($names as $name) {
            if (preg_match(self::NAME_PATTERN, (string)$name)) {
                @unlink($this->path((string)$name));
            }
        }
        return count($names);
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
