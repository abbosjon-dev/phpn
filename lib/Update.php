<?php

declare(strict_types=1);

// phpn: self-update for desktop apps and server binaries — docs/deploy/updates.md
//
//   use Phpn\Update;
//
//   Update::$publicKey = 'q3L1...base64...';                 // phpn release:keygen (the public half)
//   $r = Update::check('https://example.com/app/feed.json', '1.2.0');
//   if ($r !== null) {                                       // a newer version for this platform
//       $file = Update::download($r);                        // verified: Ed25519 signature + SHA-256
//       Update::apply($file);                                // replaces the running executable (atomic)
//       Update::restart();                                   // runs the new version (same arguments)
//   }
//
// The feed is written by `phpn release:feed` (version, notes, one asset per platform: url, sha256, size, signature).

namespace Phpn;

final class UpdateError extends \RuntimeException {}

/** one platform's build of a newer version (from the feed) */
final class Release
{
    public function __construct(
        public string $version,
        public string $platform,
        public string $url,
        public string $sha256,
        public int $size = 0,
        public string $signature = '',
        public string $notes = '',
        public string $date = '',
    ) {}

    /** the text the release key signs: binds the file hash to this version and platform (no swapping or downgrades) */
    public function signedText(): string
    {
        return "phpn-update-v1\n{$this->version}\n{$this->platform}\n" . strtolower($this->sha256) . "\n";
    }
}

final class Update
{
    /** Ed25519 public key (base64, 32 bytes) the feed must be signed with; null: SHA-256 only (serve the feed over HTTPS) */
    public static ?string $publicKey = null;
    /** network timeout for the feed and the download (seconds) */
    public static float $timeout = 120.0;

    /** this build's feed key: linux-x86_64, linux-arm64, windows-x64, macos-arm64, macos-x86_64, android-arm64, ... */
    public static function platform(): string
    {
        return __phpn_platform();
    }

    /** path of the running executable */
    public static function executable(): string
    {
        $exe = __phpn_exe();
        if (!is_string($exe) || $exe === '') {
            throw new UpdateError('cannot find the path of the running executable');
        }
        return $exe;
    }

    /**
     * Reads the feed; returns the release for this platform if it is newer than $current, otherwise null.
     * $publicKey overrides Update::$publicKey for this call.
     */
    public static function check(string $feedUrl, string $current, ?string $publicKey = null, ?string $platform = null): ?Release
    {
        $body = self::fetch($feedUrl);
        $feed = json_decode($body, true);
        if (!is_array($feed) || !isset($feed['version'])) {
            throw new UpdateError("invalid update feed: $feedUrl");
        }
        $version = (string)$feed['version'];
        if (!self::newer($version, $current)) {
            return null;
        }
        $platform ??= self::platform();
        $asset = $feed['assets'][$platform] ?? null;
        if (!is_array($asset) || !isset($asset['url'], $asset['sha256'])) {
            return null; // no build for this platform in this release
        }
        $r = new Release($version, $platform, self::resolve($feedUrl, (string)$asset['url']), strtolower((string)$asset['sha256']),
            (int)($asset['size'] ?? 0), (string)($asset['signature'] ?? ''), (string)($feed['notes'] ?? ''), (string)($feed['date'] ?? ''));
        $key = $publicKey ?? self::$publicKey;
        if ($key !== null) {
            self::verifySignature($r, $key); // before downloading anything
        }
        return $r;
    }

