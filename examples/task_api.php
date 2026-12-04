<?php
// Tasks REST API: phpn HTTP server (written in PHP) + SQLite (PDO).
// Build: phpn build examples/task_api.php -o task_api && ./task_api [port]
//
//   GET    /                 — HTML page
//   GET    /api/tasks        — list (?status=done|open)
//   POST   /api/tasks        — {"text": "...", "important": true}
//   PATCH  /api/tasks/{id}/toggle
//   DELETE /api/tasks/{id}
//   GET    /api/stats

declare(strict_types=1);

use Phpn\Http\{HttpError, Request, Response, Server};

final class TaskRepository
{
    private PDO $db;

    public function __construct(string $file)
    {
        $this->db = new PDO("sqlite:$file");
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('CREATE TABLE IF NOT EXISTS task (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            text TEXT NOT NULL,
            important INTEGER NOT NULL DEFAULT 0,
            done INTEGER NOT NULL DEFAULT 0,
            created TEXT NOT NULL
        )');
    }

    public function all(?bool $done = null): array
    {
        $sql = 'SELECT * FROM task' . ($done === null ? '' : ' WHERE done = ?') . ' ORDER BY done, important DESC, id';
        $s = $this->db->prepare($sql);
        $s->execute($done === null ? [] : [(int)$done]);
        return array_map(self::shape(...), $s->fetchAll());
    }

    public function add(string $text, bool $important): array
    {
        $this->db->prepare('INSERT INTO task (text, important, created) VALUES (?, ?, ?)')
            ->execute([$text, (int)$important, date('Y-m-d H:i')]);
        return $this->find((int)$this->db->lastInsertId());
    }

    public function find(int $id): array
    {
        $s = $this->db->prepare('SELECT * FROM task WHERE id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row === false) {
            throw new HttpError("Task #$id not found", 404);
        }
        return self::shape($row);
    }

    public function toggle(int $id): array
    {
        $this->find($id);
        $this->db->prepare('UPDATE task SET done = 1 - done WHERE id = ?')->execute([$id]);
        return $this->find($id);
    }

    public function delete(int $id): void
    {
        $s = $this->db->prepare('DELETE FROM task WHERE id = ?');
        $s->execute([$id]);
        if ($s->rowCount() === 0) {
            throw new HttpError("Task #$id not found", 404);
        }
    }

    public function stats(): array
    {
        return $this->db->query('SELECT COUNT(*) AS total, COALESCE(SUM(done), 0) AS done,
            COALESCE(SUM(important AND NOT done), 0) AS important_open FROM task')->fetch();
    }

    private static function shape(array $r): array
    {
        return ['id' => $r['id'], 'text' => $r['text'], 'important' => (bool)$r['important'],
            'done' => (bool)$r['done'], 'created' => $r['created']];
    }
}

function page(array $tasks, array $stats): string
{
    $e = fn (string $s): string => htmlspecialchars($s);
    $rows = '';
    foreach ($tasks as $t) {
        $cls = ($t['done'] ? 'done' : '') . ($t['important'] ? ' imp' : '');
        $rows .= "<li class=\"$cls\"><span class=\"chk\">" . ($t['done'] ? '✔' : '') . "</span>"
            . "<span class=\"t\">{$e($t['text'])}</span><small>#{$t['id']} · {$e($t['created'])}</small></li>\n";
    }
    return <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tasks — phpn</title>
<style>
body{font-family:system-ui,sans-serif;background:#f4f1ea;margin:0;padding:40px;color:#222}
main{max-width:560px;margin:auto;background:#fff;border-radius:14px;box-shadow:0 6px 24px #0001;padding:28px 32px}
h1{margin:0 0 4px;font-size:26px}p.s{color:#777;margin:0 0 20px}
ul{list-style:none;padding:0;margin:0}li{display:flex;align-items:center;gap:12px;padding:12px 4px;border-bottom:1px solid #eee}
.chk{width:22px;height:22px;border:2px solid #bbb;border-radius:6px;display:grid;place-items:center;color:#fff;font-size:14px}
.done .chk{background:#3a9d5d;border-color:#3a9d5d}.done .t{text-decoration:line-through;color:#999}
.imp .t::after{content:"important";margin-left:8px;font-size:11px;background:#e8573f;color:#fff;border-radius:4px;padding:1px 6px}
.t{flex:1}small{color:#aaa;font-size:12px}.stat{display:flex;gap:10px;margin-top:20px}
.stat div{flex:1;background:#f7f5f0;border-radius:10px;padding:10px 14px}.stat b{display:block;font-size:22px}
footer{margin-top:18px;color:#999;font-size:12px;text-align:center}
</style></head><body><main>
<h1>Tasks</h1><p class="s">A server + SQLite written in PHP and compiled to a native program with phpn</p>
<ul>$rows</ul>
<div class="stat"><div><b>{$stats['total']}</b>total</div><div><b>{$stats['done']}</b>done</div><div><b>{$stats['important_open']}</b>important, open</div></div>
<footer>phpn http · /api/tasks</footer>
</main></body></html>
HTML;
}

$port = (int)($argv[1] ?? 8080);
$repo = new TaskRepository($argv[2] ?? sys_get_temp_dir() . '/task_api.db');
$app = new Server();

$app->use(function (Request $r, callable $next): Response {
    $res = $next($r);
    return $res->header('Access-Control-Allow-Origin', '*');
});

$app->get('/', fn () => page($repo->all(), $repo->stats()));

$app->get('/api/tasks', function (Request $r) use ($repo) {
    $status = $r->query['status'] ?? null;
    return $repo->all(match ($status) {
        'done' => true,
        'open' => false,
        null => null,
        default => throw new HttpError("status: must be 'done' or 'open'", 422),
    });
});

$app->post('/api/tasks', function (Request $r) use ($repo) {
    $text = trim((string)$r->input('text', ''));
    if ($text === '') {
        throw new HttpError("'text' must not be empty", 422);
    }
    return Response::json($repo->add($text, (bool)$r->input('important', false)), 201);
});

$app->route('PATCH', '/api/tasks/{id}/toggle', fn (Request $r) => $repo->toggle((int)$r->params['id']));

$app->delete('/api/tasks/{id}', function (Request $r) use ($repo) {
    $repo->delete((int)$r->params['id']);
    return new Response('', 204, []);
});

$app->get('/api/stats', fn () => $repo->stats());

$app->listen('127.0.0.1', $port);
