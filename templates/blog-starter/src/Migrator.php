<?php

declare(strict_types=1);

namespace App;

/**
 * Schema changes, in order. Each runs once (inside a transaction) and is recorded in the `migrations` table.
 * To change the schema, add a new entry at the end of migrations() — never edit one that has already run.
 */
final class Migrator
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string, callable(Database): void> name => migration */
    private function migrations(): array
    {
        return [
            '001_create_users' => static fn (Database $db) => $db->pdo->exec('CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email VARCHAR(190) NOT NULL UNIQUE,
                name VARCHAR(100) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                created_at VARCHAR(19) NOT NULL
            )'),
            '002_create_posts' => static fn (Database $db) => $db->pdo->exec('CREATE TABLE posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title VARCHAR(200) NOT NULL,
                slug VARCHAR(220) NOT NULL UNIQUE,
                body TEXT NOT NULL,
                published INTEGER NOT NULL DEFAULT 0,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )'),
            // the cookie holds a random token; the table keeps its SHA-256, the user and the CSRF token
            '003_create_sessions' => static fn (Database $db) => $db->pdo->exec('CREATE TABLE sessions (
                id CHAR(64) PRIMARY KEY,
                user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
                csrf CHAR(64) NOT NULL,
                data TEXT NOT NULL,
                expires_at INTEGER NOT NULL
            )'),
        ];
    }

    /** runs the pending migrations; returns their names */
    public function migrate(): array
    {
        $this->db->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, ran_at VARCHAR(19) NOT NULL)');
        $done = array_column($this->db->all('SELECT name FROM migrations'), 'name', 'name');
        $ran = [];
        foreach ($this->migrations() as $name => $migration) {
            if (isset($done[$name])) {
                continue;
            }
            $this->db->pdo->beginTransaction();
            try {
                $migration($this->db);
                $this->db->run('INSERT INTO migrations (name, ran_at) VALUES (?, ?)', [$name, Database::now()]);
                $this->db->pdo->commit();
            } catch (\Throwable $e) {
                $this->db->pdo->rollBack();
                throw new \RuntimeException("migration $name: " . $e->getMessage());
            }
            $ran[] = $name;
        }
        return $ran;
    }
}
