<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Manages connected social channels and encrypted OAuth tokens.
 */
final class ChannelRepository
{
    public const VALID_PLATFORMS = [
        'instagram', 'facebook', 'tiktok', 'linkedin', 'youtube', 'x', 'pinterest', 'threads',
        'bluesky', 'mastodon', 'discord', 'telegram',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $appKey
    ) {
    }

    public function connect(
        int $workspaceId,
        string $platform,
        string $accountName,
        ?string $accountHandle = null,
        ?string $externalAccountId = null,
        ?string $accessToken = null,
        ?string $expiresAtUtc = null
    ): int {
        if (!in_array($platform, self::VALID_PLATFORMS, true)) {
            throw new InvalidArgumentException('Unsupported social platform.');
        }
        $accountName = trim($accountName);
        if ($accountName === '') {
            throw new InvalidArgumentException('Account name is required.');
        }

        $encrypted = ($accessToken !== null && $accessToken !== '')
            ? Crypto::encrypt($accessToken, $this->appKey)
            : null;

        $stmt = $this->pdo->prepare(
            "INSERT INTO channel_connections
             (workspace_id, platform, account_name, account_handle, external_account_id, encrypted_access_token, token_expires_at, status)
             VALUES (:ws, :platform, :name, :handle, :ext_id, :token, :expires, 'connected')"
        );
        $stmt->execute([
            'ws' => $workspaceId,
            'platform' => $platform,
            'name' => $accountName,
            'handle' => $accountHandle ?: null,
            'ext_id' => $externalAccountId ?: null,
            'token' => $encrypted,
            'expires' => $expiresAtUtc ?: null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function disconnect(int $channelId, int $workspaceId): void
    {
        $this->pdo->prepare(
            "UPDATE channel_connections
             SET status = 'disconnected', encrypted_access_token = NULL
             WHERE id = :id AND workspace_id = :ws"
        )->execute(['id' => $channelId, 'ws' => $workspaceId]);
    }

    public function decryptToken(?string $encryptedToken): ?string
    {
        if ($encryptedToken === null || $encryptedToken === '') {
            return null;
        }
        return Crypto::decrypt($encryptedToken, $this->appKey);
    }
}
