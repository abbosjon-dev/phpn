<?php
// phpn: PDO core. Drivers live separately: lib/pdo_sqlite.php, lib/pdo_pgsql.php, lib/pdo_mysql.php
// (C side: runtime/mod_sqlite.c, mod_pgsql.c, mod_mysql.c). The driver is detected from the DSN prefix
// at compile time and only the drivers in use are linked.

class PDOException extends RuntimeException
{
    public ?array $errorInfo = null;

    /** @internal SQLSTATE string */
    public function __setCode(string|int $code): static
    {
        $this->code = $code;
        return $this;
    }
}

/** @internal driver connection */
abstract class __PdoDriver
{
    abstract public function name(): string;
    abstract public function exec(string $sql): int|false;
    abstract public function prepare(string $sql): __PdoDriverStmt|false;
    /** @return array{0: string, 1: int|null, 2: string|null} */
    abstract public function error(): array;
    abstract public function lastId(?string $name): string|false;
    abstract public function quote(string $s): string;
    abstract public function version(): string;
    abstract public function clientVersion(): string;
    abstract public function close(): void;

    public function attr(int $a): mixed
    {
        return null;
    }
}

/** @internal driver statement */
abstract class __PdoDriverStmt
{
    /** @param array<int|string, array{0: mixed, 1: int}> $args key: 1.. or a name; value: [value, PARAM_*] */
    abstract public function execute(array $args): bool;
    abstract public function columns(): array;
    /** @return array|null|false the next row, null — done, false — error */
    abstract public function next(): array|null|false;
    abstract public function rowCount(): int;
    abstract public function reset(): void;
    abstract public function close(): void;
}

/** @internal shared statement for drivers that fetch the whole result at once (pgsql, mysql) */
abstract class __PdoBufferedStmt extends __PdoDriverStmt
{
    protected array $chunks;
    protected array $marks;
    protected array $cols = [];
    protected array $rows = [];
    protected int $pos = 0;
    protected int $affected = 0;

    public function __construct(string $sql)
    {
        [$this->chunks, $this->marks] = __pdo_placeholders($sql);
    }

    /** bound values in placeholder order: [[value, type], ...] or an error message */
    protected function ordered(array $args): array|string
    {
        $out = [];
        $n = 0;
        foreach ($this->marks as $m) {
            if (is_int($m)) {
                $n++;
                if (!array_key_exists($n, $args)) {
                    return 'parameter was not defined';
                }
                $out[] = $args[$n];
            } else {
                $k = array_key_exists($m, $args) ? $m : (array_key_exists(":$m", $args) ? ":$m" : null);
                if ($k === null) {
                    return ":$m";
                }
                $out[] = $args[$k];
            }
        }
        if (count($args) > count($this->marks)) {
            return 'number of bound variables does not match number of tokens';
        }
        return $out;
    }

    protected function fill(array $res): void
    {
        $this->cols = $res['cols'];
        $this->rows = $res['rows'];
        $this->affected = $res['affected'];
        $this->pos = 0;
    }

    public function columns(): array
    {
        return $this->cols;
    }

    public function next(): array|null|false
    {
        return $this->rows[$this->pos++] ?? null;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }

    public function reset(): void
    {
        $this->rows = [];
        $this->pos = 0;
    }

    public function close(): void
    {
        $this->rows = [];
    }
}

/**
 * @internal finds the placeholders (? and :name) in SQL; strings, comments and `::` casts are skipped.
 * @return array{0: list<string>, 1: list<int|string>} chunks (n+1) and placeholders (n)
 */
