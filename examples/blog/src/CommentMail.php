<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Mail;
use Phpn\MailMessage;

/**
 * The e-mail to a post's author about a new comment, sent with Phpn\Mail (MAIL_DRIVER: log, smtp; see
 * docs/server/mail.md). Only when MAIL_DRIVER is set; a failure is logged and never fails the comment.
 */
final class CommentMail
{
    public function __construct(private Database $db, private Config $config)
    {
    }

    /**
     * @param array{author: string, email: string, body: string} $comment the validated input
     * @param ?int $commenterId the signed-in user who wrote it (no mail to yourself)
     * @return ?MailMessage the message sent, or null (mail off, no author address, own comment, failure)
     */
    public function send(Post $post, int $commentId, array $comment, string $status, string $baseUrl, ?int $commenterId = null): ?MailMessage
    {
        if (!$this->config->mail) {
            return null;
        }
        $author = $this->db->one('SELECT u.id, u.email, u.name FROM posts p JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$post->id]);
        if ($author === null || (int)$author['id'] === $commenterId) {
            return null;
        }
        // the author reads it in English, whatever language the commenter's page was in
        $locale = locale();
        locale('en');
        try {
            $held = $status === Comments::PENDING;
            $from = $comment['email'] !== '' ? "{$comment['author']} <{$comment['email']}>" : $comment['author'];
            $text = t('mail.comment_intro', author: $from, title: $post->title) . "\n\n"
                . self::quote($comment['body']) . "\n\n"
                . ($held ? t('mail.comment_held') . "\n" . t('mail.comment_moderate', url: "$baseUrl/admin/comments?status=pending")
                    : t('mail.comment_live', url: "$baseUrl/posts/{$post->slug}#comment-$commentId")) . "\n";
            $message = Mail::to((string)$author['email'], (string)$author['name'])
                ->subject(t($held ? 'mail.comment_subject_held' : 'mail.comment_subject', title: $post->title, site: $this->config->title))
                ->text($text);
            if ($comment['email'] !== '') {
                try {
                    $message->replyTo($comment['email'], $comment['author']);
                } catch (\Throwable) {
                    // an address Mail does not accept: no Reply-To
                }
            }
            $message->send();
            return $message;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'comment mail: ' . get_class($e) . ' — ' . $e->getMessage() . "\n");
            return null;
        } finally {
            locale($locale);
        }
    }

    /** "> " before every line */
    private static function quote(string $text): string
    {
        return implode("\n", array_map(static fn (string $l): string => rtrim("> $l"), explode("\n", $text)));
    }
}
