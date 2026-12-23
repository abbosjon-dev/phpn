<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Encrypter;
use Phpn\MailMessage;

/**
 * The e-mail notifications (sent with Mailer, only when MAIL_DRIVER is set):
 *
 *   - the post's author, about every new comment (held or shown), unless they wrote it or turned it off
 *   - the admins, about comments held for moderation (each can turn it off; not the post's author when the mail
 *     above went to them)
 *   - the commenter, when their comment is approved, if they ticked the box and gave an address
 *
 * Every message has a text and an HTML part, an unsubscribe link (also as List-Unsubscribe with one-click POST,
 * RFC 8058) carrying a token signed with APP_KEY, and, for the blog's users, a link to their notification settings.
 * Messages to admins are in English; the commenter gets theirs in the language the comment was written in.
 */
final class Notifier
{
    /** the kinds of mail one can unsubscribe from */
    public const KINDS = ['comments', 'moderation', 'approved'];
    private const PURPOSE = 'unsubscribe';

    public function __construct(private Database $db, private Mailer $mailer, private Encrypter $encrypter, private string $site)
    {
    }

    /**
     * A new comment was stored.
     * @param array{author: string, email: string, body: string} $comment the validated input
     * @param ?string $reason why it is held (Moderation::decide())
     * @param ?int $commenterId the signed-in user who wrote it (no mail to oneself)
     * @return int the messages sent or queued
     */
    public function commentPosted(Post $post, int $commentId, array $comment, string $status, ?string $reason, string $baseUrl, ?int $commenterId = null): int
    {
        if (!$this->mailer->enabled() || $status === Comments::SPAM) {
            return 0;
        }
        return $this->inLocale('en', function () use ($post, $commentId, $comment, $status, $reason, $baseUrl, $commenterId): int {
            $sent = 0;
            $held = $status === Comments::PENDING;
            $author = $this->db->one('SELECT u.id, u.email, u.name, u.notify_comments FROM posts p JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$post->id]);
            $from = $comment['email'] !== '' ? "{$comment['author']} <{$comment['email']}>" : $comment['author'];
            $queue = "$baseUrl/admin/comments?status=pending";
            $authorMailed = false;
            if ($author !== null && (int)$author['id'] !== $commenterId && (int)$author['notify_comments'] === 1) {
                $action = $held ? t('mail.comment_held') . "\n" . t('mail.comment_moderate', url: $queue) : t('mail.comment_live', url: "$baseUrl/posts/{$post->slug}#comment-$commentId");
                $m = $this->message((string)$author['email'], (string)$author['name'], 'comments', $baseUrl, true,
                    t($held ? 'mail.comment_subject_held' : 'mail.comment_subject', title: $post->title, site: $this->site),
                    t('mail.comment_intro', author: $from, title: $post->title), $comment['body'], $action,
                    $held ? [t('mail.button_moderate'), $queue] : [t('mail.button_read'), "$baseUrl/posts/{$post->slug}#comment-$commentId"]);
                $this->replyTo($m, $comment);
                $authorMailed = $this->mailer->send($m);
                $sent += (int)$authorMailed;
            }
            if ($held) {
                $admins = $this->db->all('SELECT id, email, name FROM users WHERE notify_moderation = 1 ORDER BY id');
                foreach ($admins as $a) {
                    // the post's author already heard about it (unless they turned that mail off)
                    if (($authorMailed && (int)$a['id'] === (int)$author['id']) || (int)$a['id'] === $commenterId) {
                        continue;
                    }
                    $m = $this->message((string)$a['email'], (string)$a['name'], 'moderation', $baseUrl, true,
                        t('mail.held_subject', title: $post->title, site: $this->site),
                        t('mail.held_intro', author: $from, title: $post->title) . ' ' . t('mail.held_reason_' . ($reason ?? 'all')), $comment['body'],
                        t('mail.comment_moderate', url: $queue), [t('mail.button_moderate'), $queue]);
                    $this->replyTo($m, $comment);
                    $sent += (int)$this->mailer->send($m);
                }
            }
            return $sent;
        }, 0);
    }

    /**
     * A comment was approved by an admin: its writer gets an e-mail when they asked for one. Returns whether a
     * message was sent or queued.
     */
    public function commentApproved(int $commentId, string $baseUrl): bool
    {
        if (!$this->mailer->enabled()) {
            return false;
        }
        $c = $this->db->one('SELECT c.id, c.author, c.email, c.body, c.notify, c.locale, p.title, p.slug FROM comments c JOIN posts p ON p.id = c.post_id
            WHERE c.id = ? AND c.status = ?', [$commentId, Comments::APPROVED]);
        if ($c === null || (int)$c['notify'] !== 1 || (string)$c['email'] === '' || $this->unsubscribed((string)$c['email'], 'approved')) {
            return false;
        }
        // asked once: approving the comment again later (after "spam") sends nothing more
        $this->db->run('UPDATE comments SET notify = 0 WHERE id = ?', [$commentId]);
        $url = "$baseUrl/posts/" . rawurlencode((string)$c['slug']) . "#comment-$commentId";
        return $this->inLocale(in_array($c['locale'], ['en', 'uz'], true) ? (string)$c['locale'] : 'en', function () use ($c, $url, $baseUrl): bool {
            $m = $this->message((string)$c['email'], (string)$c['author'], 'approved', $baseUrl, false,
                t('mail.approved_subject', title: (string)$c['title'], site: $this->site),
                t('mail.approved_intro', name: (string)$c['author'], title: (string)$c['title']), (string)$c['body'],
                t('mail.comment_live', url: $url), [t('mail.button_read'), $url]);
            return $this->mailer->send($m);
        }, false);
    }

    // ---- unsubscribing

    /** the token of an unsubscribe link: the kind and the address, signed with APP_KEY */
    public function token(string $kind, string $email): string
    {
        return $this->encrypter->sign($kind . ':' . mb_strtolower(trim($email)), self::PURPOSE);
    }

    /** @return ?array{string, string} [kind, address] of a valid token */
    public function parseToken(string $token): ?array
    {
        $value = $this->encrypter->unsign($token, self::PURPOSE);
        if ($value === null || !str_contains($value, ':')) {
            return null;
        }
        [$kind, $email] = explode(':', $value, 2);
        return in_array($kind, self::KINDS, true) && $email !== '' ? [$kind, $email] : null;
    }

    public function unsubscribeUrl(string $baseUrl, string $kind, string $email): string
    {
        return "$baseUrl/unsubscribe?token=" . rawurlencode($this->token($kind, $email));
    }

    /** stops one kind of mail to an address (a user's setting too, when it is a user's address) */
    public function unsubscribe(string $kind, string $email): void
    {
        $email = mb_strtolower(trim($email));
        $this->db->run('INSERT INTO mail_unsubscribes (email, kind, created_at) VALUES (?, ?, ?) ON CONFLICT (email, kind) DO NOTHING', [$email, $kind, Database::now()]);
        if ($kind === 'comments' || $kind === 'moderation') {
            $this->db->run("UPDATE users SET notify_$kind = 0 WHERE LOWER(email) = ?", [$email]);
        }
    }

    public function unsubscribed(string $email, string $kind): bool
    {
        return $this->db->value('SELECT 1 FROM mail_unsubscribes WHERE email = ? AND kind = ?', [mb_strtolower(trim($email)), $kind]) !== null;
    }

    // ---- a user's settings (Admin, Notifications)

    /** @return array{comments: bool, moderation: bool} */
    public function preferences(int $userId): array
    {
        $r = $this->db->one('SELECT notify_comments, notify_moderation FROM users WHERE id = ?', [$userId]) ?? [];
        return ['comments' => (int)($r['notify_comments'] ?? 0) === 1, 'moderation' => (int)($r['notify_moderation'] ?? 0) === 1];
    }

    /** turning a kind on again also forgets an earlier unsubscribe of that address */
    public function savePreferences(int $userId, bool $comments, bool $moderation): void
    {
        $this->db->run('UPDATE users SET notify_comments = ?, notify_moderation = ? WHERE id = ?', [(int)$comments, (int)$moderation, $userId]);
        $email = (string)$this->db->value('SELECT email FROM users WHERE id = ?', [$userId]);
        foreach (['comments' => $comments, 'moderation' => $moderation] as $kind => $on) {
            if ($on) {
                $this->db->run('DELETE FROM mail_unsubscribes WHERE email = ? AND kind = ?', [mb_strtolower($email), $kind]);
            } else {
                $this->db->run('INSERT INTO mail_unsubscribes (email, kind, created_at) VALUES (?, ?, ?) ON CONFLICT (email, kind) DO NOTHING', [mb_strtolower($email), $kind, Database::now()]);
            }
        }
    }

    // ---- the messages

    /**
     * A notification: intro, the quoted comment, what to do, a button; the footer says why it came and how to stop it.
     * @param array{string, string} $button [label, URL]
     */
    private function message(string $to, string $name, string $kind, string $baseUrl, bool $user, string $subject, string $intro, string $quote, string $action, array $button): MailMessage
    {
        $unsubscribe = $this->unsubscribeUrl($baseUrl, $kind, $to);
        $prefs = "$baseUrl/admin/notifications";
        $why = t("mail.why_$kind", site: $this->site);
        $text = $intro . "\n\n" . self::quote($quote) . "\n\n" . $action . "\n\n-- \n" . $why . "\n" . t('mail.unsubscribe', url: $unsubscribe) . "\n"
            . ($user ? t('mail.preferences', url: $prefs) . "\n" : '');
        $m = (new MailMessage())->to($to, $name)->subject($subject)->text($text)->html(self::html($this->site, $baseUrl, $subject, $intro, $quote, $button,
            $why, $unsubscribe, $user ? $prefs : null));
        $m->header('List-Unsubscribe', "<$unsubscribe>");
        $m->header('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        $m->header('Auto-Submitted', 'auto-generated');
        return $m;
    }

    /** @param array{author: string, email: string} $comment */
    private function replyTo(MailMessage $m, array $comment): void
    {
        if ($comment['email'] === '') {
            return;
        }
        try {
            $m->replyTo($comment['email'], $comment['author']);
        } catch (\Throwable) {
            // an address the mail library does not accept: no Reply-To
        }
    }

    /** the HTML part: escaped text in a small layout with inline styles (mail programs ignore style sheets) */
    public static function html(string $site, string $baseUrl, string $subject, string $intro, string $quote, array $button, string $why, string $unsubscribe, ?string $prefs): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = implode('<br>', array_map($e, explode("\n", $quote)));
        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . $e($subject) . '</title></head>'
            . '<body style="margin:0;padding:24px;background:#f4f1ea;font:16px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;color:#1d1b16">'
            . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:10px;padding:28px;border:1px solid #e6e0d4">'
            . '<p style="margin:0 0 18px;font-weight:700;color:#b4471f"><a href="' . $e($baseUrl) . '/" style="color:#b4471f;text-decoration:none">✶ ' . $e($site) . '</a></p>'
            . '<h1 style="font-size:20px;line-height:1.3;margin:0 0 12px">' . $e($subject) . '</h1>'
            . '<p style="margin:0 0 12px">' . $e($intro) . '</p>'
            . '<blockquote style="margin:0 0 20px;padding:12px 16px;background:#faf8f3;border-left:4px solid #b4471f;border-radius:4px">' . $lines . '</blockquote>'
            . '<p style="margin:0 0 24px"><a href="' . $e($button[1]) . '" style="display:inline-block;background:#b4471f;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600">'
            . $e($button[0]) . '</a></p>'
            . '<p style="margin:0;font-size:13px;color:#6b665c">' . $e($why) . ' <a href="' . $e($unsubscribe) . '" style="color:#6b665c">' . $e(t('mail.unsubscribe_link')) . '</a>'
            . ($prefs !== null ? ' · <a href="' . $e($prefs) . '" style="color:#6b665c">' . $e(t('mail.preferences_link')) . '</a>' : '') . '</p>'
            . '</div></body></html>';
    }

    /** "> " before every line */
    private static function quote(string $text): string
    {
        return implode("\n", array_map(static fn (string $l): string => rtrim("> $l"), explode("\n", $text)));
    }

    /**
     * @template T
     * @param \Closure(): T $fn
     * @param T $fallback the result when $fn throws (a mail problem never fails the request)
     * @return T
     */
    private function inLocale(string $locale, \Closure $fn, mixed $fallback): mixed
    {
        $before = locale();
        locale($locale);
        try {
            return $fn();
        } catch (\Throwable $e) {
            fwrite(STDERR, 'notification: ' . get_class($e) . ' — ' . $e->getMessage() . "\n");
            return $fallback;
        } finally {
            locale($before);
        }
    }
}
