<?php

declare(strict_types=1);

namespace Blog;

/**
 * /sitemap.xml (sitemaps.org protocol 0.9): the home page, the tag index, every tag page, every author page and
 * every published post, each with its last change (<lastmod>). Up to MAX_URLS addresses it is one <urlset>; with
 * more, /sitemap.xml is a <sitemapindex> of /sitemap-1.xml, /sitemap-2.xml, ... of MAX_URLS addresses each.
 *
 * Pages with versions in several languages (the home page, the tag index and translated posts) are listed once per
 * language, each with <xhtml:link rel="alternate" hreflang="..."> to every version and x-default (the default
 * language), as search engines document for multilingual sites.
 */
final class Sitemap
{
    /** addresses in one sitemap file: the protocol's limit (a file of 50,000 addresses stays far below its 50 MB) */
    public const MAX_URLS = 50000;
    public const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    public const XHTML = 'http://www.w3.org/1999/xhtml';

    /**
     * Every address, in a stable order (home, tags, authors, then posts oldest first: new posts only change the last
     * file of an index).
     * @return list<array{loc: string, lastmod: string, alternates?: array<string, string>}> loc: a path; lastmod: as
     *   stored ("2026-12-09 10:00:00", UTC); alternates: language => path of every version of the page
     */
    public static function entries(Posts $posts, Authors $authors): array
    {
        $postEntries = $posts->sitemapEntries();
        $tags = $posts->tagIndex();
        $newest = $postEntries ? max(array_column($postEntries, 'lastmod')) : '';
        // the languages that have translated posts: their home page and tag index
        $languages = [Locales::DEFAULT => $newest];
        foreach ($postEntries as $p) {
            foreach ($p['translations'] as $l => $t) {
                $languages[$l] = max($languages[$l] ?? '', $t['lastmod']);
            }
        }
        $homes = [];
        foreach (array_keys($languages) as $l) {
            $homes[$l] = Locales::path($l, '/');
        }
        $multi = count($languages) > 1;
        $out = [];
        foreach ($languages as $l => $lastmod) {
            $out[] = ['loc' => $homes[$l], 'lastmod' => $lastmod] + ($multi ? ['alternates' => $homes] : []);
        }
        if ($tags) {
            $indexes = [];
            foreach (array_keys($languages) as $l) {
                $indexes[$l] = Locales::path($l, '/tags');
            }
            foreach (array_keys($languages) as $l) {
                $out[] = ['loc' => $indexes[$l], 'lastmod' => $l === Locales::DEFAULT ? max(array_column($tags, 'lastmod')) : $languages[$l]]
                    + ($multi ? ['alternates' => $indexes] : []);
            }
        }
        foreach ($tags as $t) {
            $out[] = ['loc' => '/tags/' . rawurlencode($t['slug']), 'lastmod' => $t['lastmod']];
        }
        foreach ($authors->withPosts() as $a) {
            $out[] = ['loc' => '/authors/' . rawurlencode($a['slug']), 'lastmod' => $a['lastmod']];
        }
        foreach ($postEntries as $p) {
            $versions = [Locales::DEFAULT => ['slug' => $p['slug'], 'lastmod' => $p['lastmod']]] + $p['translations'];
            $paths = [];
            foreach ($versions as $l => $v) {
                $paths[$l] = Locales::prefix($l) . '/posts/' . rawurlencode($v['slug']);
            }
            foreach ($versions as $l => $v) {
                $out[] = ['loc' => $paths[$l], 'lastmod' => $v['lastmod']] + (count($versions) > 1 ? ['alternates' => $paths] : []);
            }
        }
        return $out;
    }

    /** @param list<array{loc: string, lastmod: string, alternates?: array<string, string>}> $entries */
    public static function urlset(string $baseUrl, array $entries): string
    {
        $xhtml = array_filter($entries, static fn (array $e): bool => isset($e['alternates'])) !== [];
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"" . self::NS . '"' . ($xhtml ? ' xmlns:xhtml="' . self::XHTML . '"' : '') . ">\n";
        foreach ($entries as $e) {
            $out .= '  <url><loc>' . Feed::escape($baseUrl . $e['loc']) . '</loc>' . self::lastmod($e['lastmod']);
            foreach ($e['alternates'] ?? [] as $l => $path) {
                $out .= "\n    <xhtml:link rel=\"alternate\" hreflang=\"$l\" href=\"" . Feed::escape($baseUrl . $path) . '"/>';
            }
            if (isset($e['alternates'][Locales::DEFAULT])) {
                $out .= "\n    <xhtml:link rel=\"alternate\" hreflang=\"x-default\" href=\"" . Feed::escape($baseUrl . $e['alternates'][Locales::DEFAULT]) . "\"/>\n  ";
            }
            $out .= "</url>\n";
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
