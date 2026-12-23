<?php

declare(strict_types=1);

namespace App;

/**
 * The feeds of the newest posts for feed readers: RSS 2.0 (/feed.xml) and Atom (/atom.xml), and the sitemap for
 * search engines (/sitemap.xml). Links are absolute and every text is XML-escaped (characters XML does not allow
 * are dropped), so any post keeps the XML well-formed.
 */
final class Feed
{
    /** addresses in one sitemap file (the sitemaps.org limit); with more posts /sitemap.xml is an index of parts */
    public const SITEMAP_MAX = 50000;

    /** @param list<Post> $posts newest first */
    public static function rss(string $title, string $baseUrl, array $posts): string
    {
        $x = self::escape(...);
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\">\n<channel>\n"
            . "  <title>{$x($title)}</title>\n  <link>{$x($baseUrl)}/</link>\n  <description>{$x($title)}</description>\n"
            . '  <lastBuildDate>' . gmdate(DATE_RSS, self::updated($posts)) . "</lastBuildDate>\n"
            . "  <atom:link href=\"{$x($baseUrl)}/feed.xml\" rel=\"self\" type=\"application/rss+xml\"/>\n";
        foreach ($posts as $post) {
            $url = "$baseUrl/posts/{$post->slug}";
            $out .= "  <item>\n    <title>{$x($post->title)}</title>\n    <link>{$x($url)}</link>\n"
                . "    <guid isPermaLink=\"true\">{$x($url)}</guid>\n"
                . '    <pubDate>' . gmdate(DATE_RSS, self::time($post->createdAt)) . "</pubDate>\n"
                . "    <description>{$x(self::html($post->body))}</description>\n  </item>\n";
        }
        return $out . "</channel>\n</rss>\n";
    }

    /** @param list<Post> $posts newest first */
    public static function atom(string $title, string $baseUrl, array $posts): string
    {
        $x = self::escape(...);
        $date = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<feed xmlns=\"http://www.w3.org/2005/Atom\">\n"
            . "  <title>{$x($title)}</title>\n  <id>{$x($baseUrl)}/</id>\n"
            . "  <link rel=\"alternate\" type=\"text/html\" href=\"{$x($baseUrl)}/\"/>\n"
            . "  <link rel=\"self\" type=\"application/atom+xml\" href=\"{$x($baseUrl)}/atom.xml\"/>\n"
            . "  <updated>{$date(self::updated($posts))}</updated>\n  <author><name>{$x($title)}</name></author>\n";
        foreach ($posts as $post) {
            $url = "$baseUrl/posts/{$post->slug}";
            $out .= "  <entry>\n    <title>{$x($post->title)}</title>\n"
                . "    <link rel=\"alternate\" type=\"text/html\" href=\"{$x($url)}\"/>\n    <id>{$x($url)}</id>\n"
                . "    <published>{$date(self::time($post->createdAt))}</published>\n"
                . "    <updated>{$date(self::time($post->updatedAt))}</updated>\n"
                . "    <content type=\"html\">{$x(self::html($post->body))}</content>\n  </entry>\n";
        }
        return $out . "</feed>\n";
    }

    /**
     * The sitemap (sitemaps.org 0.9): the home page (unless $home is false: the later parts of an index) and the
     * published posts, with the date of their last change.
     * @param list<Post> $posts
     */
    public static function sitemap(string $baseUrl, array $posts, bool $home = true): string
    {
        $x = self::escape(...);
        $date = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . ($home ? "  <url><loc>{$x($baseUrl)}/</loc><lastmod>{$date(self::updated($posts))}</lastmod></url>\n" : '');
        foreach ($posts as $post) {
            $out .= "  <url><loc>{$x("$baseUrl/posts/{$post->slug}")}</loc><lastmod>{$date(self::time($post->updatedAt))}</lastmod></url>\n";
        }
        return $out . "</urlset>\n";
    }

    /**
     * The sitemap index of a blog with more than SITEMAP_MAX posts: /sitemap-1.xml, /sitemap-2.xml, ...
     * @param list<string> $lastmods the newest change of each part, as stored
     */
    public static function sitemapIndex(string $baseUrl, array $lastmods): string
    {
        $x = self::escape(...);
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($lastmods as $i => $lastmod) {
            $out .= "  <sitemap><loc>{$x("$baseUrl/sitemap-" . ($i + 1) . '.xml')}</loc><lastmod>" . gmdate('Y-m-d\TH:i:s\Z', self::time($lastmod)) . "</lastmod></sitemap>\n";
        }
        return $out . "</sitemapindex>\n";
    }

    /** the newest change of the posts (Unix time) */
    public static function updated(array $posts): int
    {
        return $posts ? max(array_map(static fn (Post $p): int => self::time($p->updatedAt), $posts)) : time();
    }

    /** XML text; ENT_SUBSTITUTE replaces invalid UTF-8, then the characters XML 1.0 forbids are removed */
    private static function escape(string $s): string
    {
        $s = htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
    }

    /** the post's text as HTML paragraphs, as the post page shows it */
    private static function html(string $text): string
    {
        $out = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $p) {
            $out .= '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . "</p>\n";
        }
        return $out;
    }

    /** "2026-12-09 10:00:00" (UTC, as stored) -> Unix time */
    private static function time(string $stored): int
    {
        return (int)strtotime("$stored UTC");
    }
}
