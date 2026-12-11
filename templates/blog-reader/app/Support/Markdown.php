<?php

namespace App\Support;

/**
 * A small Markdown renderer: headings (#), paragraphs, **bold**, *italic*, `code`, [links](url), ![images](url),
 * lists (- item, 1. item), > quotes, ``` code blocks and --- rules. Raw HTML is escaped, link URLs are limited to
 * http(s), mailto and relative paths.
 *
 *   Markdown::toHtml($post->body)       // server: HTML for views/web
 *   Markdown::blocks($post->body)       // app: a list of blocks drawn with widgets (views/components/Markdown.tpl)
 */
final class Markdown
{
    /** @return list<array{type: string, text: string, level: int, items: list<string>, ordered: bool}> */
    public static function blocks(string $md): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $md));
        $blocks = [];
        $para = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $line = $lines[$i];
            $trim = trim($line);
            $kind = self::kind($trim);
            if ($kind !== 'text' && $para) {
                $blocks[] = self::block('paragraph', implode(' ', $para));
                $para = [];
            }
            if ($kind === 'blank') {
                $i++;
            } elseif ($kind === 'fence') {
                $code = [];
                $i++;
                while ($i < $n && !str_starts_with(trim($lines[$i]), '```')) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++;
                $b = self::block('code', implode("\n", $code));
                $b['lang'] = trim(substr($trim, 3));
                $blocks[] = $b;
            } elseif ($kind === 'heading') {
                $level = strlen($trim) - strlen(ltrim($trim, '#'));
                $b = self::block('heading', trim(substr($trim, $level)));
                $b['level'] = $level;
                $blocks[] = $b;
                $i++;
            } elseif ($kind === 'hr') {
                $blocks[] = self::block('hr', '');
                $i++;
            } elseif ($kind === 'quote') {
                $quote = [];
                while ($i < $n && str_starts_with(trim($lines[$i]), '>')) {
                    $quote[] = trim(substr(trim($lines[$i]), 1));
                    $i++;
                }
                $blocks[] = self::block('quote', implode(' ', $quote));
            } elseif ($kind === 'ul' || $kind === 'ol') {
                $items = [];
                while ($i < $n && self::kind(trim($lines[$i])) === $kind) {
                    $items[] = (string)preg_replace('/^(?:[-*+]|\d+[.)])\s+/', '', trim($lines[$i]));
                    $i++;
                }
                $b = self::block('list', '');
                $b['items'] = $items;
                $b['ordered'] = $kind === 'ol';
                $blocks[] = $b;
            } else {
                $para[] = $trim;
                $i++;
            }
        }
        if ($para) {
            $blocks[] = self::block('paragraph', implode(' ', $para));
        }
        return $blocks;
    }

    public static function toHtml(string $md): string
    {
        $out = [];
        foreach (self::blocks($md) as $b) {
            $out[] = match ($b['type']) {
                'heading' => "<h{$b['level']}>" . self::inline($b['text']) . "</h{$b['level']}>",
                'code' => '<pre><code' . ($b['lang'] !== '' ? ' class="language-' . self::e($b['lang']) . '"' : '') . '>'
                    . self::e($b['text']) . '</code></pre>',
                'hr' => '<hr>',
                'quote' => '<blockquote><p>' . self::inline($b['text']) . '</p></blockquote>',
                'list' => self::listHtml($b['items'], $b['ordered']),
                default => '<p>' . self::inline($b['text']) . '</p>',
            };
        }
        return implode("\n", $out);
    }

    /** inline markup of one line: the text is escaped first, `code` spans are left alone */
    public static function inline(string $text): string
    {
        $parts = preg_split('/(`[^`]+`)/', self::e($text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = '';
        foreach ($parts as $k => $part) {
            if ($k % 2 === 1) {
                $out .= '<code>' . substr($part, 1, -1) . '</code>';
                continue;
            }
            $part = (string)preg_replace('/!\[([^\]]*)\]\(((?:https?:\/\/|\/)[^)\s]*)\)/', '<img src="$2" alt="$1">', $part);
            $part = (string)preg_replace('/\[([^\]]+)\]\(((?:https?:\/\/|mailto:|\/|#)[^)\s]*)\)/', '<a href="$2">$1</a>', $part);
            $part = (string)preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $part);
            $part = (string)preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $part);
            $out .= $part;
        }
        return $out;
    }

    /** the text without inline markup (app widgets, excerpts, RSS descriptions) */
    public static function plain(string $text): string
    {
        $text = (string)preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string)preg_replace('/(\*\*|`)(.+?)\1/', '$2', $text);
        return (string)preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/', '$1', $text);
    }

    /** the first paragraph as plain text, at most $max characters */
    public static function excerpt(string $md, int $max = 160): string
    {
        foreach (self::blocks($md) as $b) {
            if ($b['type'] === 'paragraph') {
                $text = self::plain($b['text']);
                return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
            }
        }
        return '';
    }

    private static function kind(string $trim): string
    {
        return match (true) {
            $trim === '' => 'blank',
            str_starts_with($trim, '```') => 'fence',
            (bool)preg_match('/^#{1,6}\s/', $trim) => 'heading',
            (bool)preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trim) => 'hr',
            str_starts_with($trim, '>') => 'quote',
            (bool)preg_match('/^[-*+]\s+/', $trim) => 'ul',
            (bool)preg_match('/^\d+[.)]\s+/', $trim) => 'ol',
            default => 'text',
        };
    }

    private static function block(string $type, string $text): array
    {
        return ['type' => $type, 'text' => $text, 'level' => 0, 'items' => [], 'ordered' => false, 'lang' => ''];
    }

    private static function listHtml(array $items, bool $ordered): string
    {
        $tag = $ordered ? 'ol' : 'ul';
        $html = "<$tag>";
        foreach ($items as $item) {
            $html .= '<li>' . self::inline($item) . '</li>';
        }
        return $html . "</$tag>";
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES);
    }
}
