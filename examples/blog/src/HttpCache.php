<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Http\Request;
use Phpn\Http\Response;

/**
 * HTTP caching of the generated XML documents (RSS, Atom, the tag and author feeds, the sitemap): every answer has an
 * ETag (a hash of the body) and a Last-Modified; a request with a matching If-None-Match, or without one and with an
 * If-Modified-Since not older than the document, gets 304 without a body.
 *
 * The bodies are kept in memory per server process, keyed by the content version: a random token that changes with
 * every change of a post (Settings::touchContent()), combined with the number of posts and their newest change (so
 * an edit made with plain SQL is seen too). A new version drops every cached body, so readers and crawlers never
 * get an old document, and Cache-Control asks them to revalidate (cheap: a 304) instead of keeping a copy.
 */
final class HttpCache
{
    public const VERSION = 'content_version';
    public const CHANGED_AT = 'content_changed_at';
    /** cached documents per process (the oldest is dropped beyond this) */
    private const MAX_ENTRIES = 64;

    /** @var array<string, array{body: string, etag: string, modified: int}> */
    private array $entries = [];
    private string $version = '';

    public function __construct(private Database $db)
    {
    }

    /**
     * The content version now and when content last changed (Unix time).
     * @return array{string, int}
     */
    public function version(): array
    {
        try {
            $r = $this->db->one("SELECT (SELECT value FROM settings WHERE name = ?) AS v, (SELECT value FROM settings WHERE name = ?) AS t,
                (SELECT COUNT(*) FROM posts) AS n, (SELECT MAX(updated_at) FROM posts) AS u, (SELECT MAX(id) FROM posts) AS i,
                (SELECT MAX(updated_at) FROM users) AS a", [self::VERSION, self::CHANGED_AT]) ?? [];
        } catch (\PDOException) {
            return [bin2hex(random_bytes(8)), time()]; // not migrated yet: nothing is cached
        }
        return [implode('|', array_map(static fn (mixed $v): string => (string)$v, [$r['v'] ?? '', $r['n'] ?? '', $r['u'] ?? '', $r['i'] ?? '', $r['a'] ?? ''])),
            (int)($r['t'] ?? 0)];
    }

    /**
     * The document at $key (the path, the language and the base URL make it unique): from the cache when the content
     * has not changed since it was made, otherwise made by $make, which returns [body, last change as Unix time].
     * @param \Closure(): array{string, int} $make
     */
    public function respond(Request $request, string $key, string $type, \Closure $make): Response
    {
        [$version, $changedAt] = $this->version();
        if ($version !== $this->version) {
            $this->version = $version;
            $this->entries = [];
        }
        if (!isset($this->entries[$key])) {
            [$body, $updated] = $make();
            if (count($this->entries) >= self::MAX_ENTRIES) {
                array_shift($this->entries);
            }
            // a deleted post makes the newest remaining change older: Last-Modified never goes back in time
            $this->entries[$key] = ['body' => $body, 'etag' => '"' . substr(hash('sha256', $body), 0, 32) . '"', 'modified' => max($updated, $changedAt)];
        }
        $entry = $this->entries[$key];
        $headers = ['Content-Type' => $type, 'ETag' => $entry['etag'], 'Last-Modified' => gmdate('D, d M Y H:i:s', $entry['modified']) . ' GMT',
            'Cache-Control' => 'public, no-cache'];
        return self::notModified($request, $entry['etag'], $entry['modified']) ? new Response('', 304, $headers) : new Response($entry['body'], 200, $headers);
    }

    /**
     * RFC 9110 13.1: If-None-Match (a list of ETags, weak or strong, or *) decides when it is present; otherwise
     * If-Modified-Since not older than the document.
     */
    public static function notModified(Request $request, string $etag, int $modified): bool
    {
        $match = $request->header('if-none-match');
        if ($match !== null) {
            foreach (explode(',', $match) as $tag) {
                $tag = trim($tag);
                if ($tag === '*' || $tag === $etag || $tag === "W/$etag") {
                    return true;
                }
            }
            return false;
        }
        $since = $request->header('if-modified-since');
        return $since !== null && ($t = strtotime($since)) !== false && $t >= $modified;
    }
}
