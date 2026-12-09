<?php

declare(strict_types=1);

namespace Blog;

/**
 * A small, safe Markdown renderer: headings (with anchors), paragraphs, **bold**, *italic*, ~~strike~~, `code`,
 * links, images, ordered and unordered lists, block quotes, fenced code blocks and horizontal rules.
 *
 * Raw HTML is escaped, and links/images only accept http(s), mailto and relative targets, so post bodies and
 * comments cannot inject markup or scripts.
 */
final class Markdown
{
    public static function toHtml(string $text): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        return implode("\n", self::blocks($lines));
    }

    /** plain-text summary: the first paragraph without Markdown syntax, cut at a word boundary */
    public static function excerpt(string $text, int $length = 180): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string)preg_replace('/^```.*?^```/ms', '', $text);
        $para = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $block) {
            $block = trim($block);
            if ($block !== '' && !preg_match('/^(#|>|---|\*\*\*|!\[)/', $block)) {
                $para = $block;
                break;
            }
        }
        $plain = self::plain($para);
        if (mb_strlen($plain) <= $length) {
            return $plain;
        }
        $cut = mb_substr($plain, 0, $length);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > $length / 2 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
    }

    /** Markdown inline syntax removed (for excerpts, feeds and search snippets) */
    public static function plain(string $text): string
    {
        $text = (string)preg_replace('/!\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string)preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
        $text = (string)preg_replace('/(\*\*|__|~~|`|\*|_)(.+?)\1/', '$2', $text);
        $text = (string)preg_replace('/^\s*([-*+]|\d+[.)]|#{1,6}|>)\s+/m', '', $text);
        return trim((string)preg_replace('/\s+/', ' ', $text));
    }

    /** anchor id for a heading: "Hello, World!" -> "hello-world" */
    public static function anchor(string $text): string
    {
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(self::plain($text))), '-');
    }

    /**
     * @param list<string> $lines
     * @return list<string> HTML blocks
     */
    private static function blocks(array $lines): array
    {
        $out = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }
            // fenced code block
            if (preg_match('/^\s*(```|~~~)\s*([\w+-]*)\s*$/', $line, $m)) {
                $code = [];
                $i++;
                while ($i < $n && !preg_match('/^\s*' . preg_quote($m[1], '/') . '\s*$/', $lines[$i])) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++; // closing fence
                $class = $m[2] !== '' ? ' class="language-' . self::e($m[2]) . '"' : '';
                $out[] = "<pre><code$class>" . self::e(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $level = strlen($m[1]);
                $id = self::anchor($m[2]);
                $out[] = "<h$level" . ($id !== '' ? " id=\"$id\"" : '') . '>' . self::inline($m[2]) . "</h$level>";
                $i++;
                continue;
            }
            if (preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line)) {
                $out[] = '<hr>';
                $i++;
                continue;
            }
            if (preg_match('/^\s{0,3}>/', $line)) {
                $quote = [];
                while ($i < $n && preg_match('/^\s{0,3}>\s?(.*)$/', $lines[$i], $m)) {
                    $quote[] = $m[1];
                    $i++;
                }
                $out[] = "<blockquote>\n" . implode("\n", self::blocks($quote)) . "\n</blockquote>";
                continue;
            }
            if (preg_match('/^\s{0,3}([-*+]|\d{1,9}[.)])\s+/', $line, $m)) {
                $ordered = ctype_digit($m[1][0]);
                $items = [];
                while ($i < $n) {
                    $l = $lines[$i];
                    $marker = $ordered ? '\d{1,9}[.)]' : '[-*+]';
                    if (preg_match('/^\s{0,3}' . $marker . '\s+(.*)$/', $l, $im)) {
                        $items[] = [$im[1]];
                    } elseif ($items && trim($l) !== '' && preg_match('/^\s{2,}(\S.*)$/', $l, $im)) {
                        $items[count($items) - 1][] = $im[1]; // continuation line of the last item
                    } else {
                        break;
                    }
                    $i++;
                }
                $tag = $ordered ? 'ol' : 'ul';
                $start = $ordered && (int)$m[1] !== 1 ? ' start="' . (int)$m[1] . '"' : '';
                $html = "<$tag$start>";
                foreach ($items as $item) {
                    $html .= "\n<li>" . self::inline(implode(' ', $item)) . '</li>';
                }
                $out[] = $html . "\n</$tag>";
                continue;
            }
            // paragraph: up to a blank line or the start of another block
            $para = [];
            while ($i < $n && trim($lines[$i]) !== ''
                && !preg_match('/^(\s*(```|~~~)|#{1,6}\s|\s{0,3}>|\s{0,3}([-*+]|\d{1,9}[.)])\s+|\s{0,3}([-*_])(\s*\4){2,}\s*$)/', $lines[$i])) {
                $para[] = $lines[$i];
                $i++;
            }
            if (!$para) { // a line no rule above took (e.g. "-" alone): keep it as text
                $para[] = $lines[$i];
                $i++;
            }
            $text = '';
            foreach ($para as $k => $p) {
                $hardBreak = str_ends_with($p, '  ') && $k < count($para) - 1;
                $text .= self::inline(trim($p)) . ($k < count($para) - 1 ? ($hardBreak ? "<br>\n" : "\n") : '');
            }
            $out[] = "<p>$text</p>";
        }
        return $out;
    }

    /** inline Markdown of one block (escaped first, then the syntax is turned into tags) */
    private static function inline(string $text): string
    {
        $codes = [];
        $text = (string)preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
            $codes[] = '<code>' . self::e($m[1]) . '</code>';
            return "\x01" . (count($codes) - 1) . "\x02";
        }, $text);
        $text = self::e($text);
        $text = (string)preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;(.*?)&quot;)?\)/', static function (array $m): string {
            $title = isset($m[3]) && $m[3] !== '' ? ' title="' . $m[3] . '"' : '';
            return '<img src="' . self::url($m[2]) . '" alt="' . $m[1] . "\"$title loading=\"lazy\">";
        }, $text);
        $text = (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $url = self::url($m[2]);
            $external = preg_match('#^https?://#', $url) ? ' rel="nofollow noopener"' : '';
            return "<a href=\"$url\"$external>{$m[1]}</a>";
        }, $text);
        $text = (string)preg_replace('/\*\*(.+?)\*\*|__(.+?)__/', '<strong>$1$2</strong>', $text);
        $text = (string)preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])|(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/', '<em>$1$2</em>', $text);
        $text = (string)preg_replace('/~~(.+?)~~/', '<del>$1</del>', $text);
        return (string)preg_replace_callback('/\x01(\d+)\x02/', static fn (array $m): string => $codes[(int)$m[1]], $text);
    }

    /** a link target that is safe to put in href/src (already HTML-escaped); anything else becomes "#" */
    private static function url(string $url): string
    {
        $decoded = html_entity_decode($url, ENT_QUOTES);
        if (preg_match('#^(https?://|mailto:|/|\#|\./|\.\./)#i', $decoded) || !preg_match('#^[a-z][a-z0-9+.-]*:#i', $decoded)) {
            return $url;
        }
        return '#';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
