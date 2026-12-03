<?php
// phpn: PDO MySQL/MariaDB drayveri (runtime/mod_mysql.c, libmariadb).
// PHP'dagi kabi prepare emulyatsiya qilinadi: qiymatlar xavfsiz qochirilib SQL'ga qo'yiladi.

/** @internal */
class __PdoDrv_mysql extends __PdoDriver
{
    public int $h = 0;
    public int $insertId = 0;

    public function __construct(string $dsn, ?string $user, ?string $pass, array $opts)
    {
        $kv = __pdo_dsn($dsn);
        $h = __my_connect(
            $kv['host'] ?? (isset($kv['unix_socket']) ? null : 'localhost'),
            $user ?? ($kv['user'] ?? null),
            $pass ?? ($kv['password'] ?? null),
            $kv['dbname'] ?? null,
            (int)($kv['port'] ?? 3306),
            $kv['unix_socket'] ?? null,
            $kv['charset'] ?? null,
        );
        if (is_array($h)) {
            [, $code, $msg] = $h;
            $e = new PDOException("SQLSTATE[HY000] [$code] $msg");
            $e->__setCode($code);
            throw $e;
        }
        $this->h = $h;
        if (isset($opts[PDO::MYSQL_ATTR_INIT_COMMAND]) && $this->exec($opts[PDO::MYSQL_ATTR_INIT_COMMAND]) === false) {
            [$state, $code, $msg] = $this->error();
            $e = new PDOException("SQLSTATE[$state]: " . __pdo_sqlstate_desc($state) . ": $code $msg");
            $e->__setCode($state);
            throw $e;
        }
    }

    public function name(): string
    {
        return 'mysql';
    }

    /** @internal */
    public function run(string $sql): array|false
    {
        $r = __my_query($this->h, $sql);
        if ($r !== false && $r['insert_id']) {
            $this->insertId = $r['insert_id'];
        }
        return $r;
    }

    public function exec(string $sql): int|false
    {
        $r = $this->run($sql);
        return $r === false ? false : $r['affected'];
    }

    public function prepare(string $sql): __PdoDriverStmt|false
    {
        return new __PdoMysqlStmt($this, $sql);
    }

    public function error(): array
    {
        return __my_error($this->h);
    }

    public function lastId(?string $name): string|false
    {
        return (string)$this->insertId;
    }

    public function quote(string $s): string
    {
        return "'" . __my_escape($this->h, $s) . "'";
    }

    public function version(): string
    {
        return __my_version($this->h);
    }

    public function clientVersion(): string
    {
        return __my_client_version();
    }

    public function attr(int $a): mixed
    {
        return $a === PDO::ATTR_EMULATE_PREPARES ? 1 : null;
    }

    public function close(): void
    {
        if ($this->h) {
            __my_close($this->h);
            $this->h = 0;
        }
    }
}

/** @internal */
class __PdoMysqlStmt extends __PdoBufferedStmt
{
    public function __construct(private __PdoDrv_mysql $drv, string $sql)
    {
        parent::__construct($sql);
    }

    public function execute(array $args): bool
    {
        $vals = $this->ordered($args);
        if (is_string($vals)) {
            $e = new PDOException("SQLSTATE[HY093]: Invalid parameter number: $vals");
            $e->__setCode('HY093');
            throw $e;
        }
        $sql = $this->chunks[0];
        foreach ($vals as $i => [$v, $t]) {
            if ($v === null) {
                $lit = 'NULL';
            } elseif ($t === PDO::PARAM_INT || $t === PDO::PARAM_BOOL) {
                $lit = (string)(int)$v;
            } else {
                $lit = $this->drv->quote(is_bool($v) ? ($v ? '1' : '') : (string)$v);
            }
            $sql .= $lit . $this->chunks[$i + 1];
        }
        $r = $this->drv->run($sql);
        if ($r === false) {
            return false;
        }
        $this->fill($r);
        return true;
    }
}
