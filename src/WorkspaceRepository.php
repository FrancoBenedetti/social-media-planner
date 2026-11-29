<?php
declare(strict_types=1);

namespace App;

use DateTimeZone;
use InvalidArgumentException;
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

    public function create(string $name, string $timezone = 'Africa/Johannesburg'): int
    {
        [$cleanName, $cleanTz] = $this->validateBrandInput($name, $timezone);

        $stmt = $this->pdo->prepare(
            'INSERT INTO workspaces (name, timezone) VALUES (:name, :timezone)'
        );
        $stmt->execute([
            'name' => $cleanName,
            'timezone' => $cleanTz,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $name, string $timezone): void
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('Invalid workspace ID.');
        }

        [$cleanName, $cleanTz] = $this->validateBrandInput($name, $timezone);

        $existsStmt = $this->pdo->prepare('SELECT id FROM workspaces WHERE id = :id');
        $existsStmt->execute(['id' => $id]);
        if (!$existsStmt->fetch()) {
            throw new InvalidArgumentException('Workspace not found.');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE workspaces SET name = :name, timezone = :timezone WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'name' => $cleanName,
            'timezone' => $cleanTz,
        ]);
    }

    public function delete(int $id): void
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('Invalid workspace ID.');
        }

        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM workspaces')->fetchColumn();
        if ($total <= 1) {
            throw new InvalidArgumentException('Cannot delete the last remaining brand.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM workspaces WHERE id = :id');
        $stmt->execute(['id' => $id]);
        if ($stmt->rowCount() === 0) {
            throw new InvalidArgumentException('Workspace not found.');
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function validateBrandInput(string $name, string $timezone): array
    {
        $cleanName = trim($name);
        if ($cleanName === '' || mb_strlen($cleanName) > 120) {
            throw new InvalidArgumentException('Brand name must be between 1 and 120 characters.');
        }

        $cleanTz = trim($timezone);
        if ($cleanTz === '' || !in_array($cleanTz, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Invalid IANA timezone.');
        }

        return [$cleanName, $cleanTz];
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
