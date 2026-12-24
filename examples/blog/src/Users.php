<?php

declare(strict_types=1);

namespace Blog;

/**
 * Accounts of the admin: password_hash() / password_verify(), and a role (migration 019): admin (everything) or
 * editor (posts, the calendar and comments; not the settings, the users or the activity log).
 */
final class Users
{
    public const ADMIN = 'admin';
    public const EDITOR = 'editor';
    public const ROLES = [self::ADMIN, self::EDITOR];

    public function __construct(private Database $db)
    {
    }

    /**
     * Creates the user, or sets a new password and name if the e-mail exists (and the role, when one is given);
     * returns the id. New users are admins unless $role says otherwise.
     */
    public function save(string $email, string $name, string $password, ?string $role = null): int
    {
        if ($role !== null && !in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException("unknown role: $role (admin or editor)");
        }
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
            $this->db->update('users', (int)$id, ['name' => $name, 'password_hash' => $hash] + ($role !== null ? ['role' => $role] : []));
            return (int)$id;
        }
        // the URL name of the author page (/authors/{slug}); databases from before migration 012 have no such column
        $row = ['email' => $email, 'name' => $name, 'password_hash' => $hash, 'created_at' => Database::now()];
        if ($this->db->hasColumn('users', 'slug')) {
            $row['slug'] = Authors::uniqueSlug($this->db, $name, $email, null);
        }
        if ($role !== null && $this->db->hasColumn('users', 'role')) {
            $row['role'] = $role;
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
        return $this->find((int)$row['id']);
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

    /** @return array{id: int, email: string, name: string, role: string}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT * FROM users WHERE id = ?', [$id]);
        return $row === null ? null : ['id' => (int)$row['id'], 'email' => (string)$row['email'], 'name' => (string)$row['name'],
            'role' => (string)($row['role'] ?? self::ADMIN)]; // before migration 019 everybody is an admin
    }

    /** @return list<array{id: int, email: string, name: string, role: string, created_at: string, two_factor: bool}> every user, by name */
    public function all(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'email' => (string)$r['email'], 'name' => (string)$r['name'],
            'role' => (string)$r['role'], 'created_at' => (string)$r['created_at'], 'two_factor' => ($r['totp_secret'] ?? '') !== ''],
            $this->db->all('SELECT id, email, name, role, created_at, totp_secret FROM users ORDER BY name, id'));
    }

    /**
     * Changes a user's role; the last admin stays one (somebody must be able to manage the site). Returns the role
     * the user had, or null when nothing changed.
     * @throws \DomainException when it would leave no admin
     */
    public function setRole(int $id, string $role): ?string
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException("unknown role: $role");
        }
        return $this->db->transaction(function (Database $db) use ($id, $role): ?string {
            $old = $db->value('SELECT role FROM users WHERE id = ?', [$id]);
            if ($old === null || $old === $role) {
                return null;
            }
            if ($old === self::ADMIN && (int)$db->value('SELECT COUNT(*) FROM users WHERE role = ?', [self::ADMIN]) <= 1) {
                throw new \DomainException('the last admin');
            }
            $db->run('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
            return (string)$old;
        });
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM users');
    }
}
