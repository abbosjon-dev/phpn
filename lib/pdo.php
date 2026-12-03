<?php
// phpn: PDO (hozircha SQLite drayveri). Ma'lumotlar bazasi bilan ishlash C'da (runtime/mod_sqlite.c, libsqlite3).

class PDOException extends RuntimeException
{
    public ?array $errorInfo = null;

    /** @internal SQLSTATE satri */
    public function __setCode(string $code): static
    {
        $this->code = $code;
        return $this;
    }
}

class PDO
{
    public const PARAM_NULL = 0;
    public const PARAM_INT = 1;
    public const PARAM_STR = 2;
    public const PARAM_LOB = 3;
    public const PARAM_BOOL = 5;
    public const FETCH_LAZY = 1;
    public const FETCH_ASSOC = 2;
    public const FETCH_NUM = 3;
    public const FETCH_BOTH = 4;
    public const FETCH_OBJ = 5;
    public const FETCH_COLUMN = 7;
    public const FETCH_CLASS = 8;
    public const FETCH_KEY_PAIR = 12;
    public const FETCH_GROUP = 65536;
    public const FETCH_UNIQUE = 196608;
    public const ATTR_ERRMODE = 3;
    public const ATTR_DRIVER_NAME = 16;
    public const ATTR_DEFAULT_FETCH_MODE = 19;
    public const ATTR_CLIENT_VERSION = 5;
    public const ATTR_SERVER_VERSION = 4;
    public const ERRMODE_SILENT = 0;
    public const ERRMODE_WARNING = 1;
    public const ERRMODE_EXCEPTION = 2;

    /** @internal */ public int $__db = 0;
    private array $attrs = [3 => 2, 19 => 4];
    private bool $inTx = false;
    private array $lastError = ['00000', null, null];

    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
    {
        if (!str_starts_with($dsn, 'sqlite:')) {
            throw new PDOException("could not find driver"); // phpn hozircha faqat sqlite
        }
        $path = substr($dsn, 7);
        $h = __sqlite_open($path === '' ? ':memory:' : $path, 0);
        if (is_string($h)) {
            throw new PDOException("SQLSTATE[HY000] [14] $h", 14);
        }
        $this->__db = $h;
        foreach ($options ?? [] as $k => $v) {
            $this->setAttribute($k, $v);
        }
    }

    public function __destruct()
    {
        if ($this->__db) {
            __sqlite_close($this->__db);
        }
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->attrs[$attribute] = $value;
        return true;
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            self::ATTR_DRIVER_NAME => 'sqlite',
            self::ATTR_CLIENT_VERSION, self::ATTR_SERVER_VERSION => __sqlite_version(),
            default => $this->attrs[$attribute] ?? null,
        };
    }

    public static function getAvailableDrivers(): array
    {
        return ['sqlite'];
    }

    /** @internal xatoni ERRMODE bo'yicha qayta ishlash */
    public function __fail(): bool
    {
        [$code, $msg] = __sqlite_error($this->__db);
        // SQLite kodlarini SQLSTATE'ga: 19 (CONSTRAINT) -> 23000, qolganlari HY000
        $state = $code === 19 ? '23000' : 'HY000';
        $kind = $code === 19 ? 'Integrity constraint violation' : 'General error';
        $this->lastError = [$state, $code, $msg];
        $text = "SQLSTATE[$state]: $kind: $code $msg";
        $mode = $this->attrs[self::ATTR_ERRMODE] ?? self::ERRMODE_EXCEPTION;
        if ($mode === self::ERRMODE_EXCEPTION) {
            $e = new PDOException($text);
            $e->errorInfo = $this->lastError;
            $e->__setCode($state);
            throw $e;
        }
        if ($mode === self::ERRMODE_WARNING) {
            __warn_caller($text);
        }
        return false;
    }

    /** @internal */
    public function __ok(): void
    {
        $this->lastError = ['00000', null, null];
    }

    public function exec(string $statement): int|false
    {
        $n = __sqlite_exec($this->__db, $statement);
        if ($n === false) {
            return $this->__fail();
        }
        $this->__ok();
        return $n;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $st = __sqlite_prepare($this->__db, $query);
        if ($st === false) {
            return $this->__fail();
        }
        $this->__ok();
        return new PDOStatement($this, $st, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $st = $this->prepare($query);
        if ($st === false) {
            return false;
        }
        if ($fetchMode !== null) {
            $st->setFetchMode($fetchMode, ...$fetchModeArgs);
        }
        return $st->execute() ? $st : false;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)__sqlite_last_id($this->__db);
    }

    public function quote(string $string, int $type = self::PARAM_STR): string|false
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }

    public function beginTransaction(): bool
    {
        if ($this->inTx) {
            throw new PDOException('There is already an active transaction');
        }
        $this->exec('BEGIN');
        return $this->inTx = true;
    }

    public function commit(): bool
    {
        if (!$this->inTx) {
            throw new PDOException('There is no active transaction');
        }
        $this->exec('COMMIT');
        $this->inTx = false;
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->inTx) {
            throw new PDOException('There is no active transaction');
        }
        $this->exec('ROLLBACK');
        $this->inTx = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function errorCode(): ?string
    {
        return $this->lastError[0];
    }

    public function errorInfo(): array
    {
        return $this->lastError;
    }
}

