<?php

namespace App\Controllers;

use App\Models\Post;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** GET /feed.xml — RSS 2.0 with the 20 newest posts */
class FeedController
{
    public function rss(Request $r): Response
    {
        $base = rtrim(getenv('APP_URL') ?: 'http://' . ($r->header('host') ?? 'localhost:8080'), '/');
        $items = '';
        foreach (Post::live()->limit(20)->get() as $post) {
            $link = "$base/posts/{$post->slug}";
            $items .= "    <item>\n"
                . '      <title>' . self::x($post->title) . "</title>\n"
                . "      <link>$link</link>\n"
                . "      <guid>$link</guid>\n"
                . '      <pubDate>' . gmdate('D, d M Y H:i:s', $post->date()) . " GMT</pubDate>\n"
                . '      <description>' . self::x($post->html()) . "</description>\n"
                . "    </item>\n";
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\">\n  <channel>\n"
            . "    <title>__APP_TITLE__</title>\n    <link>$base/</link>\n    <description>Posts from __APP_TITLE__</description>\n"
            . $items . "  </channel>\n</rss>\n";
        return new Response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES);
    }
}
