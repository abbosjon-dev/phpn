<?php

declare(strict_types=1);

namespace Blog;

/**
 * The words of a search query, and the marked-up result text: highlight() and snippet() escape everything and wrap
 * each word that starts with a searched word in <mark> — the same prefix rule as the search itself ("compil" marks
 * "compiler"). Used for FTS5, LIKE and ILIKE results alike.
 */
final class Search
{
    /** at most this many words of a query are used */
    public const MAX_WORDS = 8;

    /** @return list<string> the lower-case words of a query (letters and digits; everything else separates them) */
    public static function words(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [];
        return array_slice(array_values(array_unique(array_filter($words, static fn (string $w): bool => $w !== ''))), 0, self::MAX_WORDS);
    }

    /** $text escaped, every word starting with one of $words in <mark> */
    public static function highlight(string $text, array $words): string
    {
        $pattern = self::pattern($words);
        if ($pattern === null) {
            return self::e($text);
        }
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        foreach ($parts as $i => $part) {
            $out .= $i % 2 === 1 ? '<mark>' . self::e($part) . '</mark>' : self::e($part);
        }
        return $out;
    }

    /**
     * About $length characters of $text around the first match, cut at spaces, with "…" where text was left out;
     * escaped and highlighted. Without a match: the beginning of the text.
     */
    public static function snippet(string $text, array $words, int $length = 240): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $length) {
            return self::highlight($text, $words);
        }
        $pattern = self::pattern($words);
        $at = $pattern !== null && preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) ? mb_strlen(substr($text, 0, $m[1][1])) : 0;
        // a match near the beginning: start at the beginning; otherwise a third of the snippet before it
        $start = $at < $length * 0.6 ? 0 : max(0, min($at - (int)($length / 3), mb_strlen($text) - $length));
        $cut = mb_substr($text, $start, $length);
        if ($start > 0 && ($space = mb_strpos($cut, ' ')) !== false && $space < 30) {
            $cut = mb_substr($cut, $space + 1); // do not start in the middle of a word
        }
        $end = $start + $length < mb_strlen($text);
        if ($end && ($space = mb_strrpos($cut, ' ')) !== false && $space > mb_strlen($cut) - 30) {
            $cut = mb_substr($cut, 0, $space);
        }
        return ($start > 0 ? '… ' : '') . self::highlight(rtrim($cut, ' ,;:'), $words) . ($end ? ' …' : '');
    }

    /** one regex for all words: a word start (not after a letter or digit), the word, the rest of that word */
    private static function pattern(array $words): ?string
    {
        $alts = array_map(static fn (string $w): string => preg_quote($w, '/'), array_filter($words, static fn ($w): bool => is_string($w) && $w !== ''));
        if (!$alts) {
            return null;
        }
        usort($alts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a)); // the longest first
        return '/(?<![\p{L}\p{N}])((?:' . implode('|', $alts) . ')[\p{L}\p{N}]*)/iu';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
