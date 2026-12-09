<?php

declare(strict_types=1);

namespace Blog;

/** RSS 2.0 of the newest posts. */
final class Feed
{
    /** @param list<Post> $posts */
    public static function rss(string $title, string $baseUrl, array $posts): string
    {
        $x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $date = static fn (string $stored): string => gmdate(DATE_RSS, (int)strtotime($stored . ' UTC'));
        $updated = $posts ? $date($posts[0]->date()) : gmdate(DATE_RSS);
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\">\n<channel>\n"
            . "  <title>{$x($title)}</title>\n"
            . "  <link>{$x($baseUrl)}/</link>\n"
            . "  <description>{$x(t('feed.description', title: $title))}</description>\n"
            . "  <language>" . locale() . "</language>\n"
            . "  <lastBuildDate>$updated</lastBuildDate>\n"
            . "  <atom:link href=\"{$x($baseUrl)}/feed.xml\" rel=\"self\" type=\"application/rss+xml\"/>\n";
        foreach ($posts as $post) {
            $url = "$baseUrl/posts/{$post->slug}";
            $out .= "  <item>\n"
                . "    <title>{$x($post->title)}</title>\n"
                . "    <link>{$x($url)}</link>\n"
                . "    <guid isPermaLink=\"true\">{$x($url)}</guid>\n"
                . "    <pubDate>{$date($post->date())}</pubDate>\n";
            foreach ($post->tags as $tag) {
                $out .= "    <category>{$x($tag['name'])}</category>\n";
            }
            $out .= "    <description>{$x($post->html())}</description>\n  </item>\n";
        }
        return $out . "</channel>\n</rss>\n";
    }
}
