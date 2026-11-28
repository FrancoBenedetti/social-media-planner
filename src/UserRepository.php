<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Data access and password hashing for application users.
 */
final class UserRepository
{
    public const VALID_ROLES = ['admin', 'editor', 'creator', 'viewer'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function countUsers(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, email, role, is_active, last_login_at, created_at
             FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, email, password_hash, role, is_active
             FROM users WHERE email = :email LIMIT 1'
        );
        $stmt->execute(['email' => mb_strtolower(trim($email))]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function listAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, name, email, role, is_active, last_login_at, created_at
             FROM users ORDER BY id ASC'
        );
        return $stmt->fetchAll();
    }

    public function create(string $name, string $email, string $password, string $role = 'creator'): int
    {
        $name = trim($name);
        $email = mb_strtolower(trim($email));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Valid name and email are required.');
        }
        if (mb_strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters.');
        }
        if (!in_array($role, self::VALID_ROLES, true)) {
            throw new InvalidArgumentException('Invalid role.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role, is_active)
             VALUES (:name, :email, :password_hash, :role, 1)'
        );
        $stmt->execute([
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, array $fields): void
    {
        $sets = [];
        $params = ['id' => $id];

        if (isset($fields['name'])) {
            $name = trim((string) $fields['name']);
            if ($name === '') {
                throw new InvalidArgumentException('Name cannot be empty.');
            }
            $sets[] = 'name = :name';
            $params['name'] = $name;
        }

        if (isset($fields['role'])) {
            $role = (string) $fields['role'];
            if (!in_array($role, self::VALID_ROLES, true)) {
                throw new InvalidArgumentException('Invalid role.');
            }
            $sets[] = 'role = :role';
            $params['role'] = $role;
        }

        if (isset($fields['is_active'])) {
            $sets[] = 'is_active = :is_active';
            $params['is_active'] = $fields['is_active'] ? 1 : 0;
        }

        if (!empty($fields['password'])) {
            $pw = (string) $fields['password'];
            if (mb_strlen($pw) < 8) {
                throw new InvalidArgumentException('Password must be at least 8 characters.');
            }
            $sets[] = 'password_hash = :password_hash';
            $params['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        }

        if ($sets === []) {
            return;
        }

        $sql = 'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $this->pdo->prepare($sql)->execute($params);
    }

    public function touchLastLogin(int $id): void
    {
        $this->pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute(['id' => $id]);
    }
}
