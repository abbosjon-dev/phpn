<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Mail;
use Phpn\MailError;
use Phpn\MailMessage;
use Phpn\SmtpClient;

/**
 * Outgoing e-mail. MAIL_DRIVER picks how a message leaves:
 *
 *   log    every message is written as an .eml file (RFC 5322, what an SMTP server would get) to MAIL_DIR
 *          (default storage/mail): open it with a mail program, or read the links in it during development
 *   smtp   an SMTP server (MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION: tls = STARTTLS, ssl, none; MAIL_USERNAME,
 *          MAIL_PASSWORD; MAIL_FROM), with phpn's SMTP client and its TLS (docs/server/mail.md)
 *
 * With MAIL_QUEUE=database the blog has a queue: send() stores the message in the `mail_queue` table and returns at
 * once, and `blog queue:work` delivers it (retries with a growing delay, MAX_ATTEMPTS times). Without it messages are
 * delivered inline, while the request waits.
 */
final class Mailer
{
    public const DRIVERS = ['log', 'smtp'];
    public const MAX_ATTEMPTS = 5;

    /** @param ?Database $db the queue's database (null: deliver only, e.g. `blog mail:test`) */
    public function __construct(private ?Database $db, private Config $config)
    {
    }

    public function enabled(): bool
    {
        return $this->config->mailDriver !== '';
    }

    public function queued(): bool
    {
        return $this->config->mailQueue && $this->db !== null;
    }

    /** sends $m (queued or inline); a failure is logged to stderr, never thrown: a mail problem must not fail a request */
    public function send(MailMessage $m): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        try {
            if ($this->queued()) {
                $this->db->insert('mail_queue', ['message' => self::encode($m), 'attempts' => 0, 'available_at' => time(), 'created_at' => Database::now()]);
                return true;
            }
            $this->deliver($m);
            return true;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'mail: ' . get_class($e) . ' — ' . $e->getMessage() . "\n");
            return false;
        }
    }

    /**
     * Delivers $m now with MAIL_DRIVER; returns where it went (the .eml file, or "smtp://host:port").
     * @throws MailError
     */
    public function deliver(MailMessage $m): string
    {
        if (!$m->to && !$m->cc && !$m->bcc) {
            throw new MailError('mail: no recipients');
        }
        if ($this->config->mailDriver === 'smtp') {
            $c = Mail::smtpConfig();
            (new SmtpClient($c['host'], (int)$c['port'], $c['encryption'], $c['username'], $c['password'], (float)$c['timeout']))->send($m);
            return "smtp://{$c['host']}:{$c['port']}";
        }
        if ($this->config->mailDriver !== 'log') {
            throw new MailError("mail: unknown MAIL_DRIVER '{$this->config->mailDriver}' (log, smtp)");
        }
        $dir = $this->config->mailDir;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new MailError("mail: cannot create $dir");
        }
        // sortable by time (to the microsecond); the random part keeps processes apart
        $now = microtime(true);
        $file = $dir . '/' . gmdate('Ymd-His', (int)$now) . sprintf('-%06d-', (int)(($now - floor($now)) * 1e6)) . bin2hex(random_bytes(3)) . '.eml';
        $mime = (string)preg_replace('/(?<!\r)\n/', "\r\n", $m->toMime());
        if (file_put_contents("$file.tmp", $mime) === false || !rename("$file.tmp", $file)) {
            throw new MailError("mail: cannot write $file");
        }
        return $file;
    }

    /**
     * Delivers the queued messages that are due; returns [delivered, failed]. A failed message is tried again after
     * 1, 2, 4, 8 minutes and then left in the table with its error (attempts = MAX_ATTEMPTS).
     * @param ?\Closure(string): void $log
     * @return array{int, int}
     */
    public function work(int $limit = 50, ?\Closure $log = null): array
    {
        $sent = $failed = 0;
        if ($this->db === null) {
            return [0, 0];
        }
        $rows = $this->db->all('SELECT id, message, attempts FROM mail_queue WHERE sent_at IS NULL AND attempts < ? AND available_at <= ? ORDER BY id LIMIT ?',
            [self::MAX_ATTEMPTS, time(), $limit]);
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $attempts = (int)$r['attempts'] + 1;
            // claim it: another worker that read the same row loses this update and skips the message
            $claimed = $this->db->run('UPDATE mail_queue SET attempts = ?, available_at = ? WHERE id = ? AND attempts = ? AND sent_at IS NULL',
                [$attempts, time() + 60 * 2 ** ($attempts - 1), $id, $attempts - 1])->rowCount() === 1;
            if (!$claimed) {
                continue;
            }
            try {
                $m = self::decode((string)$r['message']);
                $where = $this->deliver($m);
                $this->db->run('UPDATE mail_queue SET sent_at = ?, error = NULL WHERE id = ?', [Database::now(), $id]);
                $sent++;
                $log?->__invoke("mail #$id to " . implode(', ', $m->recipients()) . " — $where");
            } catch (\Throwable $e) {
                $this->db->run('UPDATE mail_queue SET error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 1000), $id]);
                $failed++;
                $log?->__invoke("mail #$id failed (attempt $attempts of " . self::MAX_ATTEMPTS . '): ' . $e->getMessage());
            }
        }
        return [$sent, $failed];
    }

    /** @return array{waiting: int, failed: int, sent: int} the queue's messages */
    public function queueCounts(): array
    {
        $r = $this->db?->one('SELECT SUM(CASE WHEN sent_at IS NULL AND attempts < ? THEN 1 ELSE 0 END) AS w,
            SUM(CASE WHEN sent_at IS NULL AND attempts >= ? THEN 1 ELSE 0 END) AS f, SUM(CASE WHEN sent_at IS NOT NULL THEN 1 ELSE 0 END) AS s FROM mail_queue',
            [self::MAX_ATTEMPTS, self::MAX_ATTEMPTS]) ?? [];
        return ['waiting' => (int)($r['w'] ?? 0), 'failed' => (int)($r['f'] ?? 0), 'sent' => (int)($r['s'] ?? 0)];
    }

    /** a message as JSON for the queue (its addresses, headers and both bodies) */
    public static function encode(MailMessage $m): string
    {
        return json_encode(['to' => $m->to, 'cc' => $m->cc, 'bcc' => $m->bcc, 'from' => $m->from, 'reply_to' => $m->replyTo,
            'subject' => $m->subject, 'text' => $m->text, 'html' => $m->html, 'headers' => $m->headers], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function decode(string $json): MailMessage
    {
        $d = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $m = new MailMessage([], (string)$d['subject'], (string)$d['text'], isset($d['html']) ? (string)$d['html'] : null);
        $pairs = static fn (mixed $list): array => array_map(static fn (array $a): array => [(string)$a[0], (string)$a[1]], is_array($list) ? $list : []);
        $m->to = $pairs($d['to']);
        $m->cc = $pairs($d['cc']);
        $m->bcc = $pairs($d['bcc']);
        $m->from = is_array($d['from']) ? [(string)$d['from'][0], (string)$d['from'][1]] : null;
        $m->replyTo = is_array($d['reply_to']) ? [(string)$d['reply_to'][0], (string)$d['reply_to'][1]] : null;
        $m->headers = array_map('strval', is_array($d['headers']) ? $d['headers'] : []);
        return $m;
    }
}