function __pdo_placeholders(string $sql): array
{
    $chunks = [];
    $marks = [];
    $cur = '';
    $n = strlen($sql);
    $i = 0;
    while ($i < $n) {
        $c = $sql[$i];
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $n) {
                if ($sql[$j] === '\\' && $c !== '`') {
                    $j += 2;
                    continue;
                }
                if ($sql[$j] === $c) {
                    if ($j + 1 < $n && $sql[$j + 1] === $c) {
                        $j += 2;
                        continue;
                    }
                    break;
                }
                $j++;
            }
            $cur .= substr($sql, $i, $j - $i + 1);
            $i = $j + 1;
        } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
            $j = strpos($sql, "\n", $i);
            $j = $j === false ? $n : $j;
            $cur .= substr($sql, $i, $j - $i);
            $i = $j;
        } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
            $j = strpos($sql, '*/', $i + 2);
            $j = $j === false ? $n : $j + 2;
            $cur .= substr($sql, $i, $j - $i);
            $i = $j;
        } elseif ($c === '?') {
            $chunks[] = $cur;
            $cur = '';
            $marks[] = count($marks);
            $i++;
        } elseif ($c === ':' && ($sql[$i + 1] ?? '') === ':') {
            $cur .= '::';
            $i += 2;
        } elseif ($c === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $mm, 0, $i)) {
            $chunks[] = $cur;
            $cur = '';
            $marks[] = $mm[1];
            $i += strlen($mm[0]);
        } else {
            $cur .= $c;
            $i++;
        }
    }
    $chunks[] = $cur;
    return [$chunks, $marks];
}

/** @internal "host=a;port=5" -> ['host' => 'a', 'port' => '5'] */
function __pdo_dsn(string $s): array
{
    $out = [];
    foreach (explode(';', $s) as $part) {
        if (trim($part) === '') {
            continue;
        }
        $eq = strpos($part, '=');
        if ($eq === false) {
            $out[trim($part)] = '';
        } else {
            $out[trim(substr($part, 0, $eq))] = trim(substr($part, $eq + 1));
        }
    }
    return $out;
}

