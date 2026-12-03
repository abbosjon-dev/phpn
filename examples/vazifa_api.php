<?php
// Vazifalar REST API: phpn HTTP server (PHP'da yozilgan) + SQLite (PDO).
// Kompilyatsiya: phpn build examples/vazifa_api.php -o vazifa_api && ./vazifa_api [port]
//
//   GET    /                 — HTML sahifa
//   GET    /api/vazifalar    — ro'yxat (?holat=bajarilgan|ochiq)
//   POST   /api/vazifalar    — {"matn": "...", "muhim": true}
//   PATCH  /api/vazifalar/{id}/bajar
//   DELETE /api/vazifalar/{id}
//   GET    /api/statistika

declare(strict_types=1);

use Phpn\Http\{HttpError, Request, Response, Server};

final class VazifaOmbori
{
    private PDO $db;

    public function __construct(string $fayl)
    {
        $this->db = new PDO("sqlite:$fayl");
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('CREATE TABLE IF NOT EXISTS vazifa (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            matn TEXT NOT NULL,
            muhim INTEGER NOT NULL DEFAULT 0,
            bajarilgan INTEGER NOT NULL DEFAULT 0,
            yaratilgan TEXT NOT NULL
        )');
    }

    public function hammasi(?bool $bajarilgan = null): array
    {
        $sql = 'SELECT * FROM vazifa' . ($bajarilgan === null ? '' : ' WHERE bajarilgan = ?') . ' ORDER BY bajarilgan, muhim DESC, id';
        $s = $this->db->prepare($sql);
        $s->execute($bajarilgan === null ? [] : [(int)$bajarilgan]);
        return array_map(self::shakl(...), $s->fetchAll());
    }

    public function qosh(string $matn, bool $muhim): array
    {
        $this->db->prepare('INSERT INTO vazifa (matn, muhim, yaratilgan) VALUES (?, ?, ?)')
            ->execute([$matn, (int)$muhim, date('Y-m-d H:i')]);
        return $this->bitta((int)$this->db->lastInsertId());
    }

    public function bitta(int $id): array
    {
        $s = $this->db->prepare('SELECT * FROM vazifa WHERE id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        if ($row === false) {
            throw new HttpError("Vazifa #$id topilmadi", 404);
        }
        return self::shakl($row);
    }

    public function bajar(int $id): array
    {
        $this->bitta($id);
        $this->db->prepare('UPDATE vazifa SET bajarilgan = 1 - bajarilgan WHERE id = ?')->execute([$id]);
        return $this->bitta($id);
    }

    public function ochir(int $id): void
    {
        $s = $this->db->prepare('DELETE FROM vazifa WHERE id = ?');
        $s->execute([$id]);
        if ($s->rowCount() === 0) {
            throw new HttpError("Vazifa #$id topilmadi", 404);
        }
    }

    public function statistika(): array
    {
        return $this->db->query('SELECT COUNT(*) AS jami, COALESCE(SUM(bajarilgan), 0) AS bajarilgan,
            COALESCE(SUM(muhim AND NOT bajarilgan), 0) AS muhim_ochiq FROM vazifa')->fetch();
    }

    private static function shakl(array $r): array
    {
        return ['id' => $r['id'], 'matn' => $r['matn'], 'muhim' => (bool)$r['muhim'],
            'bajarilgan' => (bool)$r['bajarilgan'], 'yaratilgan' => $r['yaratilgan']];
    }
}

function sahifa(array $vazifalar, array $stat): string
{
    $e = fn (string $s): string => htmlspecialchars($s);
    $qatorlar = '';
    foreach ($vazifalar as $v) {
        $cls = ($v['bajarilgan'] ? 'done' : '') . ($v['muhim'] ? ' imp' : '');
        $qatorlar .= "<li class=\"$cls\"><span class=\"chk\">" . ($v['bajarilgan'] ? '✔' : '') . "</span>"
            . "<span class=\"t\">{$e($v['matn'])}</span><small>#{$v['id']} · {$e($v['yaratilgan'])}</small></li>\n";
    }
    return <<<HTML
<!doctype html><html lang="uz"><head><meta charset="utf-8"><title>Vazifalar — phpn</title>
<style>
body{font-family:system-ui,sans-serif;background:#f4f1ea;margin:0;padding:40px;color:#222}
main{max-width:560px;margin:auto;background:#fff;border-radius:14px;box-shadow:0 6px 24px #0001;padding:28px 32px}
h1{margin:0 0 4px;font-size:26px}p.s{color:#777;margin:0 0 20px}
ul{list-style:none;padding:0;margin:0}li{display:flex;align-items:center;gap:12px;padding:12px 4px;border-bottom:1px solid #eee}
.chk{width:22px;height:22px;border:2px solid #bbb;border-radius:6px;display:grid;place-items:center;color:#fff;font-size:14px}
.done .chk{background:#3a9d5d;border-color:#3a9d5d}.done .t{text-decoration:line-through;color:#999}
.imp .t::after{content:"muhim";margin-left:8px;font-size:11px;background:#e8573f;color:#fff;border-radius:4px;padding:1px 6px}
.t{flex:1}small{color:#aaa;font-size:12px}.stat{display:flex;gap:10px;margin-top:20px}
.stat div{flex:1;background:#f7f5f0;border-radius:10px;padding:10px 14px}.stat b{display:block;font-size:22px}
footer{margin-top:18px;color:#999;font-size:12px;text-align:center}
</style></head><body><main>
<h1>Vazifalar</h1><p class="s">PHP'da yozilgan, phpn bilan native dasturga kompilyatsiya qilingan server + SQLite</p>
<ul>$qatorlar</ul>
<div class="stat"><div><b>{$stat['jami']}</b>jami</div><div><b>{$stat['bajarilgan']}</b>bajarilgan</div><div><b>{$stat['muhim_ochiq']}</b>muhim, ochiq</div></div>
<footer>phpn http · /api/vazifalar</footer>
</main></body></html>
HTML;
}

$port = (int)($argv[1] ?? 8080);
$ombor = new VazifaOmbori($argv[2] ?? sys_get_temp_dir() . '/vazifalar.db');
$app = new Server();

$app->use(function (Request $r, callable $next): Response {
    $res = $next($r);
    return $res->header('Access-Control-Allow-Origin', '*');
});

$app->get('/', fn () => sahifa($ombor->hammasi(), $ombor->statistika()));

$app->get('/api/vazifalar', function (Request $r) use ($ombor) {
    $holat = $r->query['holat'] ?? null;
    return $ombor->hammasi(match ($holat) {
        'bajarilgan' => true,
        'ochiq' => false,
        null => null,
        default => throw new HttpError("holat: 'bajarilgan' yoki 'ochiq' bo'lishi kerak", 422),
    });
});

$app->post('/api/vazifalar', function (Request $r) use ($ombor) {
    $matn = trim((string)$r->input('matn', ''));
    if ($matn === '') {
        throw new HttpError("'matn' bo'sh bo'lmasligi kerak", 422);
    }
    return Response::json($ombor->qosh($matn, (bool)$r->input('muhim', false)), 201);
});

$app->route('PATCH', '/api/vazifalar/{id}/bajar', fn (Request $r) => $ombor->bajar((int)$r->params['id']));

$app->delete('/api/vazifalar/{id}', function (Request $r) use ($ombor) {
    $ombor->ochir((int)$r->params['id']);
    return new Response('', 204, []);
});

$app->get('/api/statistika', fn () => $ombor->statistika());

$app->listen('127.0.0.1', $port);
