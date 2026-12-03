<?php
// phpn: PDO PostgreSQL drayveri (runtime/mod_pgsql.c, libpq). Haqiqiy prepare (PQexecParams), turlar PHP bilan bir xil.

/** @internal */
class __PdoDrv_pgsql extends __PdoDriver
{
    public int $h = 0;

    public function __construct(string $dsn, ?string $user, ?string $pass, array $opts)
    {
        $kv = __pdo_dsn($dsn);
        if ($user !== null) {
            $kv['user'] = $user;
        }
        if ($pass !== null) {
            $kv['password'] = $pass;
        }
        $kv['connect_timeout'] ??= (string)($opts[PDO::ATTR_TIMEOUT] ?? 30);
        $ci = [];
        foreach ($kv as $k => $v) {
            $ci[] = $k . "='" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$v) . "'";
        }
        $h = __pg_connect(implode(' ', $ci));
        if (is_array($h)) {
            [$state, $code, $msg] = $h;
            $e = new PDOException("SQLSTATE[$state] [$code] $msg");
            $e->__setCode($state);
            throw $e;
        }
        $this->h = $h;
    }

    public function name(): string
    {
        return 'pgsql';
    }

    /** @internal */
    public function run(string $sql, ?array $params = null): array|false
    {
        return __pg_query($this->h, $sql, $params);
    }

    public function exec(string $sql): int|false
    {
        $r = __pg_query($this->h, $sql, null);
        return $r === false ? false : $r['affected'];
    }

    public function prepare(string $sql): __PdoDriverStmt|false
    {
        return new __PdoPgsqlStmt($this, $sql);
    }

    public function error(): array
    {
        return __pg_error($this->h);
    }

    public function lastId(?string $name): string|false
    {
        $r = $name === null ? __pg_query($this->h, 'SELECT LASTVAL()', null) : __pg_query($this->h, 'SELECT CURRVAL($1)', [$name]);
        return $r === false ? false : (string)$r['rows'][0][0];
    }

    public function quote(string $s): string
    {
        return "'" . __pg_escape($this->h, $s) . "'";
    }

    public function version(): string
    {
        return __pg_version($this->h);
    }

    public function clientVersion(): string
    {
        return __pg_client_version();
    }

    public function attr(int $a): mixed
    {
        return $a === PDO::ATTR_EMULATE_PREPARES ? false : null;
    }

    public function close(): void
    {
        if ($this->h) {
            __pg_close($this->h);
            $this->h = 0;
        }
    }
}

/** @internal */
class __PdoPgsqlStmt extends __PdoBufferedStmt
{
    private string $sql;

    public function __construct(private __PdoDrv_pgsql $drv, string $sql)
    {
        parent::__construct($sql);
        // joy belgilari -> $1, $2, ...
        $out = $this->chunks[0];
        foreach ($this->marks as $i => $m) {
            $out .= '$' . ($i + 1) . $this->chunks[$i + 1];
        }
        $this->sql = $out;
    }

    public function execute(array $args): bool
    {
        $vals = $this->ordered($args);
        if (is_string($vals)) {
            $e = new PDOException("SQLSTATE[HY093]: Invalid parameter number: $vals");
            $e->__setCode('HY093');
            throw $e;
        }
        $params = [];
        foreach ($vals as [$v, $t]) {
            $params[] = $v;
        }
        $r = $this->drv->run($this->sql, $params ?: null);
        if ($r === false) {
            return false;
        }
        $this->fill($r);
        return true;
    }
}
