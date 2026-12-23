<?php

declare(strict_types=1);

namespace Blog;

/**
 * Which new comments wait for approval (Admin, Comments, Settings; stored in `settings`):
 *
 *   all     every comment waits (the default with COMMENT_MODERATION=1)
 *   first   comments from an e-mail address without an approved comment wait; the others are shown at once
 *   links   comments with more than N web addresses wait
 *   off     every comment is shown at once (the default with COMMENT_MODERATION=0)
 *
 * And a word blocklist (one word or phrase a line, letter case ignored, whole words only): a comment with one of
 * them in its name, e-mail address or text goes straight to spam, whatever the mode. Comments of signed-in admins
 * are always approved.
 */
final class Moderation
{
    public const ALL = 'all';
    public const FIRST = 'first';
    public const LINKS = 'links';
    public const OFF = 'off';
    public const MODES = [self::ALL, self::FIRST, self::LINKS, self::OFF];
    /** the default N of "links" */
    public const DEFAULT_LINKS = 2;
    public const MAX_LINKS = 50;
    /** blocklist limits: entries, characters an entry */
    public const MAX_WORDS = 500;
    public const MAX_WORD_LENGTH = 100;

    public function __construct(private Settings $settings, private Database $db, private bool $defaultHold = true)
    {
    }

    /** @return array{mode: string, links: int, blocklist: list<string>} */
    public function settings(): array
    {
        $mode = (string)$this->settings->get('moderation_mode', $this->defaultHold ? self::ALL : self::OFF);
        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : self::ALL,
            'links' => max(0, min(self::MAX_LINKS, (int)$this->settings->get('moderation_links', (string)self::DEFAULT_LINKS))),
            'blocklist' => self::words((string)$this->settings->get('moderation_blocklist', '')),
        ];
    }

    /**
     * Validates and stores the settings form (mode, links, blocklist).
     * @return array<string, string> messages per field; empty when saved
     */
    public function save(array $input): array
    {
        $errors = [];
        $mode = (string)($input['mode'] ?? '');
        if (!in_array($mode, self::MODES, true)) {
            $errors['mode'] = t('moderation_settings.bad_mode');
        }
        $links = trim((string)($input['links'] ?? ''));
        if (!ctype_digit($links) || (int)$links > self::MAX_LINKS) {
            $errors['links'] = t('moderation_settings.bad_links', n: self::MAX_LINKS);
        }
        $words = self::words((string)($input['blocklist'] ?? ''));
        if (count($words) > self::MAX_WORDS) {
            $errors['blocklist'] = t('moderation_settings.too_many_words', n: self::MAX_WORDS);
        } elseif (array_filter($words, static fn (string $w): bool => mb_strlen($w) > self::MAX_WORD_LENGTH)) {
            $errors['blocklist'] = t('moderation_settings.word_too_long', n: self::MAX_WORD_LENGTH);
        }
        if ($errors) {
            return $errors;
        }
        $this->settings->set(['moderation_mode' => $mode, 'moderation_links' => (string)(int)$links, 'moderation_blocklist' => implode("\n", $words)]);
        return [];
    }

    /**
     * The status of a new comment and why: [approved|pending|spam, reason]; reason: null (approved), all, first,
     * links (held), blocklist (spam).
     * @param array{author: string, email: string, body: string} $comment
     * @return array{string, ?string}
     */
    public function decide(array $comment, bool $admin = false): array
    {
        if ($admin) {
            return [Comments::APPROVED, null];
        }
        $s = $this->settings();
        if (self::blocked($s['blocklist'], $comment['author'] . "\n" . $comment['email'] . "\n" . $comment['body']) !== null) {
            return [Comments::SPAM, 'blocklist'];
        }
        $held = match ($s['mode']) {
            self::ALL => true,
            self::FIRST => !$this->knownCommenter($comment['email']),
            self::LINKS => self::countLinks($comment['body']) > $s['links'],
            default => false,
        };
        return $held ? [Comments::PENDING, $s['mode']] : [Comments::APPROVED, null];
    }

    /** whether an approved comment with this e-mail address exists (no address: never known) */
    public function knownCommenter(string $email): bool
    {
        $email = mb_strtolower(trim($email));
        return $email !== '' && $this->db->value('SELECT 1 FROM comments WHERE LOWER(email) = ? AND status = ? LIMIT 1', [$email, Comments::APPROVED]) !== null;
    }

    /** the web addresses in a comment: http(s):// and www. */
    public static function countLinks(string $text): int
    {
        return (int)preg_match_all('~\bhttps?://\S|(?<![\w.@/])www\.[^\s.]+\.\S~i', $text);
    }

    /**
     * The first blocklist entry in $text, or null. Whole words: "ham" blocks "ham" and "HAM!", not "hamster".
     * @param list<string> $words
     */
    public static function blocked(array $words, string $text): ?string
    {
        foreach ($words as $w) {
            if (preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($w, '/') . '(?![\p{L}\p{N}_])/iu', $text) === 1) {
                return $w;
            }
        }
        return null;
    }

    /** @return list<string> one entry a line, trimmed, inner spaces folded, empty lines and repeats (any letter case) left out */
    public static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $w = trim((string)preg_replace('/\s+/u', ' ', $line));
            if ($w !== '') {
                $out[mb_strtolower($w)] ??= $w;
            }
        }
        return array_values($out);
    }
}
