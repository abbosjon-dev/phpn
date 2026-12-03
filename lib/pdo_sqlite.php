<?php
// phpn: PDO SQLite drayveri (runtime/mod_sqlite.c, libsqlite3)

/** @internal */
class __PdoDrv_sqlite extends __PdoDriver
{
    public int $db = 0;

    public function __construct(string $dsn, ?string $user, ?string $pass, array $opts)
    {
        $h = __sqlite_open($dsn === '' ? ':memory:' : $dsn, 0);
        if (is_string($h)) {
            throw (new PDOException("SQLSTATE[HY000] [14] $h", 14));
        }
        $this->db = $h;
    }

    public function name(): string
    {
        return 'sqlite';
    }

    public function exec(string $sql): int|false
    {
        return __sqlite_exec($this->db, $sql);
    }

    public function prepare(string $sql): __PdoDriverStmt|false
    {
        $st = __sqlite_prepare($this->db, $sql);
        return $st === false ? false : new __PdoSqliteStmt($this->db, $st);
    }

    public function error(): array
    {
        [$code, $msg] = __sqlite_error($this->db);
        // SQLite kodlarini SQLSTATE'ga: 19 (CONSTRAINT) -> 23000, qolganlari HY000
        return [$code === 19 ? '23000' : 'HY000', $code, $msg];
    }

    public function lastId(?string $name): string|false
    {
        return (string)__sqlite_last_id($this->db);
    }

    public function quote(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }

    public function version(): string
    {
        return __sqlite_version();
    }

    public function clientVersion(): string
    {
        return __sqlite_version();
    }

    public function close(): void
    {
        if ($this->db) {
            __sqlite_close($this->db);
            $this->db = 0;
        }
    }
}

/** @internal */
class __PdoSqliteStmt extends __PdoDriverStmt
{
    private ?array $pending = null;
    private array $cols = [];
    private int $affected = 0;

    public function __construct(private int $db, private int $st)
    {
    }

    public function execute(array $args): bool
    {
        __sqlite_reset($this->st);
        foreach ($args as $k => [$v, $t]) {
            if (!__sqlite_bind($this->st, $k, is_bool($v) ? (int)$v : $v)) {
                $e = new PDOException('SQLSTATE[HY093]: Invalid parameter number: parameter was not defined');
                $e->__setCode('HY093');
                throw $e;
            }
        }
        $r = __sqlite_step($this->st);
        if ($r === false) {
            $this->pending = null;
            return false;
        }
        $this->cols = __sqlite_columns($this->st);
        $this->pending = $r === 1 ? __sqlite_row($this->st) : null;
        $this->affected = $this->cols === [] ? __sqlite_changes($this->db) : 0;
        return true;
    }

    public function columns(): array
    {
        return $this->cols;
    }

    public function next(): array|null|false
    {
        if ($this->pending === null) {
            return null;
        }
        $row = $this->pending;
        $r = __sqlite_step($this->st);
        $this->pending = $r === 1 ? __sqlite_row($this->st) : null;
        return $r === false ? false : $row;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }

    public function reset(): void
    {
        $this->pending = null;
        __sqlite_reset($this->st);
    }

    public function close(): void
    {
        __sqlite_finalize($this->st);
    }
}
