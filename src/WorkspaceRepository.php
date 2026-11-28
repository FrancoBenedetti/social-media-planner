<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Data access for workspaces and connected social channels.
 */
final class WorkspaceRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listWorkspaces(): array
    {
        $stmt = $this->pdo->query('SELECT id, name, timezone FROM workspaces ORDER BY id ASC');
        return $stmt->fetchAll();
    }

    public function listChannels(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, platform, account_name, account_handle, status
             FROM channel_connections
             WHERE workspace_id = :workspace_id
             ORDER BY id ASC'
        );
        $stmt->execute(['workspace_id' => $workspaceId]);
        return $stmt->fetchAll();
    }
}
