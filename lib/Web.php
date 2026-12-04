<?php
// phpn Web: ma'lumotlar bazasi (so'rov quruvchi + avtomatik sxema) va server yordamchilari.
//   db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false', yaratilgan: 'now');
//   db()->vazifa->where('tayyor', false)->latest()->page(2)->all();
//   db()->vazifa->create(matn: 'Non olish');   db()->vazifa->update(3, tayyor: true);

namespace Phpn\Web;

use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

final class Db
{
    public static ?Db $default = null;
    public \PDO $pdo;
    /** @var array<string, array<string, string>> jadval -> ustun -> tur (o'qishda turga keltirish uchun) */
    public array $types = [];

    public function __construct(public string $dsn)
    {
        $this->pdo = new \PDO($dsn);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public static function connect(string $dsn): Db
    {
        if (!str_contains($dsn, ':')) {
            $dsn = 'sqlite:' . $dsn; // faqat fayl nomi berilsa — SQLite
        }
        return self::$default = new Db($dsn);
    }

    /**
     * Jadval sxemasi: yo'q bo'lsa yaratiladi, yangi ustunlar qo'shiladi.
     * Turlar: pk, text, int, float, bool, json, now (yaratilgan vaqt, unix soniya); "?text" — null bo'lishi mumkin;
     * "bool = false", "int = 0", "text = 'yangi'" — standart qiymat.
     */
    public function table(string $name, ...$cols): Query
    {
        $defs = [];
        $types = [];
        foreach ($cols as $col => $spec) {
            $spec = trim((string)$spec);
            $def = null;
            if (str_contains($spec, '=')) {
                [$spec, $def] = array_map('trim', explode('=', $spec, 2));
            }
            $null = str_starts_with($spec, '?');
            $type = ltrim($spec, '?');
            $types[$col] = $type;
            $sql = match ($type) {
                'pk' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
                'int', 'bool' => 'INTEGER',
                'float' => 'REAL',
                'now' => 'INTEGER',
                default => 'TEXT',
            };
            if ($type !== 'pk') {
                if ($type === 'now') {
                    $sql .= " NOT NULL DEFAULT (strftime('%s','now'))";
                } elseif ($def !== null) {
                    $sql .= ' NOT NULL DEFAULT ' . self::literal($type, $def);
                } elseif ($null) {
                    $sql .= ' NULL';
                } else {
                    $sql .= ' NOT NULL DEFAULT ' . match ($type) { 'int', 'bool', 'float' => '0', default => "''" };
                }
            }
            $defs[$col] = "\"$col\" $sql";
        }
        $this->types[$name] = $types;
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS \"$name\" (" . implode(', ', $defs) . ')');
        // migratsiya: keyin qo'shilgan ustunlar
        $have = [];
        foreach ($this->pdo->query("PRAGMA table_info(\"$name\")")->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $have[$c['name']] = true;
        }
        foreach ($defs as $col => $d) {
            if (!isset($have[$col]) && $types[$col] !== 'pk') {
                $this->pdo->exec("ALTER TABLE \"$name\" ADD COLUMN $d");
            }
        }
        return new Query($this, $name);
    }

    private static function literal(string $type, string $v): string
    {
        return match ($type) {
            'bool' => in_array(strtolower($v), ['true', '1'], true) ? '1' : '0',
            'int', 'float' => (string)(0 + $v),
            default => "'" . str_replace("'", "''", trim($v, "'\"")) . "'",
        };
    }

    public function __get(string $name): Query
    {
        return new Query($this, $name);
    }

    public function from(string $table): Query
    {
        return new Query($this, $table);
    }

