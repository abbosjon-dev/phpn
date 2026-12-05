<?php
// phpn Web: database (query builder + automatic schema) and server helpers.
//   db()->table('task', id: 'pk', text: 'text', done: 'bool = false', created: 'now');
//   db()->task->where('done', false)->latest()->page(2)->all();
//   db()->task->create(text: 'Buy bread');   db()->task->update(3, done: true);
//   db()->task->whereIn('id', [1, 2])->all();   db()->task->latest()->paginate(2, perPage: 20);

namespace Phpn\Web;

use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

final class Db
{
    public static ?Db $default = null;
    public \PDO $pdo;
    /** @var array<string, array<string, string>> table -> column -> type (used to cast values on read) */
    public array $types = [];
    /** number of statements run through sql() and the query builder (e.g. to check eager loading in tests) */
    public int $queryCount = 0;
    /** open transaction levels (Db::transaction / beginTransaction; > 1 — nested SAVEPOINTs) */
    public int $txDepth = 0;
    /** PDO driver: sqlite | pgsql | mysql */
    public string $driver = 'sqlite';

    public function __construct(public string $dsn, ?string $user = null, ?string $password = null)
    {
        $this->pdo = new \PDO($dsn, $user, $password);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->driver = (string)$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON'); // foreign keys of Schema (->constrained()->cascadeOnDelete()) are enforced
        } elseif ($this->driver === 'mysql') {
            $this->pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')"); // "identifiers" as in SQLite / PostgreSQL
        }
    }

    public static function connect(string $dsn, ?string $user = null, ?string $password = null): Db
    {
        if (!str_contains($dsn, ':')) {
            $dsn = 'sqlite:' . $dsn; // only a file name given — SQLite
        }
        self::$default = new Db($dsn, $user, $password);
        \Phpn\Migrator::migrate(self::$default); // database/migrations/*.php that have not run yet
        return self::$default;
    }

    /**
     * Table schema: created if missing, new columns are added.
     * Types: pk, text, int, float, bool, json, now (creation time, unix seconds); "?text" — nullable;
     * "bool = false", "int = 0", "text = 'new'" — default value.
     */
    public function table(string $__table, ...$cols): Query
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
                'int' => 'INTEGER',
                'bool' => 'BOOLEAN',
                'float' => 'REAL',
                'now' => 'TIMESTAMP',
                'json' => 'JSON TEXT',
                default => 'TEXT',
            };
            if ($type !== 'pk') {
                if ($type === 'now' && $null) {
                    $sql .= ' NULL'; // "?now": a timestamp the code sets (created_at, deleted_at ...)
                } elseif ($type === 'now') {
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
        $this->types[$__table] = $types;
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS \"$__table\" (" . implode(', ', $defs) . ')');
        // migration: columns added later
        $have = [];
        foreach ($this->columnInfo($__table) as $c) {
            $have[$c['name']] = true;
        }
        foreach ($defs as $col => $d) {
            if (!isset($have[$col]) && $types[$col] !== 'pk') {
                $this->pdo->exec("ALTER TABLE \"$__table\" ADD COLUMN $d");
            }
        }
        return new Query($this, $__table);
    }

    /** model timestamps: nullable created_at / updated_at columns (unix seconds) — call after table(); adds them if missing */
    public function timestamps(string $table): Query
    {
        $known = $this->typesOf($table);
        $this->table($table, created_at: '?now', updated_at: '?now');
        $this->types[$table] = $known + $this->types[$table]; // table() kept only the types of the columns it was given
        return new Query($this, $table);
    }

    /** soft deletes: a nullable deleted_at column (unix seconds) — call after table(); adds it if missing */
    public function softDeletes(string $table): Query
    {
        $known = $this->typesOf($table);
        $this->table($table, deleted_at: '?now');
        $this->types[$table] = $known + $this->types[$table];
        return new Query($this, $table);
    }

    /** drop a table (migrations: down()) */
    public function drop(string $name): void
    {
        $this->pdo->exec("DROP TABLE IF EXISTS \"$name\"");
        unset($this->types[$name]);
    }

    /** column types of an existing table (from its declared SQL types) — used to cast values on read */
    public function typesOf(string $name): array
    {
        if (!isset($this->types[$name])) {
            $types = [];
            foreach ($this->columnInfo($name) as $c) {
                $t = strtoupper($c['type']);
                $types[$c['name']] = match (true) {
                    $c['pk'] && str_contains($t, 'INT') => 'pk',
                    $t === 'BOOLEAN' || $t === 'TINYINT(1)' => 'bool',
                    $t === 'TIMESTAMP' => 'now',
                    str_starts_with($t, 'JSON') => 'json',
                    str_contains($t, 'INT') => 'int',
                    $t === 'REAL' || str_contains($t, 'FLOA') || str_contains($t, 'DOUB') || str_starts_with($t, 'DECIMAL') || str_starts_with($t, 'NUMERIC') => 'float',
                    default => 'text',
                };
            }
            if (!$types) {
                return [];
            }
            $this->types[$name] = $types;
        }
        return $this->types[$name];
    }

    /**
     * the columns of a table in table order ([] if it does not exist): name, declared type, pk (the auto-increment key)
     * @return list<array{name: string, type: string, pk: bool}>
     */
    public function columnInfo(string $table): array
    {
        $out = [];
        if ($this->driver === 'pgsql' || $this->driver === 'mysql') {
            $pg = $this->driver === 'pgsql';
            $st = $this->pdo->prepare($pg
                ? "SELECT column_name AS name, data_type AS type, CASE WHEN column_default LIKE 'nextval(%' OR is_identity = 'YES' THEN 1 ELSE 0 END AS pk"
                    . ' FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
                : "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, CASE WHEN EXTRA LIKE '%auto_increment%' THEN 1 ELSE 0 END AS pk"
                    . ' FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
            $st->execute([$table]);
            $json = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $c) {
                $out[] = ['name' => (string)$c['name'], 'type' => (string)$c['type'], 'pk' => (int)$c['pk'] === 1];
                if (!$pg && strtolower((string)$c['type']) === 'longtext') {
                    $json[] = count($out) - 1;
                }
            }
            if ($json) {
                // MariaDB: JSON is LONGTEXT with a CHECK (json_valid(`col`)) constraint
                try {
                    $st = $this->pdo->prepare('SELECT CHECK_CLAUSE AS c FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                    $st->execute([$table]);
                    $checks = implode(' ', array_column($st->fetchAll(\PDO::FETCH_ASSOC), 'c'));
                    foreach ($json as $i) {
                        $n = $out[$i]['name'];
                        if (str_contains($checks, "json_valid(`$n`)") || str_contains($checks, "json_valid(\"$n\")")) {
                            $out[$i]['type'] = 'json';
                        }
                    }
                } catch (\PDOException $e) {
                    // MySQL: JSON columns already report the type json
                }
            }
            return $out;
        }
        foreach ($this->pdo->query("PRAGMA table_info(\"$table\")")->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $out[] = ['name' => (string)$c['name'], 'type' => (string)$c['type'], 'pk' => (int)$c['pk'] === 1];
        }
        return $out;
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

    /** raw SQL: db()->sql('SELECT ... WHERE id = ?', [3]) */
    public function sql(string $sql, array $args = []): array
    {
        $this->queryCount++;
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * runs $fn in a transaction: commit when it returns, rollback + rethrow when it throws; returns what $fn returns.
     *   Db::transaction(fn () => ...);   db()->transaction(function (Db $db) { ... });
     * Nested calls use SAVEPOINTs: an inner failure rolls back only the inner part (if the outer code catches it).
     * Runs on the default connection (db()) unless another one is given.
     */
    public static function transaction(\Closure $fn, ?Db $db = null): mixed
    {
        $db ??= self::current();
        self::beginTransaction($db);
        try {
            $r = $fn($db);
        } catch (\Throwable $e) {
            self::rollBack($db);
            throw $e;
        }
        self::commit($db);
        return $r;
    }

    /** starts a transaction (a SAVEPOINT when one is already open) */
    public static function beginTransaction(?Db $db = null): void
    {
        $db ??= self::current();
        if ($db->txDepth === 0) {
            $db->pdo->beginTransaction();
        } else {
            $db->pdo->exec('SAVEPOINT phpn_tx' . $db->txDepth);
        }
        $db->txDepth++;
    }

    /** commits the innermost transaction (releases its SAVEPOINT when nested) */
    public static function commit(?Db $db = null): void
    {
        $db ??= self::current();
        if ($db->txDepth === 0) {
            throw new \RuntimeException('There is no active transaction');
        }
        $db->txDepth--;
        if ($db->txDepth === 0) {
            $db->pdo->commit();
        } else {
            $db->pdo->exec('RELEASE SAVEPOINT phpn_tx' . $db->txDepth);
        }
    }

    /** rolls back the innermost transaction (to its SAVEPOINT when nested) */
    public static function rollBack(?Db $db = null): void
    {
        $db ??= self::current();
        if ($db->txDepth === 0) {
            throw new \RuntimeException('There is no active transaction');
        }
        $db->txDepth--;
        if ($db->txDepth === 0) {
            $db->pdo->rollBack();
        } else {
            $db->pdo->exec('ROLLBACK TO SAVEPOINT phpn_tx' . $db->txDepth);
            $db->pdo->exec('RELEASE SAVEPOINT phpn_tx' . $db->txDepth);
        }
    }

    /** open transactions on the default connection (0 — none; 2 — one nested level) */
    public static function transactionLevel(?Db $db = null): int
    {
        return ($db ?? self::current())->txDepth;
    }

    /** the default connection (db()) */
    private static function current(): Db
    {
        return self::$default ?? \db();
    }
}

/** Query builder: every method returns a new copy */
final class Query
{
    private const NONE = "\0phpn:none";
    private array $where = [];
    private array $args = [];
    private string $order = '';
    private int $limit = 0;
    private int $offset = 0;
    private string $select = '*';
    private string $joins = '';

    public function __construct(private Db $db, private string $table)
    {
    }

    /** quoted column: "col", "table"."col" for 'table.col'; after join() a plain name means the main table's column */
    private function col(string $c): string
    {
        if (str_contains($c, '.')) {
            [$t, $c] = explode('.', $c, 2);
            return "\"$t\"." . ($c === '*' ? '*' : "\"$c\"");
        }
        return $this->joins !== '' ? "\"{$this->table}\".\"$c\"" : "\"$c\"";
    }

    /** columns to return: select('posts.*', 'users.name as author') (default *) */
    public function select(string ...$cols): Query
    {
        $q = clone $this;
        $out = [];
        foreach ($cols as $c) {
            $as = '';
            if (preg_match('/^(.+?)\s+as\s+(\w+)$/i', trim($c), $m)) {
                [$c, $as] = [$m[1], ' AS "' . $m[2] . '"'];
            }
            $out[] = ($c === '*' ? '*' : $q->col($c)) . $as;
        }
        $q->select = $out ? implode(', ', $out) : '*';
        return $q;
    }

    /** join('users', 'users.id', '=', 'posts.user_id'); after it, plain column names in where() / orderBy() mean this table's */
    public function join(string $table, string $first, string $op, string $second, string $type = 'INNER'): Query
    {
        $q = clone $this;
        $q->joins .= ' ' . strtoupper($type) . " JOIN \"$table\" ON " . $q->colQ($first) . " $op " . $q->colQ($second);
        return $q;
    }

    public function leftJoin(string $table, string $first, string $op, string $second): Query
    {
        return $this->join($table, $first, $op, $second, 'LEFT');
    }

    private function colQ(string $c): string
    {
        return str_contains($c, '.') ? $this->col($c) : "\"{$this->table}\".\"$c\"";
    }

    /** where('done', false) | where('price', '>', 100) | where(['a' => 1, 'b' => 2]) */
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
            $q->where[] = $q->col($col) . ' IS ' . ($op === '=' ? '' : 'NOT ') . 'NULL';
            return $q;
        }
        $q->where[] = $q->col($col) . " $op ?";
        $q->args[] = is_bool($val) ? (int)$val : $val;
        return $q;
    }

    /** whereIn('id', [1, 2, 3]) — column IN (...); an empty list matches nothing */
    public function whereIn(string $col, array $values): Query
    {
        $q = clone $this;
        if (!$values) {
            $q->where[] = '0 = 1';
            return $q;
        }
        $q->where[] = $q->col($col) . ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
        foreach ($values as $v) {
            $q->args[] = is_bool($v) ? (int)$v : $v;
        }
        return $q;
    }

    /** text search (LIKE %s%) */
    public function search(string $col, string $text): Query
    {
        return $text === '' ? $this : $this->where($col, 'LIKE', '%' . $text . '%');
    }

    public function orderBy(string $col, string $dir = 'asc'): Query
    {
        $q = clone $this;
        $q->order = ' ORDER BY ' . $q->col($col) . ' ' . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC');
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

    /** pagination: page(2) — records 21..40 */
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
        $this->db->queryCount++;
        $st = $this->db->pdo->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** cast a fetched row to the schema types of this table (columns it does not have are left as they are) */
    public function castRow(array $row): array
    {
        $types = $this->db->typesOf($this->table);
        if (!$types) {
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
        $sql = "SELECT {$this->select} FROM \"{$this->table}\"" . $this->joins . $this->whereSql() . $this->order;
        if ($this->limit > 0) {
            $sql .= " LIMIT {$this->limit} OFFSET {$this->offset}";
        }
        $out = [];
        foreach ($this->run($sql, $this->args)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = $this->castRow($row);
        }
        return $out;
    }

    /** one page of rows plus the total: db()->tasks->latest()->paginate(2, perPage: 20) — see \Phpn\Paginator */
    public function paginate(int $page = 1, int $perPage = 20): \Phpn\Paginator
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $total = $this->count();
        $data = $total > ($page - 1) * $perPage ? $this->page($page, $perPage)->all() : [];
        return new \Phpn\Paginator($data, $page, $perPage, $total);
    }

    public function first(): ?array
    {
        return $this->limit(1)->all()[0] ?? null;
    }

    public function find(int|string $id): ?array
    {
        return $this->where('id', $id)->first();
    }

    /** 404 if not found */
    public function findOrFail(int|string $id): array
    {
        return $this->find($id) ?? throw new HttpError('Not found', 404);
    }

    public function count(): int
    {
        return (int)$this->run("SELECT COUNT(*) FROM \"{$this->table}\"" . $this->joins . $this->whereSql(), $this->args)->fetchColumn();
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    private function values(array $data): array
    {
        $types = $this->db->typesOf($this->table);
        foreach ($data as $k => $v) {
            if (is_bool($v)) {
                $data[$k] = (int)$v;
            } elseif (is_array($v) || ($types[$k] ?? '') === 'json') {
                $data[$k] = json_encode($v);
            }
        }
        return $data;
    }

    /** new record: create(text: 'Bread') or create(['text' => 'Bread']); returns the created row */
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

    /** inserts rows as they are (no read back, e.g. a table without an id): insert(['a' => 1]) or insert([[...], [...]]) */
    public function insert(array $rows): int
    {
        if ($rows && !array_is_list($rows)) {
            $rows = [$rows];
        }
        foreach ($rows as $row) {
            $row = $this->values($row);
            $this->run("INSERT INTO \"{$this->table}\" (\"" . implode('", "', array_keys($row)) . '") VALUES ('
                . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
        }
        return count($rows);
    }

    /** the WHERE of update() / delete(): with joins — the ids of the matching rows */
    private function writeWhere(): string
    {
        if ($this->joins === '') {
            return $this->whereSql();
        }
        return " WHERE \"id\" IN (SELECT \"{$this->table}\".\"id\" FROM \"{$this->table}\"" . $this->joins . $this->whereSql() . ')';
    }

    /** update(3, done: true) — by id; or where(...)->update(done: true) / update(['done' => true]). Returns the number of changed rows */
    public function update(...$data): int
    {
        $q = $this;
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        } elseif (isset($data[0])) {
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
        return $q->run("UPDATE \"{$this->table}\" SET $set" . $q->writeWhere(), array_merge(array_values($data), $q->args))->rowCount();
    }

    /** delete(3) — by id; or where(...)->delete() */
    public function delete(int|string|null $id = null): int
    {
        $q = $id === null ? $this : $this->where('id', $id);
        return $q->run("DELETE FROM \"{$this->table}\"" . $q->writeWhere(), $q->args)->rowCount();
    }

    /** values of one column: pluck('text') */
    public function pluck(string $col): array
    {
        return array_column($this->all(), $col);
    }
}

/**
 * The server from server.php (Phpn\Server). In tests: Site::$testing = true; require 'server.php';
 * then Site::$server->handle(new Request('GET', '/api/...')) — no network needed.
 */
final class Site
{
    public static ?\Phpn\Http\Server $server = null;
    public static bool $testing = false;
    /** @var array<string, \Closure> HTML templates: 'web/Home' => fn (array $data): string (filled in by bootstrap) */
    public static array $views = [];
    /** @var array<string, \Closure> controller methods: 'App\Controllers\X::method' => fn (Request $r): mixed */
    public static array $handlers = [];
    /** @var array<string, \Closure> middleware: 'App\Http\Auth' => fn (Request $r, callable $next) */
    public static array $middleware = [];

    /** render an HTML template: Site::view('web/Home', ['tasks' => ...]) */
    public static function view(string $name, array $data = []): string
    {
        $v = self::$views[$name] ?? self::$views["web/$name"] ?? throw new \RuntimeException("template not found: $name (views/$name.tpl)");
        return $v($data);
    }

    /** @var array<string, string> tests: cookies set by earlier responses (sessions), sent by Site::request() like a browser */
    public static array $cookies = [];

    /** shorthand request for tests: Site::request('POST', '/api/x', ['text' => 'a']) — keeps cookies between calls */
    public static function request(string $method, string $path, ?array $json = null, array $headers = []): Response
    {
        if (self::$server === null) {
            throw new \RuntimeException('no server: require server.php first (Site::$testing must be true)');
        }
        $q = [];
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $q);
        }
        $h = $json !== null ? ['content-type' => 'application/json'] : [];
        foreach ($headers as $k => $v) {
            $h[strtolower($k)] = $v;
        }
        if (self::$cookies && !isset($h['cookie'])) {
            $h['cookie'] = implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys(self::$cookies), self::$cookies));
        }
        $res = self::$server->handle(new Request($method, $path, $q, $h, $json !== null ? json_encode($json) : '', '127.0.0.1:50000'));
        foreach ((array)($res->headers['Set-Cookie'] ?? []) as $c) {
            if (preg_match('/^([^=;\s]+)=([^;]*)/', (string)$c, $m)) {
                if (str_contains($c, 'Max-Age=0')) {
                    unset(self::$cookies[$m[1]]);
                } else {
                    self::$cookies[$m[1]] = $m[2];
                }
            }
        }
        return $res;
    }
}

/** Middleware: {middleware Cors Log} */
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

/** handler result to response: POST + array/model -> 201, null -> 404, true -> 204 */
function respond(Request $r, mixed $v): mixed
{
    if ((is_array($v) || $v instanceof \JsonSerializable) && $r->method === 'POST') {
        return Response::json($v, 201);
    }
    return $v;
}

/** helper for Bearer token checks: {group "/api" middleware=Auth} — you write Auth::handle yourself */
function bearer(Request $r): ?string
{
    $h = (string)$r->header('authorization', '');
    return str_starts_with($h, 'Bearer ') ? substr($h, 7) : null;
}
