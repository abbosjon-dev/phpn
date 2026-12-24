<?php

declare(strict_types=1);

namespace Blog;

use Blog\Http\Context;

/**
 * The admin activity log (migration 019): who did what and when, from which address and browser — posts created,
 * changed, published, deleted and translated; comments moderated; settings, users and roles changed; logins that
 * worked and failed; exports and imports. The scheduler and the command line write to it too (as "scheduler",
 * "cli"). Entries older than the retention setting (Admin, Settings; 0 keeps them) are removed by prune()
 * (`blog activity:prune`, also run by `blog schedule:run`).
 */
final class ActivityLog
{
    public const RETENTION_SETTING = 'activity_retention_days';
    public const DEFAULT_RETENTION = 90;

    /** every action, by group: the filter of the admin page and the labels (lang "activity.action.<action>") */
    public const ACTIONS = [
        'post' => ['post.created', 'post.updated', 'post.published', 'post.unpublished', 'post.scheduled', 'post.rescheduled', 'post.deleted',
            'post.translation_saved', 'post.translation_deleted', 'post.tagged'],
        'comment' => ['comment.approved', 'comment.rejected', 'comment.spam', 'comment.deleted'],
        'settings' => ['settings.updated', 'moderation.updated'],
        'user' => ['user.created', 'user.updated', 'user.role_changed', 'user.2fa_enabled', 'user.2fa_disabled'],
        'auth' => ['login.succeeded', 'login.failed', 'logout'],
        'transfer' => ['posts.exported', 'posts.imported', 'activity.exported', 'activity.pruned'],
    ];

    public const PER_PAGE = 50;
    /** the most rows one CSV export holds */
    public const CSV_MAX = 100000;

    public function __construct(private Database $db)
    {
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return array_merge(...array_values(self::ACTIONS));
    }

    /**
     * Writes an entry for the signed-in user of $c (or $user, e.g. at login, when nobody is signed in yet); the
     * request's address and User-Agent come along. Never throws: a log that cannot be written must not break what
     * was done (the error goes to stderr).
     * @param ?array{id: int, email: string, name?: string} $user
     * @param array<string, mixed> $details
     */
    public function record(Context $c, string $action, ?string $subjectType = null, ?int $subjectId = null, string $summary = '', array $details = [], ?array $user = null, ?string $actor = null): void
    {
        $user ??= $c->user();
        $this->write($action, $user['id'] ?? null, $actor ?? ($user['email'] ?? 'anonymous'), $subjectType, $subjectId, $summary, $details,
            $c->ip(), (string)$c->request->header('user-agent', ''));
    }

    /** an entry of the system: the scheduler, the command line, the API token ($actor names it) */
    public function system(string $actor, string $action, ?string $subjectType = null, ?int $subjectId = null, string $summary = '', array $details = [], string $ip = ''): void
    {
        $this->write($action, null, $actor, $subjectType, $subjectId, $summary, $details, $ip, '');
    }

