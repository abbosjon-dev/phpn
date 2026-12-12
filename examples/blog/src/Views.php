<?php

declare(strict_types=1);

namespace Blog;

/**
 * The view counter of posts (posts.views), made cheap: a read is counted in the server process's memory and the
 * counts are written in one transaction every VIEW_FLUSH_SECONDS (default 10; 0 writes each view at once). A reader
 * counts once per post per half hour (the client address and User-Agent, hashed, kept in memory only). Bots,
 * link-preview fetchers, prefetches and signed-in editors are not counted (the caller checks the last).
 *
 * The counts of a process that is killed before it writes them are lost (at most VIEW_FLUSH_SECONDS of views).
 */
final class Views
{
    /** a reader counts again after this many seconds */
    public const REPEAT_AFTER = 1800;
    /** the most readers remembered (beyond it the oldest half is forgotten) */
    private const MAX_SEEN = 20000;
    /** written at once when this many views wait */
    private const MAX_PENDING = 200;
    /** User-Agents that are programs, not people reading */
    private const BOTS = '/bot\b|bot\/|crawl|spider|slurp|archiver|facebookexternalhit|embedly|preview|whatsapp|telegram|discord|slack|'
        . 'curl|wget|python|httpclient|okhttp|go-http|java\/|libwww|feed|rss|monitor|uptime|pingdom|headless|lighthouse|phantom|scrapy/i';

    /** @var array<int, int> post id => views not written yet */
    private array $pending = [];
    private int $pendingTotal = 0;
    /** @var array<string, int> hash of reader and post => until when it does not count again */
    private array $seen = [];
    private int $lastFlush;

    public function __construct(private Database $db, private int $flushSeconds = 10)
    {
        $this->lastFlush = time();
    }

    /** whether a request with these headers is a program or a prefetch rather than a reader */
    public static function isBot(string $userAgent, ?string $purpose = null): bool
    {
        if ($purpose !== null && stripos($purpose, 'prefetch') !== false) {
            return true;
        }
        return trim($userAgent) === '' || preg_match(self::BOTS, $userAgent) === 1;
    }

    /** counts a read of $postId by the reader $visitor (address + User-Agent); returns whether it counted */
    public function record(int $postId, string $visitor): bool
    {
        $now = time();
        $key = substr(hash('sha256', $visitor . "\0" . $postId), 0, 32);
        if (($this->seen[$key] ?? 0) > $now) {
            return false;
        }
        if (count($this->seen) >= self::MAX_SEEN) {
            $this->seen = array_filter($this->seen, static fn (int $until): bool => $until > $now);
            if (count($this->seen) >= self::MAX_SEEN) {
                $this->seen = array_slice($this->seen, intdiv(self::MAX_SEEN, 2), null, true);
            }
        }
        $this->seen[$key] = $now + self::REPEAT_AFTER;
        $this->pending[$postId] = ($this->pending[$postId] ?? 0) + 1;
        $this->pendingTotal++;
        if ($this->flushSeconds <= 0 || $this->pendingTotal >= self::MAX_PENDING || $now - $this->lastFlush >= $this->flushSeconds) {
            $this->flush();
        }
        return true;
    }

    /** writes the views counted so far; also called before the statistics page is shown */
    public function flush(): void
    {
        $this->lastFlush = time();
        if ($this->pending === []) {
            return;
        }
        $pending = $this->pending;
        $this->pending = [];
        $this->pendingTotal = 0;
        try {
            $this->db->transaction(function (Database $db) use ($pending): void {
                foreach ($pending as $id => $n) {
                    $db->run('UPDATE posts SET views = views + ? WHERE id = ?', [$n, $id]);
                }
            });
        } catch (\Throwable $e) {
            fwrite(STDERR, 'views: ' . $e->getMessage() . "\n"); // a busy database: these views are lost, the page is not
        }
    }
}
