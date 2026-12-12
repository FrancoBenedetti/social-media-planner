<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Stores reusable colored labels per workspace.
 */
final class LabelRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listByWorkspace(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, name, color, created_at
             FROM labels
             WHERE workspace_id = :ws
             ORDER BY name ASC, id ASC'
        );
        $stmt->execute(['ws' => $workspaceId]);
        return $stmt->fetchAll();
    }

    public function upsert(int $workspaceId, string $name, string $color = '#6366f1'): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Label name is required.');
        }
        $name = mb_substr($name, 0, 40);
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', trim($color)) ? trim($color) : '#6366f1';

        $existing = $this->pdo->prepare(
            'SELECT id FROM labels WHERE workspace_id = :ws AND name = :name LIMIT 1'
        );
        $existing->execute(['ws' => $workspaceId, 'name' => $name]);
        $row = $existing->fetch();

        if ($row) {
            $id = (int) $row['id'];
            $this->pdo->prepare('UPDATE labels SET color = :color WHERE id = :id')
                ->execute(['color' => $color, 'id' => $id]);
            return $id;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO labels (workspace_id, name, color) VALUES (:ws, :name, :color)'
        );
        $stmt->execute([
            'ws' => $workspaceId,
            'name' => $name,
            'color' => $color,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function delete(int $id, int $workspaceId): void
    {
        $this->pdo->prepare('UPDATE posts SET label_id = NULL WHERE label_id = :id AND workspace_id = :ws')
            ->execute(['id' => $id, 'ws' => $workspaceId]);
        $this->pdo->prepare('DELETE FROM labels WHERE id = :id AND workspace_id = :ws')
            ->execute(['id' => $id, 'ws' => $workspaceId]);
    }
}