    /** xom SQL: db()->sql('SELECT ... WHERE id = ?', [3]) */
    public function sql(string $sql, array $args = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** bir nechta amal bitta tranzaksiyada */
    public function transaction(\Closure $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn($this);
            $this->pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}

/** So'rov quruvchi: har bir usul yangi nusxa qaytaradi */
final class Query
{
    private const NONE = "\0phpn:none";
    private array $where = [];
    private array $args = [];
    private string $order = '';
    private int $limit = 0;
    private int $offset = 0;

    public function __construct(private Db $db, private string $table)
    {
    }

    /** where('tayyor', false) | where('narx', '>', 100) | where(['a' => 1, 'b' => 2]) */
    public function where(string|array $col, mixed $op = null, mixed $val = self::NONE): Query
    {
        $q = clone $this;
        if (is_array($col)) {
            foreach ($col as $c => $v) {
                $q = $q->where($c, $v);
            }
            return $q;
        }
        if ($val === self::NONE) {
            [$op, $val] = ['=', $op];
        }
        if ($val === null) {
            $q->where[] = "\"$col\" IS " . ($op === '=' ? '' : 'NOT ') . 'NULL';
            return $q;
        }
        $q->where[] = "\"$col\" $op ?";
        $q->args[] = is_bool($val) ? (int)$val : $val;
        return $q;
    }

    /** matn bo'yicha qidiruv (LIKE %s%) */
    public function search(string $col, string $text): Query
    {
        return $text === '' ? $this : $this->where($col, 'LIKE', '%' . $text . '%');
    }

    public function orderBy(string $col, string $dir = 'asc'): Query
    {
        $q = clone $this;
        $q->order = " ORDER BY \"$col\" " . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC');
        return $q;
    }

    public function latest(string $col = 'id'): Query
    {
        return $this->orderBy($col, 'desc');
    }

    public function oldest(string $col = 'id'): Query
    {
        return $this->orderBy($col, 'asc');
    }

    public function limit(int $n, int $offset = 0): Query
    {
        $q = clone $this;
        $q->limit = $n;
        $q->offset = $offset;
        return $q;
    }

    /** sahifalash: page(2) — 21..40-yozuvlar */
    public function page(int $n, int $per = 20): Query
    {
        return $this->limit($per, max(0, $n - 1) * $per);
    }

    private function whereSql(): string
    {
        return $this->where ? ' WHERE ' . implode(' AND ', $this->where) : '';
    }

    private function run(string $sql, array $args): \PDOStatement
    {
        $st = $this->db->pdo->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** o'qilgan qatorni sxemadagi turlarga keltirish */
    private function cast(array $row): array
    {
        $types = $this->db->types[$this->table] ?? null;
        if ($types === null) {
            return $row;
        }
        foreach ($row as $k => $v) {
            if ($v === null) {
                continue;
            }
            $row[$k] = match ($types[$k] ?? '') {
                'pk', 'int', 'now' => (int)$v,
                'bool' => (bool)(int)$v,
                'float' => (float)$v,
                'json' => json_decode((string)$v, true),
                default => $v,
            };
        }
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $sql = "SELECT * FROM \"{$this->table}\"" . $this->whereSql() . $this->order;
        if ($this->limit > 0) {
            $sql .= " LIMIT {$this->limit} OFFSET {$this->offset}";
        }
        $out = [];
        foreach ($this->run($sql, $this->args)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = $this->cast($row);
        }
        return $out;
    }

    public function first(): ?array
    {
        return $this->limit(1)->all()[0] ?? null;
    }

    public function find(int|string $id): ?array
    {
        return $this->where('id', $id)->first();
    }

    /** topilmasa — 404 */
    public function findOrFail(int|string $id): array
    {
        return $this->find($id) ?? throw new HttpError('Topilmadi', 404);
    }

    public function count(): int
    {
        return (int)$this->run("SELECT COUNT(*) FROM \"{$this->table}\"" . $this->whereSql(), $this->args)->fetchColumn();
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    private function values(array $data): array
    {
        $types = $this->db->types[$this->table] ?? [];
        foreach ($data as $k => $v) {
            if (is_bool($v)) {
                $data[$k] = (int)$v;
            } elseif (is_array($v) || ($types[$k] ?? '') === 'json') {
                $data[$k] = json_encode($v);
            }
        }
        return $data;
    }

    /** yangi yozuv: create(matn: 'Non') yoki create(['matn' => 'Non']); yaratilgan qatorni qaytaradi */
    public function create(...$data): array
    {
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        $data = $this->values($data);
        $cols = array_keys($data);
        $sql = "INSERT INTO \"{$this->table}\"" . ($cols
            ? ' ("' . implode('", "', $cols) . '") VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
            : ' DEFAULT VALUES');
        $this->run($sql, array_values($data));
        return $this->find((int)$this->db->pdo->lastInsertId()) ?? $data;
    }

    /** update(3, tayyor: true) — id bo'yicha; yoki where(...)->update(tayyor: true). O'zgargan qatorlar soni */
    public function update(...$data): int
    {
        $q = $this;
        if (isset($data[0])) {
            $q = $q->where('id', $data[0]);
            unset($data[0]);
        }
        if (isset($data[1]) && is_array($data[1])) {
            $data = $data[1];
        }
        $data = $this->values($data);
        if (!$data) {
            return 0;
        }
        $set = implode(', ', array_map(fn ($c) => "\"$c\" = ?", array_keys($data)));
        return $q->run("UPDATE \"{$this->table}\" SET $set" . $q->whereSql(), array_merge(array_values($data), $q->args))->rowCount();
    }

    /** delete(3) — id bo'yicha; yoki where(...)->delete() */
    public function delete(int|string|null $id = null): int
    {
        $q = $id === null ? $this : $this->where('id', $id);
        return $q->run("DELETE FROM \"{$this->table}\"" . $q->whereSql(), $q->args)->rowCount();
    }

    /** bitta ustun qiymatlari: pluck('matn') */
    public function pluck(string $col): array
    {
        return array_column($this->all(), $col);
    }
}

/**
 * server.php'dagi server (Phpn\Server). Testlarda: Site::$testing = true; require 'server.php';
 * keyin Site::$server->handle(new Request('GET', '/api/...')) — tarmoqsiz.
 */
final class Site
{
    public static ?\Phpn\Http\Server $server = null;
    public static bool $testing = false;
    /** @var array<string, \Closure> HTML shablonlar: 'web/Bosh' => fn (array $data): string (bootstrap to'ldiradi) */
    public static array $views = [];
    /** @var array<string, \Closure> kontroller metodlari: 'App\Controllers\X::metod' => fn (Request $r): mixed */
    public static array $handlers = [];
    /** @var array<string, \Closure> oraliq qatlamlar: 'App\Http\Auth' => fn (Request $r, callable $next) */
    public static array $middleware = [];

    /** HTML shablonni chizish: Site::view('web/Bosh', ['vazifalar' => ...]) */
    public static function view(string $name, array $data = []): string
    {
        $v = self::$views[$name] ?? self::$views["web/$name"] ?? throw new \RuntimeException("shablon topilmadi: $name (views/$name.tpl)");
        return $v($data);
    }

    /** testlar uchun qisqa so'rov: Site::request('POST', '/api/x', ['matn' => 'a']) */
    public static function request(string $method, string $path, ?array $json = null): Response
    {
        $q = [];
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $q);
        }
        $headers = $json !== null ? ['content-type' => 'application/json'] : [];
        return self::$server->handle(new Request($method, $path, $q, $headers, $json !== null ? json_encode($json) : ''));
    }
}

/** Oraliq qatlamlar: {middleware Cors Log} */
final class Cors
{
    public static function handle(Request $r, callable $next): Response
    {
        if ($r->method === 'OPTIONS') {
            $res = new Response('', 204, []);
        } else {
            $res = $next($r);
        }
        return $res->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization');
    }
}

final class Log
{
    public static function handle(Request $r, callable $next): Response
    {
        $t = microtime(true);
        $res = $next($r);
        fwrite(STDERR, sprintf("%s %s -> %d (%.1f ms)\n", $r->method, $r->path, $res->status, (microtime(true) - $t) * 1000));
        return $res;
    }
}

/** handler natijasini javobga: POST + massiv -> 201, null -> 404, true -> 204 */
function respond(Request $r, mixed $v): mixed
{
    if (is_array($v) && $r->method === 'POST') {
        return Response::json($v, 201);
    }
    return $v;
}

/** Bearer token tekshiruvi uchun yordamchi: {group "/api" middleware=Auth} — Auth::handle o'zingiz yozasiz */
function bearer(Request $r): ?string
{
    $h = (string)$r->header('authorization', '');
    return str_starts_with($h, 'Bearer ') ? substr($h, 7) : null;
}
