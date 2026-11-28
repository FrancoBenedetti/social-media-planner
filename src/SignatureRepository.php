<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Stores reusable CTA footers and hashtag blocks ("Signatures") per workspace.
 */
final class SignatureRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listByWorkspace(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, name, content, created_at
             FROM signatures
             WHERE workspace_id = :ws
             ORDER BY name ASC, id ASC'
        );
        $stmt->execute(['ws' => $workspaceId]);
        return $stmt->fetchAll();
    }

    public function create(int $workspaceId, string $name, string $content): int
    {
        $name = trim($name);
        $content = trim($content);
        if ($name === '' || $content === '') {
            throw new InvalidArgumentException('Signature name and content are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO signatures (workspace_id, name, content)
             VALUES (:ws, :name, :content)'
        );
        $stmt->execute([
            'ws' => $workspaceId,
            'name' => mb_substr($name, 0, 80),
            'content' => $content,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function delete(int $id, int $workspaceId): void
    {
        $this->pdo->prepare(
            'DELETE FROM signatures WHERE id = :id AND workspace_id = :ws'
        )->execute(['id' => $id, 'ws' => $workspaceId]);
    }
}
