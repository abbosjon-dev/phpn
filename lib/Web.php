<?php
// phpn Web: database (query builder + automatic schema) and server helpers.
//   db()->table('task', id: 'pk', text: 'text', done: 'bool = false', created: 'now');
//   db()->task->where('done', false)->latest()->page(2)->all();
//   db()->task->create(text: 'Buy bread');   db()->task->update(3, done: true);
//   db()->task->whereIn('id', [1, 2])->all();   db()->task->latest()->paginate(2, perPage: 20);
//   db()->posts->join('users', 'users.id', '=', 'posts.user_id')->groupBy('users.name')->select('users.name')->selectRaw('COUNT(*) AS n')->get();
//   db()->posts->where(fn ($q) => $q->where('a', 1)->orWhere('b', 2))->whereIn('user_id', db()->users->select('id')->where('vip', true))->sum('views');
//   db()->users->upsert([...], ['email']);   ->increment('views');   ->chunk(500, fn (array $rows) => ...);   ->lazy()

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
    /** @var array<string, array<string, true>> table -> nullable JSON columns (null is stored as NULL, not as 'null') */
    public array $nullable = [];
    /** number of statements run through sql() and the query builder (e.g. to check eager loading in tests) */
    public int $queryCount = 0;
    /** open transaction levels (Db::transaction / beginTransaction; > 1 — nested SAVEPOINTs) */
    public int $txDepth = 0;
    /** PDO driver: sqlite | pgsql | mysql */
    public string $driver = 'sqlite';

    /** read replica (DB_READ_HOST, or the $read argument): SELECTs of the query builder go there outside transactions */
    public ?string $readDsn = null;
    private ?\PDO $readPdo = null;
    /** reconnections after a lost connection ("server closed the connection", "MySQL server has gone away") */
    public int $reconnects = 0;
    /** prepared statements kept per connection (SQL -> PDOStatement), reused by run(); 0 turns the cache off */
    public int $statementCache = 64;
    /** @var array<string, \PDOStatement> */
    private array $statements = [];
    /** the process that opened the connection: a forked HTTP worker opens its own (a socket must not be shared) */
    private int $pid = 0;
    /** connections inherited from the parent process: kept open (closing them would end the parent's session) */
    private array $inherited = [];

    public function __construct(public string $dsn, private ?string $user = null, private ?string $password = null, ?string $read = null)
    {
        $this->pdo = $this->open($dsn);
        $this->pid = getmypid();
        $this->driver = (string)$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->statementCache = 0; // a cached SQLite statement keeps its table locked (DROP TABLE would fail)
        }
        $this->readDsn = $read;
    }

    /** a new PDO connection with the session settings phpn relies on */
    private function open(string $dsn): \PDO
    {
        $pdo = new \PDO($dsn, $this->user, $this->password);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $driver = (string)$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON'); // foreign keys of Schema (->constrained()->cascadeOnDelete()) are enforced
        } elseif ($driver === 'mysql') {
            $pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')"); // "identifiers" as in SQLite / PostgreSQL
        }
        return $pdo;
    }

    /**
     * opens the default connection (db()) and runs the pending migrations. $dsn: a PDO DSN ('pgsql:host=...;dbname=...'),
     * a URL ('pgsql://user:secret@host:5432/app', 'mysql://...', 'sqlite:///abs/path.db') or a SQLite file name.
     * $read: the DSN / URL of a read replica (default: DB_READ_HOST — the same database on another host).
     */
    public static function connect(string $dsn, ?string $user = null, ?string $password = null, ?string $read = null): Db
    {
        [$dsn, $u, $p] = self::parseDsn($dsn);
        $user ??= $u;
        $password ??= $p;
        if ($read === null && (string)getenv('DB_READ_HOST') !== '' && !str_starts_with($dsn, 'sqlite:')) {
            $read = self::replicaDsn($dsn, (string)getenv('DB_READ_HOST'));
        } elseif ($read !== null) {
            $read = self::parseDsn($read)[0];
        }
        self::$default = new Db($dsn, $user, $password, $read);
        \Phpn\Migrator::migrate(self::$default); // database/migrations/*.php that have not run yet
        return self::$default;
    }

    /** the DSN of a read replica: the same DSN with another host (DB_READ_HOST) */
    public static function replicaDsn(string $dsn, string $host): string
    {
        return str_contains($dsn, 'host=')
            ? (string)preg_replace('/(^|[:;])host=[^;]*/', '${1}host=' . $host, $dsn)
            : (string)preg_replace('/^(\w+):/', '$1:host=' . $host . ';', $dsn);
    }

    /**
     * [PDO DSN, user, password] of a DSN, a URL or a file name:
     *   'app.db' -> sqlite:app.db;  'pgsql://u:p@h:5432/db?sslmode=require' -> pgsql:host=h;port=5432;dbname=db;sslmode=require
     *   'postgres://...', 'postgresql://...', 'mysql://...', 'mariadb://...', 'sqlite:///abs.db', 'sqlite::memory:'
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    public static function parseDsn(string $dsn): array
    {
        if (!preg_match('#^([a-z0-9]+)://#i', $dsn, $m)) {
            return [str_contains($dsn, ':') ? $dsn : 'sqlite:' . $dsn, null, null]; // a file name: SQLite
        }
        $scheme = strtolower($m[1]);
        $driver = match ($scheme) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new \InvalidArgumentException("unsupported database URL scheme '$scheme' (pgsql, mysql, sqlite)"),
        };
        if ($driver === 'sqlite') {
            $path = substr($dsn, strlen($m[0]));
            return ['sqlite:' . ($path === '' || $path === ':memory:' ? ':memory:' : $path), null, null];
        }
        $u = parse_url($dsn);
        if (!is_array($u) || !isset($u['host'])) {
            throw new \InvalidArgumentException('invalid database URL (expected ' . $driver . '://user:password@host:port/database)');
        }
        $parts = ['host=' . $u['host']];
        if (isset($u['port'])) {
            $parts[] = 'port=' . $u['port'];
        }
        $name = ltrim((string)($u['path'] ?? ''), '/');
        if ($name !== '') {
            $parts[] = 'dbname=' . rawurldecode($name);
        }
        if ($driver === 'mysql') {
            $parts[] = 'charset=utf8mb4';
        }
        if (isset($u['query'])) {
            parse_str((string)$u['query'], $q);
            foreach ($q as $k => $v) {
                $parts[] = $k . '=' . $v;
            }
        }
        return [$driver . ':' . implode(';', $parts), isset($u['user']) ? rawurldecode((string)$u['user']) : null,
            isset($u['pass']) ? rawurldecode((string)$u['pass']) : null];
    }

    /**
     * the database from the environment (db() and new Server() use it when no DSN is given):
     * DATABASE_URL / DB_URL, or DB_CONNECTION (sqlite | pgsql | mysql) + DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD;
     * null when none is set
     */
    public static function envDsn(): ?string
    {
        foreach (['DATABASE_URL', 'DB_URL'] as $k) {
            if ((string)getenv($k) !== '') {
                return (string)getenv($k);
            }
        }
        $conn = (string)getenv('DB_CONNECTION');
        if ($conn === '') {
            return null;
        }
        if ($conn === 'sqlite') {
            return 'sqlite:' . ((string)getenv('DB_DATABASE') ?: 'app.db');
        }
        $driver = $conn === 'mariadb' ? 'mysql' : ($conn === 'postgres' ? 'pgsql' : $conn);
        $parts = ['host=' . ((string)getenv('DB_HOST') ?: '127.0.0.1')];
        if ((string)getenv('DB_PORT') !== '') {
            $parts[] = 'port=' . getenv('DB_PORT');
        }
        if ((string)getenv('DB_DATABASE') !== '') {
            $parts[] = 'dbname=' . getenv('DB_DATABASE');
        }
        foreach (['DB_USERNAME' => 'user', 'DB_PASSWORD' => 'password'] as $env => $key) {
            if ((string)getenv($env) !== '') {
                $parts[] = $key . '=' . getenv($env);
            }
        }
        if ($driver === 'mysql') {
            $parts[] = 'charset=utf8mb4';
        }
        return $driver . ':' . implode(';', $parts);
    }

    /** a raw SQL fragment for the query builder: select(Db::raw('COUNT(*) AS n')), update(['views' => Db::raw('views + 1')]) */
    public static function raw(string $sql, array $bindings = []): Expression
    {
        return new Expression($sql, $bindings);
    }

    /**
     * runs one statement and returns it (fetch with ->fetchAll()). A lost connection outside a transaction
     * (PostgreSQL "server closed the connection", MySQL "server has gone away") reconnects and runs it again once.
     * $read: a SELECT that may go to the read replica.
     */
    public function run(string $sql, array $args = [], bool $read = false): \PDOStatement
    {
        $this->queryCount++;
        if ($this->pid !== getmypid()) {
            $this->afterFork();
        }
        $useRead = $read && $this->readDsn !== null && $this->txDepth === 0;
        for ($attempt = 0; ; $attempt++) {
            try {
                if ($useRead) {
                    $this->readPdo ??= $this->open($this->readDsn);
                    $st = $this->readPdo->prepare($sql);
                } elseif ($this->statementCache > 0) {
                    $st = $this->statements[$sql] ?? null;
                    if ($st === null) {
                        if (count($this->statements) >= $this->statementCache) {
                            $this->statements = [];
                        }
                        $st = $this->statements[$sql] = $this->pdo->prepare($sql);
                    }
                } else {
                    $st = $this->pdo->prepare($sql);
                }
                $st->execute(array_values($args));
                return $st;
            } catch (\PDOException $e) {
                if ($attempt > 0 || $this->txDepth > 0 || !self::lostConnection($e)) {
                    throw $e;
                }
                $useRead ? $this->readPdo = null : $this->reconnect();
            }
        }
    }

    /** a statement without results (DDL, SET ...); reconnects like run() */
    public function exec(string $sql): int
    {
        if ($this->pid !== getmypid()) {
            $this->afterFork();
        }
        $this->statements = []; // DDL: PostgreSQL refuses cached plans whose result columns changed
        try {
            return (int)$this->pdo->exec($sql);
        } catch (\PDOException $e) {
            if ($this->txDepth > 0 || !self::lostConnection($e)) {
                throw $e;
            }
            $this->reconnect();
            return (int)$this->pdo->exec($sql);
        }
    }

    /** the error means the connection is gone (worth reconnecting) */
    public static function lostConnection(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());
        foreach (['server closed the connection', 'no connection to the server', 'connection not open', 'terminating connection',
            'server has gone away', 'lost connection', 'error while sending', 'broken pipe', 'connection reset', 'connection refused',
            'ssl connection has been closed', 'could not send data', 'is dead or not enabled', 'connection timed out'] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }
        $state = $e instanceof \PDOException && is_array($e->errorInfo) ? (string)($e->errorInfo[0] ?? '') : '';
        return str_starts_with($state, '08') || (int)($e->errorInfo[1] ?? 0) === 2006 || (int)($e->errorInfo[1] ?? 0) === 2013;
    }

    /** closes the connection and opens a new one (the HTTP server keeps one connection per worker and calls this when it broke) */
    public function reconnect(): void
    {
        $this->statements = [];
        $this->txDepth = 0;
        $this->reconnects++;
        $this->pid = getmypid();
        $this->pdo = $this->open($this->dsn);
        $this->readPdo = null;
    }

    /** in a forked worker (new Server(workers: 4)): one connection of its own, reused by all its requests */
    private function afterFork(): void
    {
        $this->pid = getmypid();
        if (str_starts_with($this->dsn, 'sqlite::memory:') || $this->dsn === 'sqlite:') {
            return; // an in-memory database lives in the process: the worker has its own copy already
        }
        foreach ([$this->pdo, $this->readPdo] as $old) {
            if ($old === null) {
                continue;
            }
            if (property_exists($old, '__drv')) {
                $old->__drv = null; // phpn's PDO: forget the parent's socket without closing it (no Terminate message)
            }
            $this->inherited[] = $old;
        }
        $this->statements = [];
        $this->txDepth = 0;
        $this->pdo = $this->open($this->dsn);
        $this->readPdo = null;
    }

    /** the end of an HTTP request: a transaction the request left open is rolled back (the connection serves the next one) */
    public function afterRequest(): void
    {
        while ($this->txDepth > 0) {
            try {
                self::rollBack($this);
            } catch (\Throwable $e) {
                $this->txDepth = 0;
            }
        }
    }

    /** checks the connection (SELECT 1) and reconnects when it is gone — e.g. at the start of a request in a long-lived worker */
    public function ping(): bool
    {
        try {
            $this->pdo->query('SELECT 1');
            return true;
        } catch (\PDOException $e) {
            if ($this->txDepth > 0) {
                return false;
            }
            $this->reconnect();
            return true;
        }
    }

    /** raw SELECT on the default connection: Db::select('SELECT * FROM users WHERE id = ?', [1]) (rows as arrays) */
    public static function select(string $sql, array $bindings = []): array
    {
        return self::current()->run($sql, $bindings, true)->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** raw INSERT / UPDATE / DELETE / DDL on the default connection; returns the number of affected rows */
    public static function statement(string $sql, array $bindings = []): int
    {
        return self::current()->run($sql, $bindings)->rowCount();
    }

    /** the first column of the first row: Db::scalar('SELECT COUNT(*) FROM users') */
    public static function scalar(string $sql, array $bindings = []): mixed
    {
        $v = self::current()->run($sql, $bindings, true)->fetchColumn();
        return $v === false ? null : $v;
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
            if ($type === 'json' && $null) {
                $this->nullable[$__table][$col] = true;
            }
            $pg = $this->driver === 'pgsql';
            $my = $this->driver === 'mysql';
            $sql = match ($type) {
                'pk' => $pg ? 'BIGSERIAL PRIMARY KEY' : ($my ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT'),
                'int' => $pg || $my ? 'BIGINT' : 'INTEGER',
                'bool' => $my ? 'TINYINT(1)' : 'BOOLEAN',
                'float' => $pg ? 'DOUBLE PRECISION' : ($my ? 'DOUBLE' : 'REAL'),
                'now' => $pg || $my ? 'BIGINT' : 'TIMESTAMP',
                'json' => $pg ? 'JSONB' : ($my ? 'JSON' : 'JSON TEXT'),
                default => 'TEXT',
            };
            if ($type !== 'pk') {
                $zero = match ($type) {
                    'int', 'float' => '0',
                    'bool' => $pg ? 'FALSE' : '0',
                    'json' => $my ? "('null')" : "'null'",
                    default => $my ? "('')" : "''",
                };
                if ($type === 'now' && $null) {
                    $sql .= ' NULL'; // "?now": a timestamp the code sets (created_at, deleted_at ...)
                } elseif ($type === 'now') {
                    $sql .= ' NOT NULL DEFAULT ' . self::nowSql($this->driver);
                } elseif ($def !== null) {
                    $sql .= ' NOT NULL DEFAULT ' . $this->literal($type, $def);
                } elseif ($null) {
                    $sql .= ' NULL';
                } else {
                    $sql .= ' NOT NULL DEFAULT ' . $zero;
                }
            }
            $defs[$col] = "\"$col\" $sql";
        }
        $this->types[$__table] = $types;
        $this->exec("CREATE TABLE IF NOT EXISTS \"$__table\" (" . implode(', ', $defs) . ')');
        // migration: columns added later
        $have = [];
        foreach ($this->columnInfo($__table) as $c) {
            $have[$c['name']] = true;
        }
        foreach ($defs as $col => $d) {
            if (!isset($have[$col]) && $types[$col] !== 'pk') {
                $this->exec("ALTER TABLE \"$__table\" ADD COLUMN $d");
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
        $this->exec("DROP TABLE IF EXISTS \"$name\"");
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
                if ($types[$c['name']] === 'json' && $c['null']) {
                    $this->nullable[$name][$c['name']] = true; // PHP null stays SQL NULL (NOT NULL json columns get 'null')
                }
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
                ? "SELECT column_name AS name, data_type AS type, CASE WHEN column_default LIKE 'nextval(%' OR is_identity = 'YES' THEN 1 ELSE 0 END AS pk, is_nullable AS nullable"
                    . ' FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
                : "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, CASE WHEN EXTRA LIKE '%auto_increment%' THEN 1 ELSE 0 END AS pk, IS_NULLABLE AS nullable"
                    . ' FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
            $st->execute([$table]);
            $json = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $c) {
                $out[] = ['name' => (string)$c['name'], 'type' => (string)$c['type'], 'pk' => (int)$c['pk'] === 1, 'null' => $c['nullable'] === 'YES'];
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
            $out[] = ['name' => (string)$c['name'], 'type' => (string)$c['type'], 'pk' => (int)$c['pk'] === 1, 'null' => (int)$c['notnull'] === 0 && (int)$c['pk'] === 0];
        }
        return $out;
    }

    private function literal(string $type, string $v): string
    {
        $pg = $this->driver === 'pgsql';
        $s = "'" . str_replace("'", "''", trim($v, "'\"")) . "'";
        return match ($type) {
            'bool' => in_array(strtolower($v), ['true', '1'], true) ? ($pg ? 'TRUE' : '1') : ($pg ? 'FALSE' : '0'),
            'int', 'float' => (string)(0 + $v),
            default => $this->driver === 'mysql' ? "($s)" : $s, // MySQL: TEXT / JSON defaults must be expressions
        };
    }

    /** SQL for "the current time in unix seconds" (the default of `now` / ->useCurrent() columns) */
    public static function nowSql(string $driver): string
    {
        return match ($driver) {
            'pgsql' => '(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)::BIGINT)',
            'mysql' => '(UNIX_TIMESTAMP())',
            default => "(strftime('%s','now'))",
        };
    }

    public function __get(string $name): Query
    {
        return new Query($this, $name);
    }

    /** db()->from('posts'), or a subquery: db()->from(db()->posts->groupBy('user_id'), 't') */
    public function from(string|Query|\Closure $table, string $as = ''): Query
    {
        return is_string($table) && $as === '' ? new Query($this, $table) : (new Query($this, ''))->from($table, $as);
    }

    /** raw SQL: db()->sql('SELECT ... WHERE id = ?', [3]) */
    public function sql(string $sql, array $args = []): array
    {
        if (preg_match('/^\s*(CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql)) {
            $this->statements = [];
        }
        $st = $this->run($sql, $args);
        return $st->columnCount() > 0 ? $st->fetchAll(\PDO::FETCH_ASSOC) : [];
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
        if ($db->pid !== getmypid()) {
            $db->afterFork();
        }
        if ($db->txDepth === 0) {
            try {
                $db->pdo->beginTransaction();
            } catch (\PDOException $e) {
                if (!self::lostConnection($e)) {
                    throw $e;
                }
                $db->reconnect(); // a worker's connection broke between requests
                $db->pdo->beginTransaction();
            }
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

/** a raw SQL fragment (Db::raw('COUNT(*) AS n')): used as is by select / where / orderBy / update values */
final class Expression
{
    public function __construct(public string $sql, public array $bindings = [])
    {
    }

    public function __toString(): string
    {
        return $this->sql;
    }
}

/**
 * Query builder: every method returns a new copy (inside where() / join() closures the builder given to the
 * closure is changed in place, so both `fn ($q) => $q->where(...)` and `function ($q) { $q->where(...); }` work).
 * SQL is generated for the connection's driver (sqlite, pgsql, mysql); values are always bound (?).
 */
final class Query
{
    private const NONE = "\0phpn:none";
    /** @var list<array{0: string, 1: string, 2: array}> conditions: [AND|OR, sql, bindings] */
    private array $where = [];
    /** @var list<array{0: string, 1: array}> */
    private array $columns = [];
    private bool $distinct = false;
    /** @var list<array{0: string, 1: array}> */
    private array $joinList = [];
    /** @var list<array{0: string, 1: array}> */
    private array $orders = [];
    /** @var list<string> */
    private array $groups = [];
    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $havings = [];
    /** @var list<array{0: bool, 1: Query}> UNION [ALL] parts */
    private array $unions = [];
    private int $limit = 0;
    private int $offset = 0;
    private string $lock = '';
    /** FROM a subquery (fromSub): [sql, bindings] */
    private ?array $fromSub = null;
    private string $alias = '';
    /** set for the builder a where() / join() closure receives: methods change it instead of returning a copy */
    private bool $inPlace = false;

    public function __construct(private Db $db, private string $table)
    {
        if (preg_match('/^(\S+)\s+as\s+(\w+)$/i', trim($table), $m)) {
            $this->table = $m[1];
            $this->alias = $m[2];
        }
    }

    private function c(): Query
    {
        return $this->inPlace ? $this : clone $this;
    }

    /** the connection */
    public function getConnection(): Db
    {
        return $this->db;
    }

    /** the main table */
    public function getTable(): string
    {
        return $this->table;
    }

    /** a fresh builder on the same connection, changed in place (for closures) */
    private function nested(string $table = ''): Query
    {
        $q = new Query($this->db, $table !== '' ? $table : $this->table);
        $q->alias = $table !== '' ? $q->alias : $this->alias;
        $q->inPlace = true;
        return $q;
    }

    /** runs a closure on a nested builder: the closure may return the builder or change it in place */
    private function viaClosure(\Closure $fn, Query $q): Query
    {
        $r = $fn($q);
        $out = $r instanceof Query ? $r : $q;
        $out->inPlace = false;
        return $out;
    }

    // ---- identifiers ----

    /** "name" quoted (all three drivers: MySQL runs with ANSI_QUOTES) */
    public static function wrapName(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** the name columns of the main table are qualified with after a join: the alias or the table */
    private function mainName(): string
    {
        return $this->alias !== '' ? $this->alias : $this->table;
    }

    /**
     * quoted column: "col"; "table"."col" for 'table.col'; 'meta->a->b' — a JSON path (read as text);
     * after join() a plain name means the main table's column; an Expression is used as is
     */
    public function col(string|Expression $c): string
    {
        if ($c instanceof Expression) {
            return $c->sql;
        }
        $c = trim($c);
        if ($c === '*') {
            return '*';
        }
        if (str_contains($c, '->')) {
            [$base, $path] = explode('->', $c, 2);
            return $this->jsonPath($this->col($base), explode('->', $path), 'text');
        }
        if (str_contains($c, '.')) {
            [$t, $c] = explode('.', $c, 2);
            return self::wrapName($t) . '.' . ($c === '*' ? '*' : self::wrapName($c));
        }
        return $this->joinList ? self::wrapName($this->mainName()) . '.' . self::wrapName($c) : self::wrapName($c);
    }

    /** a JSON path of column SQL $col; $as: text (compare with strings), num, bool, json */
    private function jsonPath(string $col, array $keys, string $as): string
    {
        $driver = $this->db->driver;
        if ($driver === 'pgsql') {
            $sql = $col;
            foreach ($keys as $i => $k) {
                $last = $i === count($keys) - 1;
                $op = $last && $as !== 'json' ? '->>' : '->';
                $sql .= $op . (ctype_digit($k) ? $k : "'" . str_replace("'", "''", $k) . "'");
            }
            return match ($as) {
                'num' => "($sql)::numeric",
                default => "($sql)",
            };
        }
        $path = '$';
        foreach ($keys as $k) {
            $path .= ctype_digit($k) ? "[$k]" : '."' . str_replace(['"', "'"], ['\\"', "''"], $k) . '"';
        }
        if ($driver === 'mysql') {
            return $as === 'text' || $as === 'bool' ? "JSON_UNQUOTE(JSON_EXTRACT($col, '$path'))" : "JSON_EXTRACT($col, '$path')";
        }
        return "json_extract($col, '$path')";
    }

    /** a value or a subquery / expression on the right side of a condition: [sql, bindings] */
    private function operand(mixed $v): array
    {
        if ($v instanceof Query) {
            [$sql, $b] = $v->compileSelect();
            return ["($sql)", $b];
        }
        if ($v instanceof \Closure) {
            return $this->operand($this->viaClosure($v, $this->nested()));
        }
        if ($v instanceof Expression) {
            return [$v->sql, $v->bindings];
        }
        return ['?', [$this->bind($v)]];
    }

    /** a PHP value as a bound parameter (booleans: 1 / 0, arrays: JSON) */
    private function bind(mixed $v): mixed
    {
        if (is_bool($v)) {
            return (int)$v;
        }
        if (is_array($v)) {
            return json_encode($v);
        }
        if ($v instanceof \Stringable) {
            return (string)$v;
        }
        return $v;
    }

    // ---- select ----

    /** columns to return: select('posts.*', 'users.name as author', Db::raw('COUNT(*) AS n')) (default *) */
    public function select(string|Expression|array ...$cols): Query
    {
        $q = $this->c();
        $q->columns = [];
        return $q->addSelect(...$cols);
    }

    /** more columns: addSelect('email') */
    public function addSelect(string|Expression|array ...$cols): Query
    {
        $q = $this->c();
        foreach ($cols as $c) {
            foreach (is_array($c) ? $c : [$c] as $one) {
                if ($one instanceof Expression) {
                    $q->columns[] = [$one->sql, $one->bindings];
                    continue;
                }
                $as = '';
                if (preg_match('/^(.+?)\s+as\s+(\w+)$/i', trim($one), $m)) {
                    [$one, $as] = [$m[1], ' AS ' . self::wrapName($m[2])];
                }
                $q->columns[] = [$q->col($one) . $as, []];
            }
        }
        return $q;
    }

    /** selectRaw('price * ? AS gross', [1.2]) */
    public function selectRaw(string $sql, array $bindings = []): Query
    {
        return $this->addSelect(new Expression($sql, $bindings));
    }

    /** a subquery as a column: selectSub(db()->from('posts')->selectRaw('COUNT(*)')->whereColumn('posts.user_id', 'users.id'), 'posts_count') */
    public function selectSub(Query|\Closure $query, string $as): Query
    {
        [$sql, $b] = $this->operand($query);
        return $this->addSelect(new Expression("$sql AS " . self::wrapName($as), $b));
    }

    public function distinct(bool $value = true): Query
    {
        $q = $this->c();
        $q->distinct = $value;
        return $q;
    }

    /** another table: db()->from('a')->from('b') — or a subquery: from(fn ($q) => $q->from('posts')->..., 'p') */
    public function from(string|Query|\Closure $table, string $as = ''): Query
    {
        if (!is_string($table)) {
            return $this->fromSub($table, $as !== '' ? $as : 'sub');
        }
        $q = $this->c();
        $q->fromSub = null;
        $q->table = $table;
        $q->alias = '';
        if ($as !== '') {
            $q->alias = $as;
        } elseif (preg_match('/^(\S+)\s+as\s+(\w+)$/i', trim($table), $m)) {
            $q->table = $m[1];
            $q->alias = $m[2];
        }
        return $q;
    }

    /** FROM (subquery) AS alias: fromSub(db()->from('orders')->select('user_id')->selectRaw('SUM(total) AS spent')->groupBy('user_id'), 't') */
    public function fromSub(Query|\Closure $query, string $as): Query
    {
        $q = $this->c();
        $q->fromSub = $q->operand($query);
        $q->table = $as;
        $q->alias = '';
        return $q;
    }

    private function fromSql(): array
    {
        if ($this->fromSub !== null) {
            return [$this->fromSub[0] . ' AS ' . self::wrapName($this->table), $this->fromSub[1]];
        }
        return [self::wrapName($this->table) . ($this->alias !== '' ? ' AS ' . self::wrapName($this->alias) : ''), []];
    }

    // ---- joins ----

    /**
     * join('users', 'users.id', '=', 'posts.user_id') — or with a closure for more conditions:
     *   join('contacts', fn (Query $j) => $j->on('users.id', '=', 'contacts.user_id')->where('contacts.active', true))
     * After a join, plain column names in where() / orderBy() mean this (main) table's.
     */
    public function join(string|Query $table, string|\Closure $first, string $op = '=', string $second = '', string $type = 'INNER', string $as = ''): Query
    {
        $q = $this->c();
        $b = [];
        if ($table instanceof Query) {
            [$sub, $b] = $table->compileSelect();
            $target = "($sub) AS " . self::wrapName($as !== '' ? $as : 'sub');
        } elseif (preg_match('/^(\S+)\s+as\s+(\w+)$/i', trim($table), $m)) {
            $target = self::wrapName($m[1]) . ' AS ' . self::wrapName($m[2]);
        } else {
            $target = self::wrapName($table);
        }
        $type = strtoupper($type);
        if ($type === 'CROSS') {
            $q->joinList[] = [" CROSS JOIN $target", $b];
            return $q;
        }
        if ($first instanceof \Closure) {
            $clause = $q->viaClosure($first, $q->nested());
            [$on, $ob] = $clause->whereParts(false);
            $q->joinList[] = [" $type JOIN $target ON $on", array_merge($b, $ob)];
            return $q;
        }
        $q->joinList[] = [" $type JOIN $target ON " . $q->joinCol($first) . " $op " . $q->joinCol($second), $b];
        return $q;
    }

    public function leftJoin(string|Query $table, string|\Closure $first, string $op = '=', string $second = ''): Query
    {
        return $this->join($table, $first, $op, $second, 'LEFT');
    }

    /** RIGHT JOIN (SQLite 3.39+) */
    public function rightJoin(string|Query $table, string|\Closure $first, string $op = '=', string $second = ''): Query
    {
        return $this->join($table, $first, $op, $second, 'RIGHT');
    }

    public function crossJoin(string $table): Query
    {
        return $this->join($table, '', '', '', 'CROSS');
    }

    /** join a subquery: joinSub(db()->from('posts')->select('user_id')->selectRaw('MAX(id) AS last_id')->groupBy('user_id'), 'latest', 'latest.user_id', '=', 'users.id') */
    public function joinSub(Query|\Closure $query, string $as, string|\Closure $first, string $op = '=', string $second = '', string $type = 'INNER'): Query
    {
        $sub = $query instanceof \Closure ? $this->viaClosure($query, $this->nested()) : $query;
        return $this->join($sub, $first, $op, $second, $type, $as);
    }

    public function leftJoinSub(Query|\Closure $query, string $as, string|\Closure $first, string $op = '=', string $second = ''): Query
    {
        return $this->joinSub($query, $as, $first, $op, $second, 'LEFT');
    }

    /** a join condition comparing two columns (inside a join closure): on('users.id', '=', 'posts.user_id') */
    public function on(string $first, string $op, string $second = '', string $boolean = 'AND'): Query
    {
        if ($second === '') {
            [$op, $second] = ['=', $op];
        }
        $q = $this->c();
        $q->where[] = [$boolean, $q->col($first) . " $op " . $q->col($second), []];
        return $q;
    }

    public function orOn(string $first, string $op, string $second = ''): Query
    {
        return $this->on($first, $op, $second, 'OR');
    }

    private function joinCol(string $c): string
    {
        return str_contains($c, '.') ? $this->col($c) : self::wrapName($this->mainName()) . '.' . self::wrapName($c);
    }

    // ---- where ----

    /**
     * where('done', false) | where('price', '>', 100) | where(['a' => 1, 'b' => 2]) | where(fn ($q) => $q->where(...)->orWhere(...))
     * where('meta->color', 'red') — a JSON path; where('user_id', '=', db()->from('users')->select('id')->limit(1)) — a subquery
     */
    public function where(string|array|\Closure|Expression $col, mixed $op = null, mixed $val = self::NONE, string $boolean = 'AND'): Query
    {
        $q = $this->c();
        if ($col instanceof \Closure) {
            [$sql, $b] = $q->viaClosure($col, $q->nested())->whereParts(false);
            if ($sql !== '') {
                $q->where[] = [$boolean, "($sql)", $b];
            }
            return $q;
        }
        if (is_array($col)) {
            foreach ($col as $c => $v) {
                $q = is_int($c) && is_array($v) ? $q->where(...$v) : $q->where($c, $v, self::NONE, $boolean);
            }
            return $q;
        }
        if ($val === self::NONE) {
            [$op, $val] = ['=', $op];
        }
        $op = strtoupper(trim((string)$op));
        if ($op === '==') {
            $op = '=';
        }
        if ($val === null) {
            $q->where[] = [$boolean, $q->col($col) . ' IS ' . ($op === '=' || $op === 'IS' ? '' : 'NOT ') . 'NULL', []];
            return $q;
        }
        $left = $q->col($col);
        if (is_string($col) && str_contains($col, '->') && !($val instanceof Query) && !($val instanceof Expression)) {
            [$base, $path] = explode('->', $col, 2);
            if (is_bool($val)) {
                // JSON booleans: SQLite json_extract gives 1 / 0, PostgreSQL ->> and MySQL JSON_UNQUOTE give 'true' / 'false'
                $left = $q->jsonPath($q->col($base), explode('->', $path), 'bool');
                $val = $q->db->driver === 'sqlite' ? (int)$val : ($val ? 'true' : 'false');
            } elseif (is_int($val) || is_float($val)) {
                $left = $q->jsonPath($q->col($base), explode('->', $path), 'num');
            }
        }
        if ($op === 'ILIKE' && $q->db->driver !== 'pgsql') {
            [$left, $op] = ["LOWER($left)", 'LIKE'];
            $val = is_string($val) ? strtolower($val) : $val;
        }
        [$rs, $rb] = $q->operand($val);
        $q->where[] = [$boolean, "$left $op $rs", $rb];
        return $q;
    }

    public function orWhere(string|array|\Closure|Expression $col, mixed $op = null, mixed $val = self::NONE): Query
    {
        return $this->where($col, $op, $val, 'OR');
    }

    /** NOT (...): whereNot(fn ($q) => $q->where('a', 1)->orWhere('b', 2)) */
    public function whereNot(string|array|\Closure $col, mixed $op = null, mixed $val = self::NONE, string $boolean = 'AND'): Query
    {
        [$sql, $b] = $this->nested()->where($col, $op, $val)->whereParts(false);
        $q = $this->c();
        $q->where[] = [$boolean, "NOT ($sql)", $b];
        return $q;
    }

    public function orWhereNot(string|array|\Closure $col, mixed $op = null, mixed $val = self::NONE): Query
    {
        return $this->whereNot($col, $op, $val, 'OR');
    }

    /** raw condition: whereRaw('price > ? * 2', [10]) */
    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'AND'): Query
    {
        $q = $this->c();
        $q->where[] = [$boolean, $sql, array_map(fn ($v) => $this->bind($v), $bindings)];
        return $q;
    }

    public function orWhereRaw(string $sql, array $bindings = []): Query
    {
        return $this->whereRaw($sql, $bindings, 'OR');
    }

    /** compares two columns: whereColumn('updated_at', '>', 'created_at') */
    public function whereColumn(string $first, string $op, string $second = '', string $boolean = 'AND'): Query
    {
        return $this->on($first, $op, $second, $boolean);
    }

    public function orWhereColumn(string $first, string $op, string $second = ''): Query
    {
        return $this->on($first, $op, $second, 'OR');
    }

    /** whereIn('id', [1, 2, 3]) — column IN (...); an empty list matches nothing; a builder / closure: IN (subquery) */
    public function whereIn(string|Expression $col, array|Query|\Closure $values, string $boolean = 'AND', bool $not = false): Query
    {
        $q = $this->c();
        $in = $not ? ' NOT IN ' : ' IN ';
        if (!is_array($values)) {
            [$sql, $b] = $q->operand($values);
            $q->where[] = [$boolean, $q->col($col) . $in . $sql, $b];
            return $q;
        }
        if (!$values) {
            $q->where[] = [$boolean, $not ? '1 = 1' : '0 = 1', []];
            return $q;
        }
        $q->where[] = [$boolean, $q->col($col) . $in . '(' . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_map(fn ($v) => $this->bind($v), array_values($values))];
        return $q;
    }

    public function whereNotIn(string|Expression $col, array|Query|\Closure $values): Query
    {
        return $this->whereIn($col, $values, 'AND', true);
    }

    public function orWhereIn(string|Expression $col, array|Query|\Closure $values): Query
    {
        return $this->whereIn($col, $values, 'OR');
    }

    public function orWhereNotIn(string|Expression $col, array|Query|\Closure $values): Query
    {
        return $this->whereIn($col, $values, 'OR', true);
    }

    public function whereNull(string $col, string $boolean = 'AND', bool $not = false): Query
    {
        $q = $this->c();
        $q->where[] = [$boolean, $q->col($col) . ($not ? ' IS NOT NULL' : ' IS NULL'), []];
        return $q;
    }

    public function whereNotNull(string $col): Query
    {
        return $this->whereNull($col, 'AND', true);
    }

    public function orWhereNull(string $col): Query
    {
        return $this->whereNull($col, 'OR');
    }

    public function orWhereNotNull(string $col): Query
    {
        return $this->whereNull($col, 'OR', true);
    }

    /** whereBetween('price', [10, 20]) — inclusive */
    public function whereBetween(string $col, array $range, string $boolean = 'AND', bool $not = false): Query
    {
        $q = $this->c();
        [$a, $b] = array_values($range);
        $q->where[] = [$boolean, $q->col($col) . ($not ? ' NOT' : '') . ' BETWEEN ? AND ?', [$q->bind($a), $q->bind($b)]];
        return $q;
    }

    public function whereNotBetween(string $col, array $range): Query
    {
        return $this->whereBetween($col, $range, 'AND', true);
    }

    public function orWhereBetween(string $col, array $range): Query
    {
        return $this->whereBetween($col, $range, 'OR');
    }

    /** EXISTS (subquery): whereExists(fn ($q) => $q->from('orders')->whereColumn('orders.user_id', 'users.id')) */
    public function whereExists(Query|\Closure $query, string $boolean = 'AND', bool $not = false): Query
    {
        $q = $this->c();
        $sub = $query instanceof \Closure ? $q->viaClosure($query, $q->nested()) : $query;
        if (!$sub->columns) {
            $sub = $sub->select(new Expression('1'));
        }
        [$sql, $b] = $sub->compileSelect();
        $q->where[] = [$boolean, ($not ? 'NOT ' : '') . "EXISTS ($sql)", $b];
        return $q;
    }

    public function whereNotExists(Query|\Closure $query): Query
    {
        return $this->whereExists($query, 'AND', true);
    }

    public function orWhereExists(Query|\Closure $query): Query
    {
        return $this->whereExists($query, 'OR');
    }

    /**
     * a JSON array contains a value: whereJsonContains('meta->tags', 'php') or ('tags', ['a', 'b']) (all of them)
     * — PostgreSQL @>, MySQL JSON_CONTAINS, SQLite json_each
     */
    public function whereJsonContains(string $col, mixed $value, string $boolean = 'AND', bool $not = false): Query
    {
        $q = $this->c();
        [$base, $path] = str_contains($col, '->') ? explode('->', $col, 2) : [$col, ''];
        $keys = $path === '' ? [] : explode('->', $path);
        $driver = $q->db->driver;
        if ($driver === 'pgsql') {
            $target = $keys ? $q->jsonPath($q->col($base), $keys, 'json') : $q->col($base);
            $sql = "($target)::jsonb @> ?::jsonb";
            $b = [json_encode($value)];
        } elseif ($driver === 'mysql') {
            $jp = '$';
            foreach ($keys as $k) {
                $jp .= ctype_digit($k) ? "[$k]" : '."' . $k . '"';
            }
            $sql = 'JSON_CONTAINS(' . $q->col($base) . ", ?, '" . str_replace("'", "''", $jp) . "')";
            $b = [json_encode($value)];
        } else {
            $jp = '$';
            foreach ($keys as $k) {
                $jp .= ctype_digit($k) ? "[$k]" : '."' . $k . '"';
            }
            $parts = [];
            $b = [];
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $v) {
                $parts[] = 'EXISTS (SELECT 1 FROM json_each(' . $q->col($base) . ", '" . str_replace("'", "''", $jp) . "') WHERE value = ?)";
                $b[] = is_bool($v) ? (int)$v : (is_array($v) ? json_encode($v) : $v);
            }
            $sql = $parts ? '(' . implode(' AND ', $parts) . ')' : '1 = 1';
        }
        $q->where[] = [$boolean, ($not ? 'NOT ' : '') . $sql, $b];
        return $q;
    }

    public function whereJsonDoesntContain(string $col, mixed $value): Query
    {
        return $this->whereJsonContains($col, $value, 'AND', true);
    }

    /** the length of a JSON array: whereJsonLength('meta->tags', '>', 1) */
    public function whereJsonLength(string $col, mixed $op, mixed $val = self::NONE): Query
    {
        if ($val === self::NONE) {
            [$op, $val] = ['=', $op];
        }
        [$base, $path] = str_contains($col, '->') ? explode('->', $col, 2) : [$col, ''];
        $keys = $path === '' ? [] : explode('->', $path);
        $target = $keys ? $this->jsonPath($this->col($base), $keys, 'json') : $this->col($base);
        $fn = match ($this->db->driver) {
            'pgsql' => "jsonb_array_length(($target)::jsonb)",
            'mysql' => "JSON_LENGTH($target)",
            default => "json_array_length($target)",
        };
        return $this->whereRaw("$fn $op ?", [$val]);
    }

    /** text search (LIKE %s%, case-insensitive on all three databases; empty text — no condition) */
    public function search(string $col, string $text): Query
    {
        if ($text === '') {
            return $this;
        }
        return $this->db->driver === 'pgsql' ? $this->where($col, 'ILIKE', '%' . $text . '%') : $this->where($col, 'LIKE', '%' . $text . '%');
    }

    /** applies $fn when $value is truthy: when($q !== '', fn ($query) => $query->search('title', $q)) */
    public function when(mixed $value, \Closure $fn, ?\Closure $otherwise = null): Query
    {
        if ($value) {
            $r = $fn(clone $this, $value);
            return $r instanceof Query ? $r : $this;
        }
        if ($otherwise !== null) {
            $r = $otherwise(clone $this, $value);
            return $r instanceof Query ? $r : $this;
        }
        return $this;
    }

    public function unless(mixed $value, \Closure $fn, ?\Closure $otherwise = null): Query
    {
        return $this->when(!$value, $fn, $otherwise);
    }

    // ---- grouping, ordering, limits ----

    public function groupBy(string|Expression ...$cols): Query
    {
        $q = $this->c();
        foreach ($cols as $c) {
            $q->groups[] = $q->col($c);
        }
        return $q;
    }

    public function groupByRaw(string $sql): Query
    {
        return $this->groupBy(new Expression($sql));
    }

    /** having('total', '>', 100) — on PostgreSQL use the expression (havingRaw('SUM(price) > ?', [100])), not an alias */
    public function having(string|Expression $col, mixed $op = null, mixed $val = self::NONE, string $boolean = 'AND'): Query
    {
        if ($val === self::NONE) {
            [$op, $val] = ['=', $op];
        }
        $q = $this->c();
        $left = $col instanceof Expression ? $col->sql : (str_contains($col, '(') ? $col : $q->col($col));
        [$rs, $rb] = $q->operand($val);
        $q->havings[] = [$boolean, "$left $op $rs", $rb];
        return $q;
    }

    public function orHaving(string|Expression $col, mixed $op = null, mixed $val = self::NONE): Query
    {
        return $this->having($col, $op, $val, 'OR');
    }

    public function havingRaw(string $sql, array $bindings = [], string $boolean = 'AND'): Query
    {
        $q = $this->c();
        $q->havings[] = [$boolean, $sql, array_map(fn ($v) => $this->bind($v), $bindings)];
        return $q;
    }

    /** orderBy('name'), orderBy('created_at', 'desc'), orderBy(Db::raw('LENGTH(name)')); several calls add more keys */
    public function orderBy(string|Expression $col, string $dir = 'asc'): Query
    {
        $q = $this->c();
        $q->orders[] = [$q->col($col) . ' ' . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC'), $col instanceof Expression ? $col->bindings : []];
        return $q;
    }

    public function orderByDesc(string|Expression $col): Query
    {
        return $this->orderBy($col, 'desc');
    }

    public function orderByRaw(string $sql, array $bindings = []): Query
    {
        $q = $this->c();
        $q->orders[] = [$sql, $bindings];
        return $q;
    }

    public function inRandomOrder(): Query
    {
        return $this->orderByRaw($this->db->driver === 'mysql' ? 'RAND()' : 'RANDOM()');
    }

    /** removes the ordering (and orders by $col when given) */
    public function reorder(string $col = '', string $dir = 'asc'): Query
    {
        $q = $this->c();
        $q->orders = [];
        return $col === '' ? $q : $q->orderBy($col, $dir);
    }

    public function latest(string $col = 'id'): Query
    {
        return $this->orderBy($col, 'desc');
    }

    public function oldest(string $col = 'id'): Query
    {
        return $this->orderBy($col, 'asc');
    }

    public function limit(int $n, int $offset = -1): Query
    {
        $q = $this->c();
        $q->limit = max(0, $n);
        if ($offset >= 0) {
            $q->offset = $offset;
        }
        return $q;
    }

    public function offset(int $n): Query
    {
        $q = $this->c();
        $q->offset = max(0, $n);
        return $q;
    }

    public function take(int $n): Query
    {
        return $this->limit($n);
    }

    public function skip(int $n): Query
    {
        return $this->offset($n);
    }

    /** pagination: page(2) — records 21..40 */
    public function page(int $n, int $per = 20): Query
    {
        return $this->limit($per, max(0, $n - 1) * $per);
    }

    public function forPage(int $n, int $per = 20): Query
    {
        return $this->page($n, $per);
    }

    /** SELECT ... FOR UPDATE (PostgreSQL / MySQL; SQLite locks the whole database in a write transaction anyway) */
    public function lockForUpdate(): Query
    {
        $q = $this->c();
        $q->lock = $q->db->driver === 'sqlite' ? '' : ' FOR UPDATE';
        return $q;
    }

    /** SELECT ... FOR SHARE / LOCK IN SHARE MODE */
    public function sharedLock(): Query
    {
        $q = $this->c();
        $q->lock = match ($q->db->driver) { 'pgsql' => ' FOR SHARE', 'mysql' => ' LOCK IN SHARE MODE', default => '' };
        return $q;
    }

    /** UNION (or UNION ALL) with another query; orderBy() / limit() after it apply to the whole result */
    public function union(Query|\Closure $query, bool $all = false): Query
    {
        $q = $this->c();
        $q->unions[] = [$all, $query instanceof \Closure ? $q->viaClosure($query, $q->nested()) : $query];
        return $q;
    }

    public function unionAll(Query|\Closure $query): Query
    {
        return $this->union($query, true);
    }

    /** orderBy() was used */
    public function hasOrders(): bool
    {
        return (bool)$this->orders;
    }

    /** select() / addSelect() was used */
    public function hasColumns(): bool
    {
        return (bool)$this->columns;
    }

    /** the conditions so far as one group when they contain OR (so that conditions added later apply to all of them) */
    /** number of conditions (ModelQuery marks a relation's own conditions with it) */
    public function whereCount(): int
    {
        return count($this->where);
    }

    /**
     * the conditions after the first $from ones in parentheses when they contain an OR (a relation's key condition
     * stays outside: $user->posts()->where(a)->orWhere(b) -> user_id = ? AND (a OR b))
     */
    public function groupWheresFrom(int $from): Query
    {
        $rest = array_slice($this->where, $from);
        $or = false;
        foreach ($rest as $w) {
            $or = $or || $w[0] === 'OR';
        }
        if ($from <= 0 || !$or) {
            return $this;
        }
        $q = $this->c();
        $q->where = $rest;
        $q->where[0][0] = 'AND';
        [$sql, $b] = $q->whereParts(false);
        $q->where = [...array_slice($this->where, 0, $from), ['AND', "($sql)", $b]];
        return $q;
    }

    public function groupWheres(): Query
    {
        $or = false;
        foreach ($this->where as $i => $w) {
            $or = $or || ($i > 0 && $w[0] === 'OR');
        }
        if (!$or) {
            return $this;
        }
        $q = $this->c();
        [$sql, $b] = $this->whereParts(false);
        $q->where = [['AND', "($sql)", $b]];
        return $q;
    }

    // ---- SQL ----

    /** [sql, bindings] of the conditions (without WHERE) */
    private function whereParts(bool $prefix = true): array
    {
        if (!$this->where) {
            return ['', []];
        }
        $sql = '';
        $b = [];
        foreach ($this->where as $i => $w) {
            $sql .= ($i === 0 ? '' : ' ' . $w[0] . ' ') . $w[1];
            foreach ($w[2] as $v) {
                $b[] = $v;
            }
        }
        return [$prefix ? " WHERE $sql" : $sql, $b];
    }

    private function limitSql(): string
    {
        if ($this->limit > 0) {
            return " LIMIT {$this->limit}" . ($this->offset > 0 ? " OFFSET {$this->offset}" : '');
        }
        if ($this->offset > 0) {
            return match ($this->db->driver) {
                'mysql' => " LIMIT 18446744073709551615 OFFSET {$this->offset}",
                'sqlite' => " LIMIT -1 OFFSET {$this->offset}",
                default => " OFFSET {$this->offset}",
            };
        }
        return '';
    }

    /** @return array{0: string, 1: list<mixed>} the SELECT statement and its bindings */
    public function compileSelect(?string $columns = null, bool $withOrder = true): array
    {
        $b = [];
        if ($columns === null) {
            $cols = [];
            foreach ($this->columns as [$c, $cb]) {
                $cols[] = $c;
                array_push($b, ...$cb);
            }
            $columns = $cols ? implode(', ', $cols) : '*';
        }
        [$from, $fb] = $this->fromSql();
        array_push($b, ...$fb);
        $sql = 'SELECT ' . ($this->distinct ? 'DISTINCT ' : '') . $columns . ' FROM ' . $from;
        foreach ($this->joinList as [$j, $jb]) {
            $sql .= $j;
            array_push($b, ...$jb);
        }
        [$w, $wb] = $this->whereParts();
        $sql .= $w;
        array_push($b, ...$wb);
        if ($this->groups) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }
        if ($this->havings) {
            $h = '';
            foreach ($this->havings as $i => [$bool, $hs, $hb]) {
                $h .= ($i === 0 ? '' : " $bool ") . $hs;
                array_push($b, ...$hb);
            }
            $sql .= " HAVING $h";
        }
        foreach ($this->unions as [$all, $u]) {
            [$us, $ub] = $u->compileSelect();
            if ($u->orders || $u->limit > 0 || $u->offset > 0 || $u->unions) {
                $us = "SELECT * FROM ($us) AS " . self::wrapName('phpn_u' . count($b));
            }
            $sql .= ($all ? ' UNION ALL ' : ' UNION ') . $us;
            array_push($b, ...$ub);
        }
        if ($withOrder) {
            if ($this->orders) {
                $o = [];
                foreach ($this->orders as [$os, $ob]) {
                    $o[] = $os;
                    array_push($b, ...$ob);
                }
                $sql .= ' ORDER BY ' . implode(', ', $o);
            }
            $sql .= $this->limitSql() . $this->lock;
        }
        return [$sql, $b];
    }

    /** the SELECT this query runs (with ? placeholders) — for debugging */
    public function toSql(): string
    {
        return $this->compileSelect()[0];
    }

    /** the values bound to the ? of toSql() */
    public function getBindings(): array
    {
        return $this->compileSelect()[1];
    }

    private function run(string $sql, array $args, bool $read = false): \PDOStatement
    {
        return $this->db->run($sql, $args, $read);
    }

    // ---- reading ----

    /** cast a fetched row to the schema types of this table (columns it does not have are left as they are) */
    public function castRow(array $row): array
    {
        $types = $this->fromSub === null ? $this->db->typesOf($this->table) : [];
        if (!$types) {
            return $row;
        }
        foreach ($row as $k => $v) {
            if ($v === null) {
                continue;
            }
            $row[$k] = match ($types[$k] ?? '') {
                'pk', 'int' => (int)$v,
                'now' => is_numeric($v) ? (int)$v : $v, // unix seconds (a date string written by hand stays a string)
                'bool' => is_string($v) && !is_numeric($v) ? in_array(strtolower($v), ['t', 'true', 'y', 'yes', 'on'], true) : (bool)(int)$v,
                'float' => (float)$v,
                'json' => is_string($v) ? json_decode($v, true) : $v,
                default => $v,
            };
        }
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        [$sql, $b] = $this->compileSelect();
        $out = [];
        foreach ($this->run($sql, $b, $this->lock === '')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = $this->castRow($row);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        return $this->all();
    }

    /** one page of rows plus the total: db()->tasks->latest()->paginate(2, perPage: 20) — see \Phpn\Paginator */
    public function paginate(int $page = 0, int $perPage = 20): \Phpn\Paginator
    {
        [$page, $auto] = \Phpn\Paginator::resolvePage($page); // 0: the request's ?page= (with links)
        $perPage = max(1, $perPage);
        $total = $this->count();
        $data = $total > ($page - 1) * $perPage ? $this->page($page, $perPage)->all() : [];
        $p = new \Phpn\Paginator($data, $page, $perPage, $total);
        return $auto ? $p->withLinks() : $p;
    }

    /** a page without the total (no COUNT; perPage + 1 rows): simplePaginate(2, perPage: 20) — see \Phpn\SimplePaginator */
    public function simplePaginate(int $page = 0, int $perPage = 20): \Phpn\SimplePaginator
    {
        [$page, $auto] = \Phpn\Paginator::resolvePage($page);
        $perPage = max(1, $perPage);
        $rows = $this->limit($perPage + 1, ($page - 1) * $perPage)->all();
        $more = count($rows) > $perPage;
        if ($more) {
            array_pop($rows);
        }
        $p = new \Phpn\SimplePaginator($rows, $page, $perPage, $more);
        return $auto ? $p->withLinks() : $p;
    }

    /**
     * keyset pagination (no COUNT, stable while rows are added): cursorPaginate(20, $r->query('cursor'))
     * — ordered by the query's orderBy() columns (default: id); see \Phpn\CursorPaginator
     */
    public function cursorPaginate(int $perPage = 20, ?string $cursor = null): \Phpn\CursorPaginator
    {
        return \Phpn\CursorPaginator::run($this, max(1, $perPage), $cursor, fn (Query $q) => $q->all());
    }

    /** the orderBy() columns as [column, desc] (cursorPaginate()); plain columns only */
    public function orderColumns(): array
    {
        $out = [];
        foreach ($this->orders as [$sql]) {
            if (!preg_match('/^((?:"[^"]+"\.)?"([^"]+)") (ASC|DESC)$/', $sql, $m)) {
                throw new \LogicException('cursorPaginate(): order by plain columns only (got ' . $sql . ')');
            }
            $out[] = [$m[1], $m[2], $m[3] === 'DESC'];
        }
        return $out;
    }

    public function first(): ?array
    {
        return $this->limit(1)->all()[0] ?? null;
    }

    /** first() or a 404 HttpError */
    public function firstOrFail(): array
    {
        return $this->first() ?? throw new HttpError('Not found', 404);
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

    /** one column of the first row: value('email') */
    public function value(string $col): mixed
    {
        $row = $this->select($col)->first();
        return $row === null ? null : array_values($row)[0];
    }

    /** values of one column: pluck('title'), or keyed by another: pluck('title', 'id') */
    public function pluck(string $col, ?string $key = null): array
    {
        $rows = $this->all();
        $c = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
        if ($key === null) {
            return array_column($rows, preg_replace('/^.+\s+as\s+/i', '', $c));
        }
        $k = str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key;
        $out = [];
        foreach ($rows as $r) {
            $out[$r[$k]] = $r[$c];
        }
        return $out;
    }

    /** an aggregate over the query: grouped / distinct / union queries are counted as a subquery */
    public function aggregate(string $fn, string|Expression $col = '*'): mixed
    {
        $fn = strtoupper($fn);
        $c = $col === '*' ? '*' : $this->col($col);
        if ($this->groups || $this->distinct || $this->unions || $this->havings || $this->limit > 0 || $this->offset > 0) {
            if ($this->distinct && $col !== '*' && !$this->groups && !$this->unions) {
                $inner = $this->select($col);
                $c = self::wrapName(is_string($col) ? (str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col) : 'v');
            } else {
                // grouped without columns: SELECT the group keys (PostgreSQL refuses SELECT * ... GROUP BY)
                $inner = $this->groups && !$this->hasColumns() && $col === '*' ? $this->selectRaw(implode(', ', $this->groups)) : $this;
                $c = $col === '*' ? '*' : self::wrapName(is_string($col) ? (str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col) : 'v');
            }
            [$sub, $b] = $inner->compileSelect(null, $this->limit > 0 || $this->offset > 0);
            $sql = "SELECT $fn($c) AS aggregate FROM ($sub) AS phpn_agg";
        } else {
            [$sql, $b] = $this->compileSelect("$fn($c) AS aggregate", false);
        }
        $v = $this->run($sql, $b, true)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** count() / count('email') (non-null values) */
    public function count(string|Expression $col = '*'): int
    {
        return (int)$this->aggregate('COUNT', $col);
    }

    /** SUM: an int for integer columns, a float otherwise (0 for no rows) */
    public function sum(string|Expression $col): int|float
    {
        return self::number($this->aggregate('SUM', $col)) ?? 0;
    }

    public function avg(string|Expression $col): ?float
    {
        $v = $this->aggregate('AVG', $col);
        return $v === null ? null : (float)$v;
    }

    public function average(string|Expression $col): ?float
    {
        return $this->avg($col);
    }

    public function min(string|Expression $col): mixed
    {
        return $this->castAggregate($col, $this->aggregate('MIN', $col));
    }

    public function max(string|Expression $col): mixed
    {
        return $this->castAggregate($col, $this->aggregate('MAX', $col));
    }

    private function castAggregate(string|Expression $col, mixed $v): mixed
    {
        if ($v === null || !is_string($col) || str_contains($col, '.') || str_contains($col, '->')) {
            return is_string($v) && is_numeric($v) && $col instanceof Expression ? self::number($v) : $v;
        }
        return $this->castRow([$col => $v])[$col];
    }

    /** a numeric database value as int (whole numbers) or float */
    private static function number(mixed $v): int|float|null
    {
        if ($v === null) {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        $s = (string)$v;
        if (preg_match('/^-?\d+$/', $s)) {
            return (int)$s;
        }
        if (preg_match('/^(-?\d+)\.0+$/', $s, $m)) {
            return (int)$m[1]; // PostgreSQL / MySQL SUM of integers: NUMERIC / DECIMAL
        }
        return (float)$s;
    }

    public function exists(): bool
    {
        [$sql, $b] = $this->compileSelect('1', false);
        return $this->run($sql . ' LIMIT 1', $b, true)->fetchColumn() !== false;
    }

    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    /**
     * calls $fn with every $size rows (ordered by id unless the query has an order) until it returns false:
     *   db()->users->chunk(500, function (array $rows, int $page) { ... });   returns false when stopped early
     */
    public function chunk(int $size, \Closure $fn): bool
    {
        $q = $this->orders ? $this : $this->orderBy('id');
        for ($page = 1; ; $page++) {
            $rows = $q->forPage($page, $size)->all();
            if (!$rows) {
                return true;
            }
            if ($fn($rows, $page) === false) {
                return false;
            }
            if (count($rows) < $size) {
                return true;
            }
        }
    }

    /** chunk() by "WHERE id > last id" — safe when $fn changes the rows it gets (e.g. updates the column the query filters on) */
    public function chunkById(int $size, \Closure $fn, string $col = 'id'): bool
    {
        $last = null;
        $key = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
        for ($page = 1; ; $page++) {
            $q = $this->reorder()->orderBy($col);
            if ($last !== null) {
                $q = $q->where($col, '>', $last);
            }
            $rows = $q->limit($size)->all();
            if (!$rows) {
                return true;
            }
            if ($fn($rows, $page) === false) {
                return false;
            }
            $last = $rows[count($rows) - 1][$key];
            if (count($rows) < $size) {
                return true;
            }
        }
    }

    /** every row, one at a time, read $size rows per query: foreach (db()->logs->lazy() as $row) — keeps memory flat */
    public function lazy(int $size = 1000): \Generator
    {
        $q = $this->orders ? $this : $this->orderBy('id');
        for ($page = 1; ; $page++) {
            $rows = $q->forPage($page, $size)->all();
            foreach ($rows as $row) {
                yield $row;
            }
            if (count($rows) < $size) {
                return;
            }
        }
    }

    /** lazy() by id (see chunkById()) */
    public function lazyById(int $size = 1000, string $col = 'id'): \Generator
    {
        $last = null;
        $key = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
        while (true) {
            $q = $this->reorder()->orderBy($col);
            if ($last !== null) {
                $q = $q->where($col, '>', $last);
            }
            $rows = $q->limit($size)->all();
            foreach ($rows as $row) {
                yield $row;
            }
            if (count($rows) < $size) {
                return;
            }
            $last = $rows[count($rows) - 1][$key];
        }
    }

    /** calls $fn($row) for every row (read in chunks); stops when it returns false */
    public function each(\Closure $fn, int $size = 1000): bool
    {
        return $this->chunk($size, function (array $rows) use ($fn) {
            foreach ($rows as $row) {
                if ($fn($row) === false) {
                    return false;
                }
            }
            return true;
        });
    }

    // ---- writing ----

    private function values(array $data): array
    {
        $types = $this->db->typesOf($this->table);
        foreach ($data as $k => $v) {
            if ($v instanceof Expression) {
                continue;
            }
            if (is_bool($v)) {
                $data[$k] = (int)$v;
            } elseif (is_array($v) || (($types[$k] ?? '') === 'json' && ($v !== null || !isset($this->db->nullable[$this->table][$k])))) {
                $data[$k] = json_encode($v);
            } elseif ($v instanceof \Stringable) {
                $data[$k] = (string)$v;
            }
        }
        return $data;
    }

    /** "INSERT INTO t (cols) VALUES (...), (...)" for rows with the same columns: [sql, bindings] */
    private function insertSql(array $rows, string $verb = 'INSERT'): array
    {
        $cols = array_keys($rows[0]);
        $b = [];
        $tuples = [];
        foreach ($rows as $row) {
            $ph = [];
            foreach ($cols as $c) {
                $v = $row[$c] ?? null;
                if ($v instanceof Expression) {
                    $ph[] = $v->sql;
                    array_push($b, ...$v->bindings);
                } else {
                    $ph[] = '?';
                    $b[] = $v;
                }
            }
            $tuples[] = '(' . implode(', ', $ph) . ')';
        }
        $t = self::wrapName($this->table);
        if (!$cols) {
            return ["$verb INTO $t " . ($this->db->driver === 'mysql' ? '() VALUES ()' : 'DEFAULT VALUES'), []];
        }
        return ["$verb INTO $t (" . implode(', ', array_map(fn ($c) => self::wrapName((string)$c), $cols)) . ') VALUES ' . implode(', ', $tuples), $b];
    }

    /** rows -> groups of rows with the same columns, at most $max bound values per statement */
    private function batches(array $rows): array
    {
        if ($rows && !array_is_list($rows)) {
            $rows = [$rows];
        }
        $out = [];
        $cur = [];
        $keys = null;
        foreach ($rows as $row) {
            $row = $this->values($row);
            $k = implode("\0", array_keys($row));
            $per = max(1, intdiv(900, max(1, count($row))));
            if ($cur && ($k !== $keys || count($cur) >= $per)) {
                $out[] = $cur;
                $cur = [];
            }
            $keys = $k;
            $cur[] = $row;
        }
        if ($cur) {
            $out[] = $cur;
        }
        return $out;
    }

    /** new record: create(text: 'Bread') or create(['text' => 'Bread']); returns the created row */
    public function create(...$data): array
    {
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        $data = $this->values($data);
        [$sql, $b] = $this->insertSql([$data]);
        if ($this->db->driver === 'pgsql') {
            // RETURNING: no LASTVAL() (which fails for tables without a sequence and would abort the transaction)
            $row = $this->run($sql . ' RETURNING *', $b)->fetch(\PDO::FETCH_ASSOC);
            return is_array($row) ? $this->castRow($row) : $data;
        }
        $this->run($sql, $b);
        $id = $this->db->pdo->lastInsertId();
        return ($id !== false && $id !== '' && $id !== '0' ? $this->find((int)$id) : null) ?? $this->castRow($data);
    }

    /** inserts one row and returns its id */
    public function insertGetId(array $data, string $key = 'id'): int
    {
        [$sql, $b] = $this->insertSql([$this->values($data)]);
        if ($this->db->driver === 'pgsql') {
            return (int)$this->run($sql . ' RETURNING ' . self::wrapName($key), $b)->fetchColumn();
        }
        $this->run($sql, $b);
        return (int)$this->db->pdo->lastInsertId();
    }

    /** inserts rows as they are (no read back, e.g. a table without an id): insert(['a' => 1]) or insert([[...], [...]]) */
    public function insert(array $rows): int
    {
        $n = 0;
        foreach ($this->batches($rows) as $batch) {
            [$sql, $b] = $this->insertSql($batch);
            $this->run($sql, $b);
            $n += count($batch);
        }
        return $n;
    }

    /** inserts rows, skipping those that would break a unique key / primary key; returns the number inserted */
    public function insertOrIgnore(array $rows): int
    {
        $n = 0;
        foreach ($this->batches($rows) as $batch) {
            [$sql, $b] = match ($this->db->driver) {
                'mysql' => $this->insertSql($batch, 'INSERT IGNORE'),
                'sqlite' => $this->insertSql($batch, 'INSERT OR IGNORE'),
                default => $this->insertSql($batch),
            };
            if ($this->db->driver === 'pgsql') {
                $sql .= ' ON CONFLICT DO NOTHING';
            }
            $n += $this->run($sql, $b)->rowCount();
        }
        return $n;
    }

    /**
     * insert or update by a unique key: upsert([['email' => 'a@x', 'name' => 'A']], ['email'], ['name'])
     * $update: the columns to change when the row exists (default: every column except $uniqueBy); returns affected rows
     * (MySQL counts an updated row twice)
     */
    public function upsert(array $rows, string|array $uniqueBy, ?array $update = null): int
    {
        $uniqueBy = (array)$uniqueBy;
        $n = 0;
        foreach ($this->batches($rows) as $batch) {
            [$sql, $b] = $this->insertSql($batch);
            $cols = $update ?? array_values(array_diff(array_keys($batch[0]), $uniqueBy));
            $set = [];
            foreach ($cols as $k => $c) {
                if ($c instanceof Expression || !is_int($k)) {
                    // ['views' => Db::raw('views + 1')] or ['name' => 'fixed']
                    [$es, $eb] = $this->operand($c);
                    $set[] = self::wrapName((string)$k) . " = $es";
                    array_push($b, ...$eb);
                    continue;
                }
                $set[] = self::wrapName($c) . ' = ' . ($this->db->driver === 'mysql' ? 'VALUES(' . self::wrapName($c) . ')' : 'excluded.' . self::wrapName($c));
            }
            if ($this->db->driver === 'mysql') {
                $sql .= ' ON DUPLICATE KEY UPDATE ' . ($set ? implode(', ', $set) : self::wrapName($uniqueBy[0]) . ' = ' . self::wrapName($uniqueBy[0]));
            } else {
                $sql .= ' ON CONFLICT (' . implode(', ', array_map(fn ($c) => self::wrapName($c), $uniqueBy)) . ') DO '
                    . ($set ? 'UPDATE SET ' . implode(', ', $set) : 'NOTHING');
            }
            $n += $this->run($sql, $b)->rowCount();
        }
        return $n;
    }

    /** updates the row matching $attributes, or inserts $attributes + $values */
    public function updateOrInsert(array $attributes, array $values = []): bool
    {
        if ($this->where($attributes)->exists()) {
            return !$values || $this->where($attributes)->update($values) >= 0;
        }
        $this->insert($attributes + $values);
        return true;
    }

    /** the WHERE of update() / delete(): with joins — the ids of the matching rows */
    private function writeWhere(): array
    {
        if (!$this->joinList) {
            return $this->whereParts();
        }
        [$sub, $b] = $this->compileSelect(self::wrapName($this->mainName()) . '.' . self::wrapName('id'), false);
        if ($this->db->driver === 'mysql') {
            // MySQL cannot read the table it changes in a subquery (error 1093) — unless it is a derived table
            $sub = "SELECT \"id\" FROM ($sub) AS phpn_ids";
        }
        return [" WHERE \"id\" IN ($sub)", $b];
    }

    /** update(3, done: true) — by id; or where(...)->update(done: true) / update(['done' => true, 'views' => Db::raw('views + 1')]). Returns the number of changed rows */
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
        $set = [];
        $b = [];
        foreach ($data as $c => $v) {
            if ($v instanceof Expression) {
                $set[] = self::wrapName((string)$c) . ' = ' . $v->sql;
                array_push($b, ...$v->bindings);
            } else {
                $set[] = self::wrapName((string)$c) . ' = ?';
                $b[] = $v;
            }
        }
        [$w, $wb] = $q->writeWhere();
        return $q->run('UPDATE ' . self::wrapName($this->table) . ' SET ' . implode(', ', $set) . $w, array_merge($b, $wb))->rowCount();
    }

    /** increment('views'), increment('stock', 5, ['updated_at' => time()]) — returns the number of changed rows */
    public function increment(string $col, int|float $amount = 1, array $extra = []): int
    {
        return $this->update([$col => new Expression(self::wrapName($col) . ' + ?', [$amount])] + $extra);
    }

    public function decrement(string $col, int|float $amount = 1, array $extra = []): int
    {
        return $this->update([$col => new Expression(self::wrapName($col) . ' - ?', [$amount])] + $extra);
    }

    /** delete(3) — by id; or where(...)->delete() */
    public function delete(int|string|null $id = null): int
    {
        $q = $id === null ? $this : $this->where('id', $id);
        [$w, $wb] = $q->writeWhere();
        return $q->run('DELETE FROM ' . self::wrapName($this->table) . $w, $wb)->rowCount();
    }

    /** removes every row (DELETE without WHERE; the auto-increment counter keeps going) */
    public function truncate(): int
    {
        return $this->run('DELETE FROM ' . self::wrapName($this->table), [])->rowCount();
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
            ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Socket-ID, X-CSRF-TOKEN, X-Requested-With');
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
    if (is_object($v) && !($v instanceof Response) && method_exists($v, 'toResponse')) {
        $res = $v->toResponse(); // API resources (JsonResource): {"data": ...}; 201 for a model created by POST
        if ($r->method === 'POST' && $res->status === 200 && $v instanceof \Phpn\JsonResource && !($v instanceof \Phpn\ResourceCollection)) {
            $res->status = 201;
        }
        return $res;
    }
    if ((is_array($v) || $v instanceof \JsonSerializable) && $r->method === 'POST') {
        return Response::json($v, 201);
    }
    return $v;
}

/** the Bearer token of the request (default: the current one), or null — same as the global bearer() */
function bearer(?Request $r = null): ?string
{
    $r ??= \Phpn\RequestContext::$request;
    return $r === null ? null : $r->bearerToken();
}