class PDOStatement implements IteratorAggregate
{
    public string $queryString;
    private array $cols = [];
    private ?array $pending = null;
    private bool $done = true;
    private int $fetchMode = 0;
    private array $fetchArgs = [];
    private array $bound = [];
    private int $affected = 0;

    public function __construct(private PDO $pdo, private int $st, string $query)
    {
        $this->queryString = $query;
    }

    public function __destruct()
    {
        __sqlite_finalize($this->st);
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = match ($type) {
            PDO::PARAM_INT => $value === null ? null : (int)$value,
            PDO::PARAM_BOOL => $value === null ? null : (int)(bool)$value,
            PDO::PARAM_NULL => null,
            default => $value,
        };
        return true;
    }

    public function execute(?array $params = null): bool
    {
        __sqlite_reset($this->st);
        foreach ($params ?? $this->bound as $k => $v) {
            $pos = is_int($k) ? ($params !== null ? $k + 1 : $k) : $k;
            if (!__sqlite_bind($this->st, $pos, is_bool($v) ? (int)$v : $v)) {
                $e = new PDOException('SQLSTATE[HY093]: Invalid parameter number: parameter was not defined');
                $e->__setCode('HY093');
                throw $e;
            }
        }
        $r = __sqlite_step($this->st);
        if ($r === false) {
            $this->done = true;
            return $this->pdo->__fail();
        }
        $this->pdo->__ok();
        $this->cols = __sqlite_columns($this->st);
        $this->done = $r === 0;
        $this->pending = $r === 1 ? __sqlite_row($this->st) : null;
        $this->affected = $this->cols === [] ? __sqlite_changes($this->pdo->__db) : 0;
        return true;
    }

    /** @internal navbatdagi xom qator (raqamli massiv) */
    private function nextRaw(): ?array
    {
        if ($this->pending === null) {
            return null;
        }
        $row = $this->pending;
        $r = __sqlite_step($this->st);
        if ($r === false) {
            $this->pending = null;
            $this->pdo->__fail();
        }
        $this->pending = $r === 1 ? __sqlite_row($this->st) : null;
        return $row;
    }

    private function shape(array $row, int $mode, array $args): mixed
    {
        switch ($mode) {
            case PDO::FETCH_NUM:
                return $row;
            case PDO::FETCH_ASSOC:
                return array_combine($this->cols, $row);
            case PDO::FETCH_OBJ:
                return (object)array_combine($this->cols, $row);
            case PDO::FETCH_COLUMN:
                return $row[$args[0] ?? 0] ?? null;
            case PDO::FETCH_CLASS:
                $cls = $args[0] ?? 'stdClass';
                $o = new $cls(...($args[1] ?? []));
                foreach (array_combine($this->cols, $row) as $k => $v) {
                    $o->$k = $v;
                }
                return $o;
            default: // FETCH_BOTH
                $out = [];
                foreach ($this->cols as $i => $c) {
                    $out[$c] = $row[$i];
                    $out[$i] = $row[$i];
                }
                return $out;
        }
    }

    private function mode(int $mode): int
    {
        return $mode ?: ($this->fetchMode ?: $this->pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
    }

    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        $this->fetchMode = $mode;
        $this->fetchArgs = $args;
        return true;
    }

    public function fetch(int $mode = 0): mixed
    {
        $row = $this->nextRaw();
        if ($row === null) {
            return false;
        }
        return $this->shape($row, $this->mode($mode), $mode ? [] : $this->fetchArgs);
    }

    public function fetchAll(int $mode = 0, mixed ...$args): array
    {
        $m = $this->mode($mode);
        $args = $mode ? $args : $this->fetchArgs;
        $out = [];
        while (($row = $this->nextRaw()) !== null) {
            if ($m === PDO::FETCH_KEY_PAIR) {
                $out[$row[0]] = $row[1];
            } elseif ($m & PDO::FETCH_GROUP) {
                $key = array_shift($row);
                $cols = $this->cols;
                array_shift($cols);
                $base = $m & ~PDO::FETCH_UNIQUE;
                $base = $base & ~PDO::FETCH_GROUP ?: PDO::FETCH_BOTH;
                $saved = $this->cols;
                $this->cols = $cols;
                $v = $this->shape($row, $base, $args);
                $this->cols = $saved;
                if (($m & PDO::FETCH_UNIQUE) === PDO::FETCH_UNIQUE) {
                    $out[$key] = $v;
                } else {
                    $out[$key][] = $v;
                }
            } else {
                $out[] = $this->shape($row, $m, $args);
            }
        }
        return $out;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->nextRaw();
        return $row === null ? false : ($row[$column] ?? false);
    }

    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        $row = $this->nextRaw();
        return $row === null ? false : $this->shape($row, PDO::FETCH_CLASS, [$class ?? 'stdClass', $constructorArgs]);
    }

    public function rowCount(): int
    {
        return $this->affected;
    }

    public function columnCount(): int
    {
        return count($this->cols);
    }

    public function closeCursor(): bool
    {
        $this->pending = null;
        __sqlite_reset($this->st);
        return true;
    }

    public function errorInfo(): array
    {
        return $this->pdo->errorInfo();
    }

    public function getIterator(): Iterator
    {
        return (function () {
            while (($row = $this->fetch()) !== false) {
                yield $row;
            }
        })();
    }
}
