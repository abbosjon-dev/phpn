<?php

declare(strict_types=1);

namespace Blog;

/**
 * /sitemap.xml (sitemaps.org protocol 0.9): the home page, the tag index, every tag page, every author page and
 * every published post, each with its last change (<lastmod>). Up to MAX_URLS addresses it is one <urlset>; with
 * more, /sitemap.xml is a <sitemapindex> of /sitemap-1.xml, /sitemap-2.xml, ... of MAX_URLS addresses each.
 */
final class Sitemap
{
    /** addresses in one sitemap file: the protocol's limit (a file of 50,000 addresses stays far below its 50 MB) */
    public const MAX_URLS = 50000;
    public const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /**
     * Every address, in a stable order (home, tags, authors, then posts oldest first: new posts only change the last
     * file of an index).
     * @return list<array{loc: string, lastmod: string}> loc: a path; lastmod: as stored ("2026-12-09 10:00:00", UTC)
     */
    public static function entries(Posts $posts, Authors $authors): array
    {
        $postEntries = $posts->sitemapEntries();
        $tags = $posts->tagIndex();
        $newest = $postEntries ? max(array_column($postEntries, 'lastmod')) : '';
        $out = [['loc' => '/', 'lastmod' => $newest]];
        if ($tags) {
            $out[] = ['loc' => '/tags', 'lastmod' => max(array_column($tags, 'lastmod'))];
        }
        foreach ($tags as $t) {
            $out[] = ['loc' => '/tags/' . rawurlencode($t['slug']), 'lastmod' => $t['lastmod']];
        }
        foreach ($authors->withPosts() as $a) {
            $out[] = ['loc' => '/authors/' . rawurlencode($a['slug']), 'lastmod' => $a['lastmod']];
        }
        foreach ($postEntries as $p) {
            $out[] = ['loc' => '/posts/' . rawurlencode($p['slug']), 'lastmod' => $p['lastmod']];
        }
        return $out;
    }

    /** @param list<array{loc: string, lastmod: string}> $entries */
    public static function urlset(string $baseUrl, array $entries): string
    {
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"" . self::NS . "\">\n";
        foreach ($entries as $e) {
            $out .= '  <url><loc>' . Feed::escape($baseUrl . $e['loc']) . '</loc>' . self::lastmod($e['lastmod']) . "</url>\n";
        }
        return $out . "</urlset>\n";
    }

    /**
     * The index of the parts of a large sitemap: /sitemap-<n>.xml, each with the newest change of its addresses.
     * @param list<array{loc: string, lastmod: string}> $entries
     */
    public static function index(string $baseUrl, array $entries): string
    {
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"" . self::NS . "\">\n";
        foreach (array_chunk($entries, self::MAX_URLS) as $i => $chunk) {
            $out .= '  <sitemap><loc>' . Feed::escape("$baseUrl/sitemap-" . ($i + 1) . '.xml') . '</loc>'
                . self::lastmod(max(array_column($chunk, 'lastmod'))) . "</sitemap>\n";
        }
        return $out . "</sitemapindex>\n";
    }

    /** @param list<array{loc: string, lastmod: string}> $entries the newest change (Last-Modified), as Unix time */
    public static function updated(array $entries): int
    {
        $newest = $entries ? max(array_column($entries, 'lastmod')) : '';
        return $newest !== '' ? (int)strtotime("$newest UTC") : 0;
    }

    private static function lastmod(string $stored): string
    {
        return $stored !== '' ? '<lastmod>' . Post::iso($stored) . '</lastmod>' : '';
    }
}