/** @internal SQLSTATE description (from PHP's pdo_sqlstate table) */
function __pdo_sqlstate_desc(string $state): string
{
    static $t = null;
    $t ??= __pdo_sqlstates();
    return $t[$state] ?? '<<Unknown error>>';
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
    public const ATTR_AUTOCOMMIT = 0;
    public const ATTR_TIMEOUT = 2;
    public const ATTR_ERRMODE = 3;
    public const ATTR_SERVER_VERSION = 4;
    public const ATTR_CLIENT_VERSION = 5;
    public const ATTR_CASE = 8;
    public const ATTR_ORACLE_NULLS = 11;
    public const ATTR_PERSISTENT = 12;
    public const ATTR_DRIVER_NAME = 16;
    public const ATTR_STRINGIFY_FETCHES = 17;
    public const ATTR_DEFAULT_FETCH_MODE = 19;
    public const ATTR_EMULATE_PREPARES = 20;
    public const ERRMODE_SILENT = 0;
    public const ERRMODE_WARNING = 1;
    public const ERRMODE_EXCEPTION = 2;
    public const CASE_NATURAL = 0;
    public const CASE_UPPER = 1;
    public const CASE_LOWER = 2;
    public const NULL_NATURAL = 0;
    public const NULL_EMPTY_STRING = 1;
    public const NULL_TO_STRING = 2;
    public const MYSQL_ATTR_INIT_COMMAND = 1002;

    /** @internal */ public ?__PdoDriver $__drv = null;
    private array $attrs = [3 => 2, 19 => 4];
    private bool $inTx = false;
    private array $lastError = ['00000', null, null];

    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
    {
        $p = strpos($dsn, ':');
        $name = $p === false ? '' : substr($dsn, 0, $p);
        $cls = '__PdoDrv_' . $name;
        if ($name === '' || !preg_match('/^\w+$/', $name) || !class_exists($cls)) {
            throw new PDOException('could not find driver');
        }
        $this->__drv = new $cls(substr($dsn, $p + 1), $username, $password, $options ?? []);
        foreach ($options ?? [] as $k => $v) {
            $this->setAttribute($k, $v);
        }
    }

    /** PHP 8.4's factory (there are no driver subclasses such as Pdo\Sqlite: it returns a PDO) */
    public static function connect(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null): static
    {
        return new static($dsn, $username, $password, $options);
    }

    public function __destruct()
    {
        $this->__drv?->close();
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->attrs[$attribute] = $value;
        return true;
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            self::ATTR_DRIVER_NAME => $this->__drv->name(),
            self::ATTR_SERVER_VERSION => $this->__drv->version(),
            self::ATTR_CLIENT_VERSION => $this->__drv->clientVersion(),
            default => $this->attrs[$attribute] ?? $this->__drv->attr($attribute),
        };
    }

    public static function getAvailableDrivers(): array
    {
        $out = [];
        foreach (['mysql', 'pgsql', 'sqlite'] as $d) {
            if (class_exists('__PdoDrv_' . $d)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    /** @internal handle an error according to ERRMODE */
    public function __fail(): bool
    {
        [$state, $code, $msg] = $this->__drv->error();
        return $this->__raise($state, $code, $msg);
    }

    /** @internal */
    public function __raise(string $state, int|null $code, ?string $msg, ?string $text = null): bool
    {
        $this->lastError = [$state, $code, $msg];
        $text ??= "SQLSTATE[$state]: " . __pdo_sqlstate_desc($state) . ($code === null ? '' : ": $code") . ($msg === null ? '' : " $msg");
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
        $n = $this->__drv->exec($statement);
        if ($n === false) {
            return $this->__fail();
        }
        $this->__ok();
        return $n;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $st = $this->__drv->prepare($query);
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
        $id = $this->__drv->lastId($name);
        return $id === false ? $this->__fail() : $id;
    }

    public function quote(string $string, int $type = self::PARAM_STR): string|false
    {
        return $this->__drv->quote($string);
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
    private int $fetchMode = 0;
    private array $fetchArgs = [];
    private array $bound = [];
    private bool $active = false;

    public function __construct(private PDO $pdo, private __PdoDriverStmt $st, string $query)
    {
        $this->queryString = $query;
    }

    public function __destruct()
    {
        $this->st->close();
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = [match ($type) {
            PDO::PARAM_INT => $value === null ? null : (int)$value,
            PDO::PARAM_BOOL => $value === null ? null : (bool)$value,
            PDO::PARAM_NULL => null,
            default => $value,
        }, $type];
        return true;
    }

    public function bindParam(int|string $param, mixed &$var, int $type = PDO::PARAM_STR): bool
    {
        return $this->bindValue($param, $var, $type);
    }

    public function execute(?array $params = null): bool
    {
        $args = $this->bound;
        if ($params !== null) {
            $args = [];
            foreach ($params as $k => $v) {
                $args[is_int($k) ? $k + 1 : $k] = [$v, PDO::PARAM_STR];
            }
        }
        if (!$this->st->execute($args)) {
            $this->active = false;
            return $this->pdo->__fail();
        }
        $this->pdo->__ok();
        $this->cols = $this->st->columns();
        $this->active = true;
        return true;
    }

    /** @internal the next raw row (numeric array) */
    private function nextRaw(): ?array
    {
        if (!$this->active) {
            return null;
        }
        $row = $this->st->next();
        if ($row === false) {
            $this->active = false;
            $this->pdo->__fail();
            return null;
        }
        if ($row === null) {
            $this->active = false;
        }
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
        return $this->st->rowCount();
    }

    public function columnCount(): int
    {
        return count($this->cols);
    }

    public function closeCursor(): bool
    {
        $this->active = false;
        $this->st->reset();
        return true;
    }

    public function errorInfo(): array
    {
        return $this->pdo->errorInfo();
    }

    public function getIterator(): Iterator
    {
        return new __PdoRowIterator($this);
    }
}

/** foreach over a PDOStatement: fetches row by row (an Iterator rather than a generator: on the web a generator
 * needs ASYNCIFY or JSPI stack switching, a program without one is linked without it and runs faster) */
final class __PdoRowIterator implements Iterator
{
    private mixed $row = false;
    private int $i = -1;

    public function __construct(private PDOStatement $stmt)
    {
    }

    public function rewind(): void
    {
        if ($this->i < 0) {
            $this->i = 0;
            $this->row = $this->stmt->fetch();
        }
    }

    public function valid(): bool
    {
        return $this->row !== false;
    }

    public function current(): mixed
    {
        return $this->row;
    }

    public function key(): mixed
    {
        return $this->i;
    }

    public function next(): void
    {
        $this->row = $this->stmt->fetch();
        $this->i++;
    }
}

/** @internal */
function __pdo_sqlstates(): array
{
    return [
        '00000' => 'No error', '01000' => 'Warning', '01001' => 'Cursor operation conflict',
        '01002' => 'Disconnect error', '01003' => 'NULL value eliminated in set function', '01004' => 'String data, right truncated',
        '01006' => 'Privilege not revoked', '01007' => 'Privilege not granted', '01008' => 'Implicit zero bit padding',
        '0100C' => 'Dynamic result sets returned', '01P01' => 'Deprecated feature', '01S00' => 'Invalid connection string attribute',
        '01S01' => 'Error in row', '01S02' => 'Option value changed', '01S06' => 'Attempt to fetch before the result set returned the first rowset',
        '01S07' => 'Fractional truncation', '01S08' => 'Error saving File DSN', '01S09' => 'Invalid keyword',
        '02000' => 'No data', '02001' => 'No additional dynamic result sets returned', '03000' => 'Sql statement not yet complete',
        '07002' => 'COUNT field incorrect', '07005' => 'Prepared statement not a cursor-specification', '07006' => 'Restricted data type attribute violation',
        '07009' => 'Invalid descriptor index', '07S01' => 'Invalid use of default parameter', '08000' => 'Connection exception',
        '08001' => 'Client unable to establish connection', '08002' => 'Connection name in use', '08003' => 'Connection does not exist',
        '08004' => 'Server rejected the connection', '08006' => 'Connection failure', '08007' => 'Connection failure during transaction',
        '08S01' => 'Communication link failure', '09000' => 'Triggered action exception', '0A000' => 'Feature not supported',
        '0B000' => 'Invalid transaction initiation', '0F000' => 'Locator exception', '0F001' => 'Invalid locator specification',
        '0L000' => 'Invalid grantor', '0LP01' => 'Invalid grant operation', '0P000' => 'Invalid role specification',
        '21000' => 'Cardinality violation', '21S01' => 'Insert value list does not match column list', '21S02' => 'Degree of derived table does not match column list',
        '22000' => 'Data exception', '22001' => 'String data, right truncated', '22002' => 'Indicator variable required but not supplied',
        '22003' => 'Numeric value out of range', '22004' => 'Null value not allowed', '22005' => 'Error in assignment',
        '22007' => 'Invalid datetime format', '22008' => 'Datetime field overflow', '22009' => 'Invalid time zone displacement value',
        '2200B' => 'Escape character conflict', '2200C' => 'Invalid use of escape character', '2200D' => 'Invalid escape octet',
        '2200F' => 'Zero length character string', '2200G' => 'Most specific type mismatch', '22010' => 'Invalid indicator parameter value',
        '22011' => 'Substring error', '22012' => 'Division by zero', '22015' => 'Interval field overflow',
        '22018' => 'Invalid character value for cast specification', '22019' => 'Invalid escape character', '2201B' => 'Invalid regular expression',
        '2201E' => 'Invalid argument for logarithm', '2201F' => 'Invalid argument for power function', '2201G' => 'Invalid argument for width bucket function',
        '22020' => 'Invalid limit value', '22021' => 'Character not in repertoire', '22022' => 'Indicator overflow',
        '22023' => 'Invalid parameter value', '22024' => 'Unterminated c string', '22025' => 'Invalid escape sequence',
        '22026' => 'String data, length mismatch', '22027' => 'Trim error', '2202E' => 'Array subscript error',
        '22P01' => 'Floating point exception', '22P02' => 'Invalid text representation', '22P03' => 'Invalid binary representation',
        '22P04' => 'Bad copy file format', '22P05' => 'Untranslatable character', '23000' => 'Integrity constraint violation',
        '23001' => 'Restrict violation', '23502' => 'Not null violation', '23503' => 'Foreign key violation',
        '23505' => 'Unique violation', '23514' => 'Check violation', '24000' => 'Invalid cursor state',
        '25000' => 'Invalid transaction state', '25001' => 'Active sql transaction', '25002' => 'Branch transaction already active',
        '25003' => 'Inappropriate access mode for branch transaction', '25004' => 'Inappropriate isolation level for branch transaction', '25005' => 'No active sql transaction for branch transaction',
        '25006' => 'Read only sql transaction', '25007' => 'Schema and data statement mixing not supported', '25008' => 'Held cursor requires same isolation level',
        '25P01' => 'No active sql transaction', '25P02' => 'In failed sql transaction', '25S01' => 'Transaction state',
        '25S02' => 'Transaction is still active', '25S03' => 'Transaction is rolled back', '26000' => 'Invalid sql statement name',
        '27000' => 'Triggered data change violation', '28000' => 'Invalid authorization specification', '2B000' => 'Dependent privilege descriptors still exist',
        '2BP01' => 'Dependent objects still exist', '2D000' => 'Invalid transaction termination', '2F000' => 'Sql routine exception',
        '2F002' => 'Modifying sql data not permitted', '2F003' => 'Prohibited sql statement attempted', '2F004' => 'Reading sql data not permitted',
        '2F005' => 'Function executed no return statement', '34000' => 'Invalid cursor name', '38000' => 'External routine exception',
        '38001' => 'Containing sql not permitted', '38002' => 'Modifying sql data not permitted', '38003' => 'Prohibited sql statement attempted',
        '38004' => 'Reading sql data not permitted', '39000' => 'External routine invocation exception', '39001' => 'Invalid sqlstate returned',
        '39004' => 'Null value not allowed', '39P01' => 'Trigger protocol violated', '39P02' => 'Srf protocol violated',
        '3B000' => 'Savepoint exception', '3B001' => 'Invalid savepoint specification', '3C000' => 'Duplicate cursor name',
        '3D000' => 'Invalid catalog name', '3F000' => 'Invalid schema name', '40000' => 'Transaction rollback',
        '40001' => 'Serialization failure', '40002' => 'Transaction integrity constraint violation', '40003' => 'Statement completion unknown',
        '40P01' => 'Deadlock detected', '42000' => 'Syntax error or access violation', '42501' => 'Insufficient privilege',
        '42601' => 'Syntax error', '42602' => 'Invalid name', '42611' => 'Invalid column definition',
        '42622' => 'Name too long', '42701' => 'Duplicate column', '42702' => 'Ambiguous column',
        '42703' => 'Undefined column', '42704' => 'Undefined object', '42710' => 'Duplicate object',
        '42712' => 'Duplicate alias', '42723' => 'Duplicate function', '42725' => 'Ambiguous function',
        '42803' => 'Grouping error', '42804' => 'Datatype mismatch', '42809' => 'Wrong object type',
        '42830' => 'Invalid foreign key', '42846' => 'Cannot coerce', '42883' => 'Undefined function',
        '42939' => 'Reserved name', '42P01' => 'Undefined table', '42P02' => 'Undefined parameter',
        '42P03' => 'Duplicate cursor', '42P04' => 'Duplicate database', '42P05' => 'Duplicate prepared statement',
        '42P06' => 'Duplicate schema', '42P07' => 'Duplicate table', '42P08' => 'Ambiguous parameter',
        '42P09' => 'Ambiguous alias', '42P10' => 'Invalid column reference', '42P11' => 'Invalid cursor definition',
        '42P12' => 'Invalid database definition', '42P13' => 'Invalid function definition', '42P14' => 'Invalid prepared statement definition',
        '42P15' => 'Invalid schema definition', '42P16' => 'Invalid table definition', '42P17' => 'Invalid object definition',
        '42P18' => 'Indeterminate datatype', '42S01' => 'Base table or view already exists', '42S02' => 'Base table or view not found',
        '42S11' => 'Index already exists', '42S12' => 'Index not found', '42S21' => 'Column already exists',
        '42S22' => 'Column not found', '44000' => 'WITH CHECK OPTION violation', '53000' => 'Insufficient resources',
        '53100' => 'Disk full', '53200' => 'Out of memory', '53300' => 'Too many connections',
        '54000' => 'Program limit exceeded', '54001' => 'Statement too complex', '54011' => 'Too many columns',
        '54023' => 'Too many arguments', '55000' => 'Object not in prerequisite state', '55006' => 'Object in use',
        '55P02' => 'Cant change runtime param', '55P03' => 'Lock not available', '57000' => 'Operator intervention',
        '57014' => 'Query canceled', '57P01' => 'Admin shutdown', '57P02' => 'Crash shutdown',
        '57P03' => 'Cannot connect now', '58030' => 'Io error', '58P01' => 'Undefined file',
        '58P02' => 'Duplicate file', 'F0000' => 'Config file error', 'F0001' => 'Lock file exists',
        'HY000' => 'General error', 'HY001' => 'Memory allocation error', 'HY003' => 'Invalid application buffer type',
        'HY004' => 'Invalid SQL data type', 'HY007' => 'Associated statement is not prepared', 'HY008' => 'Operation canceled',
        'HY009' => 'Invalid use of null pointer', 'HY010' => 'Function sequence error', 'HY011' => 'Attribute cannot be set now',
        'HY012' => 'Invalid transaction operation code', 'HY013' => 'Memory management error', 'HY014' => 'Limit on the number of handles exceeded',
        'HY015' => 'No cursor name available', 'HY016' => 'Cannot modify an implementation row descriptor', 'HY017' => 'Invalid use of an automatically allocated descriptor handle',
        'HY018' => 'Server declined cancel request', 'HY019' => 'Non-character and non-binary data sent in pieces', 'HY020' => 'Attempt to concatenate a null value',
        'HY021' => 'Inconsistent descriptor information', 'HY024' => 'Invalid attribute value', 'HY090' => 'Invalid string or buffer length',
        'HY091' => 'Invalid descriptor field identifier', 'HY092' => 'Invalid attribute/option identifier', 'HY093' => 'Invalid parameter number',
        'HY095' => 'Function type out of range', 'HY096' => 'Invalid information type', 'HY097' => 'Column type out of range',
        'HY098' => 'Scope type out of range', 'HY099' => 'Nullable type out of range', 'HY100' => 'Uniqueness option type out of range',
        'HY101' => 'Accuracy option type out of range', 'HY103' => 'Invalid retrieval code', 'HY104' => 'Invalid precision or scale value',
        'HY105' => 'Invalid parameter type', 'HY106' => 'Fetch type out of range', 'HY107' => 'Row value out of range',
        'HY109' => 'Invalid cursor position', 'HY110' => 'Invalid driver completion', 'HY111' => 'Invalid bookmark value',
        'HYC00' => 'Optional feature not implemented', 'HYT00' => 'Timeout expired', 'HYT01' => 'Connection timeout expired',
        'IM001' => 'Driver does not support this function', 'IM002' => 'Data source name not found and no default driver specified', 'IM003' => 'Specified driver could not be loaded',
        'IM004' => 'Driver\'s SQLAllocHandle on SQL_HANDLE_ENV failed', 'IM005' => 'Driver\'s SQLAllocHandle on SQL_HANDLE_DBC failed', 'IM006' => 'Driver\'s SQLSetConnectAttr failed',
        'IM007' => 'No data source or driver specified; dialog prohibited', 'IM008' => 'Dialog failed', 'IM009' => 'Unable to load translation DLL',
        'IM010' => 'Data source name too long', 'IM011' => 'Driver name too long', 'IM012' => 'DRIVER keyword syntax error',
        'IM013' => 'Trace file error', 'IM014' => 'Invalid name of File DSN', 'IM015' => 'Corrupt file data source',
        'P0000' => 'Plpgsql error', 'P0001' => 'Raise exception', 'XX000' => 'Internal error',
        'XX001' => 'Data corrupted', 'XX002' => 'Index corrupted',
    ];
}
