<?php

declare(strict_types=1);

namespace Blog;

/**
 * The feeds of the newest posts: RSS 2.0 (/feed.xml) and Atom 1.0 (/atom.xml). Every link is absolute (the post
 * HTML's own /uploads/... and /posts/... links too), every text is XML-escaped and characters XML does not allow
 * are dropped, so the feeds stay well-formed whatever a post contains.
 */
final class Feed
{
    /** posts in a feed */
    public const SIZE = 20;

    /** @param list<Post> $posts the newest last change of the posts (Unix time): lastBuildDate, <updated>, Last-Modified */
    public static function updated(array $posts): int
    {
        $times = array_map(static fn (Post $p): int => self::time(max($p->updatedAt, $p->date())), $posts);
        return $times ? max($times) : 0;
    }

    /**
     * @param list<Post> $posts
     * @param string $self the feed's own path; $home the page it belongs to (a tag's feed: /tags/{slug}/feed.xml, /tags/{slug})
     * @param ?string $language the language of the posts (/uz/feed.xml: uz); null: the interface's
     */
    public static function rss(string $title, string $baseUrl, array $posts, string $self = '/feed.xml', string $home = '/', ?string $language = null): string
    {
        $x = self::escape(...);
        $updated = gmdate(DATE_RSS, self::updated($posts) ?: time());
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n<channel>\n"
            . "  <title>{$x($title)}</title>\n"
            . "  <link>{$x($baseUrl . $home)}</link>\n"
            . "  <description>{$x(t('feed.description', title: $title))}</description>\n"
            . "  <language>" . ($language ?? locale()) . "</language>\n"
            . "  <lastBuildDate>$updated</lastBuildDate>\n"
            . "  <generator>phpn blog</generator>\n"
            . "  <atom:link href=\"{$x($baseUrl . $self)}\" rel=\"self\" type=\"application/rss+xml\"/>\n";
        foreach ($posts as $post) {
            $url = $baseUrl . $post->path();
            $out .= "  <item>\n"
                . "    <title>{$x($post->title)}</title>\n"
                . "    <link>{$x($url)}</link>\n"
                . "    <guid isPermaLink=\"true\">{$x($url)}</guid>\n"
                . "    <pubDate>" . gmdate(DATE_RSS, self::time($post->date())) . "</pubDate>\n"
                . ($post->author !== null ? "    <dc:creator>{$x($post->author)}</dc:creator>\n" : '');
            foreach ($post->tags as $tag) {
                $out .= "    <category>{$x($tag['name'])}</category>\n";
            }
            $out .= "    <description>{$x(self::absolute($post->html(), $baseUrl))}</description>\n  </item>\n";
        }
        return $out . "</channel>\n</rss>\n";
    }

    /** @param list<Post> $posts */
    public static function atom(string $title, string $baseUrl, array $posts, string $self = '/atom.xml', string $home = '/', ?string $language = null): string
    {
        $x = self::escape(...);
        $date = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
        $host = (string)(parse_url($baseUrl, PHP_URL_HOST) ?: 'localhost');
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<feed xmlns=\"http://www.w3.org/2005/Atom\" xml:lang=\"" . ($language ?? locale()) . "\">\n"
            . "  <title type=\"text\">{$x($title)}</title>\n"
            . "  <subtitle type=\"text\">{$x(t('feed.description', title: $title))}</subtitle>\n"
            . "  <link rel=\"alternate\" type=\"text/html\" href=\"{$x($baseUrl . $home)}\"/>\n"
            . "  <link rel=\"self\" type=\"application/atom+xml\" href=\"{$x($baseUrl . $self)}\"/>\n"
            . "  <id>{$x($baseUrl . ($home === '/' ? '/' : $home . '/'))}</id>\n"
            . "  <updated>{$date(self::updated($posts) ?: time())}</updated>\n"
            . "  <author><name>{$x($title)}</name></author>\n"
            . "  <generator>phpn blog</generator>\n";
        foreach ($posts as $post) {
            $url = $baseUrl . $post->path();
            // the id stays the same when the post's URL name changes (RFC 4151 tag URI); a translation has its own
            $id = "tag:$host," . substr($post->createdAt, 0, 10) . ":post-{$post->id}" . ($post->locale !== Locales::DEFAULT ? "-{$post->locale}" : '');
            $out .= "  <entry>\n"
                . "    <title type=\"text\">{$x($post->title)}</title>\n"
                . "    <link rel=\"alternate\" type=\"text/html\" href=\"{$x($url)}\"/>\n"
                . self::translationLinks($post, $baseUrl)
                . "    <id>{$x($id)}</id>\n"
                . "    <published>{$date(self::time($post->date()))}</published>\n"
                . "    <updated>{$date(self::time(max($post->updatedAt, $post->date())))}</updated>\n"
                . ($post->author !== null ? "    <author><name>{$x($post->author)}</name></author>\n" : '');
            foreach ($post->tags as $tag) {
                $out .= "    <category term=\"{$x($tag['slug'])}\" label=\"{$x($tag['name'])}\"/>\n";
            }
            $out .= "    <summary type=\"text\">{$x($post->excerpt())}</summary>\n"
                . "    <content type=\"html\">{$x(self::absolute($post->html(), $baseUrl))}</content>\n  </entry>\n";
        }
        return $out . "</feed>\n";
    }

    /** Atom links to the post's versions in the other languages (RFC 4287 4.2.7.4: hreflang) */
    private static function translationLinks(Post $post, string $baseUrl): string
    {
        $out = '';
        foreach ($post->alternatePaths() as $locale => $path) {
            if ($locale !== $post->locale) {
                $out .= "    <link rel=\"alternate\" type=\"text/html\" hreflang=\"$locale\" href=\"" . self::escape($baseUrl . $path) . "\"/>\n";
            }
        }
        return $out;
    }

    /** XML text: escaped, without the characters XML 1.0 does not allow (control characters, lone surrogates) */
    public static function escape(string $s): string
    {
        // ENT_SUBSTITUTE turns invalid UTF-8 into U+FFFD first, so the /u pattern always sees valid UTF-8
        $s = htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
    }

    /** site-relative href="/..." and src="/..." in post HTML made absolute (feed readers have no base URL) */
    public static function absolute(string $html, string $baseUrl): string
    {
        return (string)preg_replace('~\b(href|src)="/(?!/)~', '$1="' . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . '/', $html);
    }

    /** "2026-12-09 10:00:00" (UTC, as stored) -> Unix time */
    private static function time(string $stored): int
    {
        return (int)strtotime($stored . ' UTC');
    }
}