    private function write(string $action, ?int $userId, string $actor, ?string $subjectType, ?int $subjectId, string $summary, array $details, string $ip, string $ua): void
    {
        try {
            $this->db->run('INSERT INTO activity_log (user_id, actor, action, subject_type, subject_id, summary, details, ip, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$userId, mb_substr($actor, 0, 190), $action, $subjectType, $subjectId, mb_substr($summary, 0, 300),
                $details ? (string)json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : '',
                mb_substr($ip, 0, 64), mb_substr($ua, 0, 300), Database::now()]);
        } catch (\Throwable $e) {
            fwrite(STDERR, "activity log: {$e->getMessage()}\n");
        }
    }

    /**
     * The filters of the admin page and the CSV export, checked: action (one action or a group: "post", "auth" ...),
     * user (an id, or "system"), from / to (dates "Y-m-d" in the site's zone), q (text in the summary, the actor or
     * the address).
     * @param callable(string): mixed $input
     * @return array{action: string, user: string, from: string, to: string, q: string}
     */
    public static function filters(callable $input): array
    {
        $str = static fn (string $k): string => is_string($v = $input($k)) ? trim($v) : '';
        $action = $str('action');
        $user = $str('user');
        $date = static fn (string $d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
        return [
            'action' => in_array($action, self::actions(), true) || isset(self::ACTIONS[$action]) ? $action : '',
            'user' => $user === 'system' || (ctype_digit($user) && strlen($user) < 19) ? $user : '',
            'from' => $date($str('from')),
            'to' => $date($str('to')),
            'q' => mb_substr($str('q'), 0, 100),
        ];
    }

    /**
     * WHERE clause and parameters of filters().
     * @param array{action: string, user: string, from: string, to: string, q: string} $f
     * @return array{string, list<mixed>}
     */
    private function where(array $f, SiteTime $time): array
    {
        $where = [];
        $params = [];
        if ($f['action'] !== '') {
            if (isset(self::ACTIONS[$f['action']])) {
                $where[] = 'a.action IN (' . implode(', ', array_fill(0, count(self::ACTIONS[$f['action']]), '?')) . ')';
                array_push($params, ...self::ACTIONS[$f['action']]);
            } else {
                $where[] = 'a.action = ?';
                $params[] = $f['action'];
            }
        }
        if ($f['user'] === 'system') {
            $where[] = 'a.user_id IS NULL';
        } elseif ($f['user'] !== '') {
            $where[] = 'a.user_id = ?';
            $params[] = (int)$f['user'];
        }
        if ($f['from'] !== '') {
            $where[] = 'a.created_at >= ?';
            $params[] = $time->dayRange($f['from'])[0];
        }
        if ($f['to'] !== '') {
            $where[] = 'a.created_at < ?';
            $params[] = $time->dayRange($f['to'])[1];
        }
        if ($f['q'] !== '') {
            $like = $this->db->driver === 'pgsql' ? 'ILIKE' : 'LIKE';
            $pattern = '%' . strtr($f['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(a.summary $like ? ESCAPE '!' OR a.actor $like ? ESCAPE '!' OR a.ip $like ? ESCAPE '!' OR a.user_agent $like ? ESCAPE '!')";
            array_push($params, $pattern, $pattern, $pattern, $pattern);
        }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }

    /**
     * One page of entries, newest first.
     * @param array{action: string, user: string, from: string, to: string, q: string} $filters
     * @return Page<array{id: int, user_id: ?int, actor: string, user_name: ?string, action: string, subject_type: ?string, subject_id: ?int, summary: string, details: array, ip: string, user_agent: string, created_at: string}>
     */
    public function page(array $filters, SiteTime $time, int $page, int $perPage = self::PER_PAGE): Page
    {
        [$where, $params] = $this->where($filters, $time);
        $total = (int)$this->db->value("SELECT COUNT(*) FROM activity_log a$where", $params);
        $page = Page::clamp($page, $total, $perPage);
        $rows = $this->db->all("SELECT a.*, u.name AS user_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id$where
            ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?", [...$params, $perPage, ($page - 1) * $perPage]);
        return new Page(array_map(self::row(...), $rows), $page, $perPage, $total);
    }

    /**
     * The entries of the filters as CSV (RFC 4180, a header line; times in the site's zone and in UTC). Cells that
     * start like a formula (= + - @, tab, CR) get a leading apostrophe, so a spreadsheet shows the text instead of
     * running it.
     * @param array{action: string, user: string, from: string, to: string, q: string} $filters
     */
    public function csv(array $filters, SiteTime $time): string
    {
        [$where, $params] = $this->where($filters, $time);
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['id', 'time', 'time_utc', 'user_id', 'actor', 'action', 'subject_type', 'subject_id', 'summary', 'details', 'ip', 'user_agent'], ',', '"', '');
        foreach ($this->db->all("SELECT a.* FROM activity_log a$where ORDER BY a.created_at DESC, a.id DESC LIMIT " . self::CSV_MAX, $params) as $r) {
            fputcsv($out, array_map(self::cell(...), [(string)$r['id'], $time->toLocal((string)$r['created_at']), Post::iso((string)$r['created_at']),
                $r['user_id'] === null ? '' : (string)$r['user_id'], (string)$r['actor'], (string)$r['action'], (string)($r['subject_type'] ?? ''),
                $r['subject_id'] === null ? '' : (string)$r['subject_id'], (string)$r['summary'], (string)$r['details'], (string)$r['ip'], (string)$r['user_agent']]), ',', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    private static function cell(string $v): string
    {
        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    /** the users that appear in the log (the filter's choices) @return list<array{id: int, name: string, email: string}> */
    public function users(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'email' => (string)$r['email']],
            $this->db->all('SELECT id, name, email FROM users ORDER BY name, id'));
    }

    /**
     * Removes the entries older than $days days (0: none); returns how many.
     */
    public function prune(int $days, ?int $now = null): int
    {
        if ($days <= 0) {
            return 0;
        }
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - $days * 86400);
        return $this->db->run('DELETE FROM activity_log WHERE created_at < ?', [$cutoff])->rowCount();
    }

    /** an entry's details in one line: "status: published · fields: title, body · timezone: UTC → Asia/Tashkent" */
    public static function describe(array $details): string
    {
        $parts = [];
        foreach ($details as $k => $v) {
            if (is_array($v) && array_key_exists('from', $v) && array_key_exists('to', $v)) {
                $text = self::scalar($v['from']) . ' → ' . self::scalar($v['to']);
            } elseif (is_array($v)) {
                $text = implode(', ', array_map(self::scalar(...), $v));
            } else {
                $text = self::scalar($v);
            }
            $parts[] = "$k: $text";
        }
        return implode(' · ', $parts);
    }

    private static function scalar(mixed $v): string
    {
        return match (true) {
            is_bool($v) => $v ? 'yes' : 'no',
            $v === null => '—',
            is_array($v) => (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => (string)$v,
        };
    }

    /** the retention in days (Admin, Settings): 0 keeps every entry */
    public static function retention(Settings $settings): int
    {
        $v = $settings->get(self::RETENTION_SETTING);
        return $v !== null && ctype_digit($v) ? (int)$v : self::DEFAULT_RETENTION;
    }

    /** @return array{id: int, user_id: ?int, actor: string, user_name: ?string, action: string, subject_type: ?string, subject_id: ?int, summary: string, details: array, ip: string, user_agent: string, created_at: string} */
    private static function row(array $r): array
    {
        $details = $r['details'] !== '' ? json_decode((string)$r['details'], true) : [];
        return ['id' => (int)$r['id'], 'user_id' => $r['user_id'] === null ? null : (int)$r['user_id'], 'actor' => (string)$r['actor'],
            'user_name' => isset($r['user_name']) ? (string)$r['user_name'] : null, 'action' => (string)$r['action'],
            'subject_type' => $r['subject_type'] === null ? null : (string)$r['subject_type'], 'subject_id' => $r['subject_id'] === null ? null : (int)$r['subject_id'],
            'summary' => (string)$r['summary'], 'details' => is_array($details) ? $details : [], 'ip' => (string)$r['ip'], 'user_agent' => (string)$r['user_agent'],
            'created_at' => (string)$r['created_at']];
    }
}
