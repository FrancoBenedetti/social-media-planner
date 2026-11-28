<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Manages workspace-scoped Bearer API tokens (SHA-256 hashed at rest).
 */
final class ApiTokenRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listByWorkspace(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.workspace_id, t.user_id, t.name, t.last_used_at, t.created_at, u.name AS user_name
             FROM api_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.workspace_id = :ws
             ORDER BY t.id DESC'
        );
        $stmt->execute(['ws' => $workspaceId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{id:int,token:string}
     */
    public function create(int $workspaceId, int $userId, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Token name is required.');
        }

        $plaintext = 'smp_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plaintext);

        $stmt = $this->pdo->prepare(
            'INSERT INTO api_tokens (workspace_id, user_id, name, token_hash)
             VALUES (:ws, :uid, :name, :hash)'
        );
        $stmt->execute([
            'ws' => $workspaceId,
            'uid' => $userId,
            'name' => mb_substr($name, 0, 100),
            'hash' => $hash,
        ]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'token' => $plaintext,
        ];
    }

    public function revoke(int $id, int $workspaceId): void
    {
        $this->pdo->prepare(
            'DELETE FROM api_tokens WHERE id = :id AND workspace_id = :ws'
        )->execute(['id' => $id, 'ws' => $workspaceId]);
    }

    public function findByToken(string $plaintext): ?array
    {
        $plaintext = trim($plaintext);
        if ($plaintext === '') {
            return null;
        }

        $hash = hash('sha256', $plaintext);
        $stmt = $this->pdo->prepare(
            'SELECT t.id AS token_id, t.workspace_id, u.id, u.name, u.email, u.role, u.is_active
             FROM api_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :hash
             LIMIT 1'
        );
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();
        if (!$row || !(bool) $row['is_active']) {
            return null;
        }

        $this->pdo->prepare('UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute(['id' => (int) $row['token_id']]);

        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'role' => $row['role'],
            'is_active' => 1,
            'token_workspace_id' => (int) $row['workspace_id'],
        ];
    }
}
