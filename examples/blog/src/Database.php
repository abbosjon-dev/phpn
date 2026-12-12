<?php

declare(strict_types=1);

namespace Blog;

use PDO;
use PDOStatement;

/** A PDO connection to SQLite or PostgreSQL with a few helpers. */
final class Database
{
    public readonly PDO $pdo;
    /** 'sqlite' or 'pgsql' */
    public readonly string $driver;
    private ?bool $fts = null;

    public function __construct(public readonly string $url)
    {
        [$dsn, $user, $password] = self::dsn($url);
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->driver = str_starts_with($dsn, 'pgsql:') ? 'pgsql' : 'sqlite';
        if ($this->driver === 'sqlite') {
            // several server processes share the file: WAL lets readers work while one writes
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * DATABASE_URL -> [PDO DSN, user, password]:
     *   sqlite:blog.db, sqlite:/data/blog.db, sqlite::memory:, blog.db
     *   postgres://user:pass@host:5432/name?sslmode=require (postgresql:// too), or a pgsql: DSN
     */
    public static function dsn(string $url): array
    {
        if (preg_match('#^postgres(ql)?://#', $url)) {
            $u = parse_url($url);
            if ($u === false || !isset($u['host'])) {
                throw new \InvalidArgumentException('DATABASE_URL: cannot parse the PostgreSQL URL');
            }
            $parts = ['host=' . $u['host'], 'port=' . ($u['port'] ?? 5432), 'dbname=' . ltrim($u['path'] ?? '/postgres', '/')];
            parse_str($u['query'] ?? '', $query);
            if (isset($query['sslmode'])) {
                $parts[] = 'sslmode=' . $query['sslmode'];
            }
            return ['pgsql:' . implode(';', $parts), isset($u['user']) ? rawurldecode($u['user']) : null,
                isset($u['pass']) ? rawurldecode($u['pass']) : null];
        }
        if (str_starts_with($url, 'pgsql:')) {
            return [$url, null, null];
        }
        $path = str_starts_with($url, 'sqlite:') ? substr($url, 7) : $url;
        if (str_starts_with($path, '//')) {
            $path = substr($path, 2); // sqlite:///data/blog.db
        }
        return ['sqlite:' . $path, null, null];
    }

    /** a prepared statement, executed */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** INSERT a row, returns its id */
    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s) RETURNING id', $table, implode(', ', $cols),
            implode(', ', array_fill(0, count($cols), '?')));
        return (int)$this->value($sql, array_values($row));
    }

    /** UPDATE ... SET (columns of $row) WHERE id = $id */
    public function update(string $table, int $id, array $row): void
    {
        $set = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($row)));
        $this->run("UPDATE $table SET $set WHERE id = ?", [...array_values($row), $id]);
    }

    /** runs $fn in a transaction: committed when it returns, rolled back when it throws */
    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function hasTable(string $name): bool
    {
        $sql = $this->driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = ?"
            : "SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?";
        return $this->value($sql, [$name]) !== null;
    }

    public function hasColumn(string $table, string $column): bool
    {
        if ($this->driver === 'sqlite') {
            return in_array($column, array_column($this->all("PRAGMA table_info($table)"), 'name'), true);
        }
        return $this->value('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?', [$table, $column]) !== null;
    }

    /** whether the SQLite library has the FTS5 full-text extension */
    public function supportsFts5(): bool
    {
        if ($this->driver !== 'sqlite') {
            return false;
        }
        try {
            $this->pdo->exec('CREATE VIRTUAL TABLE temp.__fts5_probe USING fts5(x)');
            $this->pdo->exec('DROP TABLE temp.__fts5_probe');
            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /** whether posts are indexed for full-text search (the FTS5 migration ran) */
    public function fullText(): bool
    {
        return $this->fts ??= $this->driver === 'sqlite' && $this->hasTable('posts_fts');
    }

    /** current time, UTC, as stored in the database */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