    /** downloads the release next to $target (default: the running executable) and verifies it; returns the file's path */
    public static function download(Release $r, ?string $target = null, ?string $publicKey = null): string
    {
        $key = $publicKey ?? self::$publicKey;
        if ($key !== null) {
            self::verifySignature($r, $key);
        }
        $data = self::fetch($r->url);
        if ($r->size > 0 && strlen($data) !== $r->size) {
            throw new UpdateError("download size mismatch: expected {$r->size} bytes, got " . strlen($data));
        }
        if (!hash_equals($r->sha256, hash('sha256', $data))) {
            throw new UpdateError('download checksum mismatch (SHA-256): the file was not installed');
        }
        $target ??= self::executable();
        // same directory as the target: the final rename stays on one file system (atomic)
        $tmp = dirname($target) . '/.' . basename($target) . '.update-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);
            throw new UpdateError("cannot write $tmp");
        }
        chmod($tmp, 0755);
        return $tmp;
    }

    /**
     * Puts $file in place of $target (default: the running executable). POSIX: one atomic rename (the running
     * program keeps its old inode). Windows: a running .exe cannot be overwritten but can be renamed, so it is moved
     * to <name>.old first (removed by cleanup() on the next start). Returns the backup path, or null.
     */
    public static function apply(string $file, ?string $target = null, bool $backup = false): ?string
    {
        $target ??= self::executable();
        if (!is_file($file)) {
            throw new UpdateError("update file not found: $file");
        }
        $old = null;
        if (str_starts_with(self::platform(), 'windows-')) {
            if (is_file($target)) {
                $old = "$target.old";
                if (is_file($old) && !@unlink($old)) {
                    $old = "$target.old-" . time(); // the previous .old is still running
                }
                if (!__phpn_replace($target, $old)) {
                    throw new UpdateError("cannot move $target aside");
                }
            }
            if (!__phpn_replace($file, $target)) {
                if ($old !== null) {
                    __phpn_replace($old, $target);
                }
                throw new UpdateError("cannot install the update to $target");
            }
            return $old;
        }
        if ($backup && is_file($target)) {
            $old = "$target.old";
            if (!copy($target, $old)) {
                throw new UpdateError("cannot back up $target");
            }
            chmod($old, 0755);
        }
        chmod($file, 0755);
        if (!__phpn_replace($file, $target)) {
            throw new UpdateError("cannot install the update to $target");
        }
        return $old;
    }

    /** removes the <name>.old files a Windows update leaves behind (call it at start-up) */
    public static function cleanup(?string $target = null): int
    {
        $target ??= self::executable();
        $n = 0;
        foreach (glob($target . '.old*') ?: [] as $f) {
            if (@unlink($f)) {
                $n++;
            }
        }
        foreach (glob(dirname($target) . '/.' . basename($target) . '.update-*') ?: [] as $f) {
            if (@unlink($f)) {
                $n++; // an interrupted download
            }
        }
        return $n;
    }

    /**
     * Starts the new version: POSIX replaces this process (same pid: systemd keeps tracking it); Windows starts a new
     * process and exits (wait: true waits for it and exits with its code). $args default: this run's arguments.
     */
    public static function restart(?array $args = null, bool $wait = false): never
    {
        $args ??= array_slice(__phpn_args(), 1);
        $r = __phpn_exec(self::executable(), array_values(array_map('strval', $args)), $wait);
        if ($r === false) {
            throw new UpdateError('restart failed');
        }
        exit(is_int($r) ? $r : 0);
    }

    /** check + download + apply in one call; true when an update was installed (restart() to run it) */
    public static function run(string $feedUrl, string $current, ?string $publicKey = null): bool
    {
        $r = self::check($feedUrl, $current, $publicKey);
        if ($r === null) {
            return false;
        }
        self::apply(self::download($r, null, $publicKey));
        return true;
    }

    /** whether version $a is newer than $b: 1.10.0 > 1.9.2, 1.0.0 > 1.0.0-beta.2, a leading "v" is ignored */
    public static function newer(string $a, string $b): bool
    {
        return self::compare($a, $b) > 0;
    }

    public static function compare(string $a, string $b): int
    {
        [$ma, $pa] = self::split($a);
        [$mb, $pb] = self::split($b);
        $n = max(count($ma), count($mb));
        for ($i = 0; $i < $n; $i++) {
            $x = $ma[$i] ?? 0;
            $y = $mb[$i] ?? 0;
            if ($x !== $y) {
                return $x < $y ? -1 : 1;
            }
        }
        if ($pa === $pb) {
            return 0;
        }
        if ($pa === '' || $pb === '') {
            return $pa === '' ? 1 : -1; // a release is newer than its pre-releases
        }
        $xa = explode('.', $pa);
        $xb = explode('.', $pb);
        $n = max(count($xa), count($xb));
        for ($i = 0; $i < $n; $i++) {
            if (!isset($xa[$i]) || !isset($xb[$i])) {
                return isset($xa[$i]) ? 1 : -1;
            }
            if ($xa[$i] === $xb[$i]) {
                continue;
            }
            if (ctype_digit($xa[$i]) && ctype_digit($xb[$i])) {
                return (int)$xa[$i] < (int)$xb[$i] ? -1 : 1;
            }
            return strcmp($xa[$i], $xb[$i]) < 0 ? -1 : 1;
        }
        return 0;
    }

    /** "v1.2.3-beta.1+build" -> [[1, 2, 3], "beta.1"] */
    private static function split(string $v): array
    {
        $v = ltrim(trim($v), 'vV');
        $plus = strpos($v, '+');
        if ($plus !== false) {
            $v = substr($v, 0, $plus);
        }
        $dash = strpos($v, '-');
        $pre = $dash === false ? '' : substr($v, $dash + 1);
        $main = $dash === false ? $v : substr($v, 0, $dash);
        $nums = [];
        foreach (explode('.', $main) as $p) {
            $nums[] = (int)$p;
        }
        return [$nums, $pre];
    }

    private static function verifySignature(Release $r, string $publicKey): void
    {
        $pk = base64_decode(trim($publicKey), true);
        if (!is_string($pk) || strlen($pk) !== 32) {
            throw new UpdateError('invalid update public key (expected 32 bytes, base64)');
        }
        $sig = base64_decode($r->signature, true);
        if ($r->signature === '' || !is_string($sig) || !__ed25519_verify($sig, $r->signedText(), $pk)) {
            throw new UpdateError("invalid signature for {$r->version} ({$r->platform}): the update was rejected");
        }
    }

    /** relative asset URLs are relative to the feed */
    private static function resolve(string $base, string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '/')) {
            return preg_match('#^([a-z][a-z0-9+.-]*://[^/]+)#i', $base, $m) ? $m[1] . $url : $url;
        }
        $q = strpos($base, '?');
        $dir = substr($q === false ? $base : substr($base, 0, $q), 0, (int)strrpos($q === false ? $base : substr($base, 0, $q), '/') + 1);
        return $dir . $url;
    }

    /** GET with redirects (GitHub release downloads redirect to a storage host) */
    private static function fetch(string $url): string
    {
        for ($i = 0; $i < 6; $i++) {
            try {
                [$status, $headers, $body] = Net\__fetch_send('GET', $url, ['User-Agent' => 'phpn-update', 'Accept' => '*/*'], null, self::$timeout);
            } catch (Net\FetchError $e) {
                throw new UpdateError($e->getMessage());
            }
            if ($status >= 300 && $status < 400 && isset($headers['location'])) {
                $url = self::resolve($url, (string)$headers['location']);
                continue;
            }
            if ($status !== 200) {
                throw new UpdateError("HTTP $status: $url");
            }
            return $body;
        }
        throw new UpdateError("too many redirects: $url");
    }
}
