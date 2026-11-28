<?php
declare(strict_types=1);

namespace App;

use App\Publishers\HttpClient;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Manages workspace webhooks and dispatches signed event notifications.
 */
final class WebhookDispatcher
{
    private readonly HttpClient $http;

    public function __construct(
        private readonly PDO $pdo,
        ?HttpClient $http = null
    ) {
        $this->http = $http ?? new HttpClient();
    }

    public function listByWorkspace(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, url, events, is_active, created_at
             FROM workspace_webhooks
             WHERE workspace_id = :ws
             ORDER BY id DESC'
        );
        $stmt->execute(['ws' => $workspaceId]);
        return $stmt->fetchAll();
    }

    public function create(int $workspaceId, string $url, string $events = 'post.published,post.failed,post.approved,post.rejected', ?string $secret = null): int
    {
        $url = trim($url);
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Valid webhook URL is required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO workspace_webhooks (workspace_id, url, events, secret, is_active)
             VALUES (:ws, :url, :events, :secret, 1)'
        );
        $stmt->execute([
            'ws' => $workspaceId,
            'url' => $url,
            'events' => trim($events) !== '' ? trim($events) : 'post.published,post.failed,post.approved,post.rejected',
            'secret' => ($secret !== null && trim($secret) !== '') ? trim($secret) : null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function delete(int $id, int $workspaceId): void
    {
        $this->pdo->prepare(
            'DELETE FROM workspace_webhooks WHERE id = :id AND workspace_id = :ws'
        )->execute(['id' => $id, 'ws' => $workspaceId]);
    }

    public function dispatch(int $workspaceId, string $event, array $payload): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, url, events, secret
             FROM workspace_webhooks
             WHERE workspace_id = :ws AND is_active = 1'
        );
        $stmt->execute(['ws' => $workspaceId]);

        $sent = 0;
        $body = [
            'event' => $event,
            'workspace_id' => $workspaceId,
            'timestamp' => gmdate('c'),
            'data' => $payload,
        ];
        $encoded = json_encode($body, JSON_THROW_ON_ERROR);

        foreach ($stmt->fetchAll() as $hook) {
            $subscribed = array_map('trim', explode(',', (string) $hook['events']));
            if (!in_array($event, $subscribed, true) && !in_array('*', $subscribed, true)) {
                continue;
            }

            $headers = [];
            $secret = (string) ($hook['secret'] ?? '');
            if ($secret !== '') {
                $sig = hash_hmac('sha256', $encoded, $secret);
                $headers[] = "X-Webhook-Signature: sha256={$sig}";
            }

            try {
                $this->http->postJson((string) $hook['url'], $body, $headers);
                $sent++;
            } catch (Throwable) {
                // Webhook delivery failures must never break publishing or approvals
            }
        }

        return $sent;
    }
}
