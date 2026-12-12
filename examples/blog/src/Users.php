<?php

declare(strict_types=1);

namespace Blog;

/** Admin accounts: password_hash() / password_verify(). */
final class Users
{
    public function __construct(private Database $db)
    {
    }

    /** creates the user, or sets a new password and name if the e-mail exists; returns the id */
    public function save(string $email, string $name, string $password): int
    {
        $email = mb_strtolower(trim($email));
        if (!preg_match('/^[^@\s]+@[^@\s]+$/', $email)) {
            throw new \InvalidArgumentException("not an e-mail address: $email");
        }
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('the password needs at least 8 characters');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $id = $this->db->value('SELECT id FROM users WHERE email = ?', [$email]);
        if ($id !== null) {
            $this->db->update('users', (int)$id, ['name' => $name, 'password_hash' => $hash]);
            return (int)$id;
        }
        // the URL name of the author page (/authors/{slug}); databases from before migration 012 have no such column
        $row = ['email' => $email, 'name' => $name, 'password_hash' => $hash, 'created_at' => Database::now()];
        if ($this->db->hasColumn('users', 'slug')) {
            $row['slug'] = Authors::uniqueSlug($this->db, $name, $email, null);
        }
        return $this->db->insert('users', $row);
    }

    /** @return array{id: int, email: string, name: string}|null the user, when the password is right */
    public function attempt(string $email, string $password): ?array
    {
        $row = $this->db->one('SELECT id, email, name, password_hash FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        if ($row === null) {
            password_verify($password, '$2y$10$usesomesillystringforsaltandhashtoburntime.u'); // same time as a wrong password
            return null;
        }
        if (!password_verify($password, (string)$row['password_hash'])) {
            return null;
        }
        if (password_needs_rehash((string)$row['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->update('users', (int)$row['id'], ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        }
        return ['id' => (int)$row['id'], 'email' => (string)$row['email'], 'name' => (string)$row['name']];
    }

    /** whether $password is the user's password (confirmation before security changes) */
    public function verifyPassword(int $id, string $password): bool
    {
        $hash = $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$id]);
        return is_string($hash) && password_verify($password, $hash);
    }

    /** @return array{id: int, email: string, name: string}|null */
    public function findByEmail(string $email): ?array
    {
        $id = $this->db->value('SELECT id FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        return $id === null ? null : $this->find((int)$id);
    }

    /** @return array{id: int, email: string, name: string}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT id, email, name FROM users WHERE id = ?', [$id]);
        return $row === null ? null : ['id' => (int)$row['id'], 'email' => (string)$row['email'], 'name' => (string)$row['name']];
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM users');
    }
}
