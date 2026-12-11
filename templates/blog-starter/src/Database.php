<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOStatement;

/** The SQLite database (PDO) with a few helpers. */
final class Database
{
    public readonly PDO $pdo;

    public function __construct(public readonly string $path)
    {
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($path !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL'); // readers keep working while a request writes
        }
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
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

    /** INSERT a row; returns its id */
    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', array_fill(0, count($cols), '?')));
        $this->run($sql, array_values($row));
        return (int)$this->pdo->lastInsertId();
    }

    /** UPDATE ... SET (the columns of $row) WHERE id = $id */
    public function update(string $table, int $id, array $row): void
    {
        $set = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($row)));
        $this->run("UPDATE $table SET $set WHERE id = ?", [...array_values($row), $id]);
    }

    /** current time, UTC, as stored in the database */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
