<?php
declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * Data access for posts, post targets, and scheduler job claiming.
 */
final class PostRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listByWorkspace(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.workspace_id, p.title, p.base_caption, p.hashtags, p.label_name, p.label_color, p.status,
                    p.scheduled_at, p.is_evergreen, p.created_at
             FROM posts p
             WHERE p.workspace_id = :workspace_id
             ORDER BY COALESCE(p.scheduled_at, p.created_at) ASC'
        );
        $stmt->execute(['workspace_id' => $workspaceId]);
        $posts = $stmt->fetchAll();

        if ($posts === []) {
            return [];
        }

        $postIds = array_map(static fn(array $r): int => (int) $r['id'], $posts);
        $placeholders = implode(',', array_fill(0, count($postIds), '?'));

        $tStmt = $this->pdo->prepare(
            "SELECT pt.id, pt.post_id, pt.channel_id, pt.format_type, pt.first_comment,
                    pt.tagged_accounts, pt.publish_status, cc.platform, cc.account_handle
             FROM post_targets pt
             INNER JOIN channel_connections cc ON cc.id = pt.channel_id
             WHERE pt.post_id IN ({$placeholders})
             ORDER BY pt.id ASC"
        );
        $tStmt->execute($postIds);
        $targetsByPost = [];
        foreach ($tStmt->fetchAll() as $target) {
            $targetsByPost[(int) $target['post_id']][] = $target;
        }

        $mediaByPost = (new MediaRepository($this->pdo))->listForPosts($postIds);

        foreach ($posts as &$post) {
            $id = (int) $post['id'];
            $post['targets'] = $targetsByPost[$id] ?? [];
            $post['media'] = $mediaByPost[$id] ?? [];
        }

        return $posts;
    }

    public function create(array $data): int
    {
        $this->pdo->beginTransaction();
        try {
            $status = $data['status'] ?? 'draft';
            $scheduledAt = $data['scheduled_at'] ?? null;

            $stmt = $this->pdo->prepare(
                'INSERT INTO posts (workspace_id, author_id, title, base_caption, hashtags, label_name, label_color, status, scheduled_at, is_evergreen)
                 VALUES (:workspace_id, :author_id, :title, :base_caption, :hashtags, :label_name, :label_color, :status, :scheduled_at, :is_evergreen)'
            );
            $stmt->execute([
                'workspace_id' => (int) $data['workspace_id'],
                'author_id' => isset($data['author_id']) ? (int) $data['author_id'] : null,
                'title' => ($data['title'] ?? '') !== '' ? $data['title'] : null,
                'base_caption' => $data['base_caption'],
                'hashtags' => ($data['hashtags'] ?? '') !== '' ? $data['hashtags'] : null,
                'label_name' => ($data['label_name'] ?? '') !== '' ? $data['label_name'] : null,
                'label_color' => ($data['label_color'] ?? '') !== '' ? $data['label_color'] : null,
                'status' => $status,
                'scheduled_at' => $scheduledAt,
                'is_evergreen' => !empty($data['is_evergreen']) ? 1 : 0,
            ]);

            $postId = (int) $this->pdo->lastInsertId();
            $channelIds = $data['channel_ids'] ?? [];
            $targetStatus = ($status === 'scheduled' && $scheduledAt !== null) ? 'queued' : 'draft';

            if (is_array($channelIds) && $channelIds !== []) {
                $tStmt = $this->pdo->prepare(
                    'INSERT INTO post_targets (post_id, channel_id, format_type, first_comment, tagged_accounts, scheduled_at, publish_status)
                     VALUES (:post_id, :channel_id, :format_type, :first_comment, :tagged_accounts, :scheduled_at, :publish_status)'
                );
                foreach ($channelIds as $channelId) {
                    $tStmt->execute([
                        'post_id' => $postId,
                        'channel_id' => (int) $channelId,
                        'format_type' => $data['format_type'] ?? 'feed',
                        'first_comment' => !empty($data['first_comment']) ? $data['first_comment'] : null,
                        'tagged_accounts' => !empty($data['tagged_accounts']) ? $data['tagged_accounts'] : null,
                        'scheduled_at' => $scheduledAt,
                        'publish_status' => $targetStatus,
                    ]);
                }
            }

            if (!empty($data['media_ids']) && is_array($data['media_ids'])) {
                (new MediaRepository($this->pdo))->attachToPost(
                    $postId,
                    (int) $data['workspace_id'],
                    $data['media_ids']
                );
            }

            $this->pdo->commit();
            return $postId;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function reschedule(int $postId, ?string $scheduledAtUtc, string $status): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE posts SET scheduled_at = :scheduled_at, status = :status WHERE id = :id'
            );
            $stmt->execute([
                'scheduled_at' => $scheduledAtUtc,
                'status' => $status,
                'id' => $postId,
            ]);

            $targetStatus = ($status === 'scheduled' && $scheduledAtUtc !== null) ? 'queued' : 'draft';
            $tStmt = $this->pdo->prepare(
                "UPDATE post_targets
                 SET scheduled_at = :scheduled_at, publish_status = :publish_status
                 WHERE post_id = :post_id AND publish_status IN ('draft','queued')"
            );
            $tStmt->execute([
                'scheduled_at' => $scheduledAtUtc,
                'publish_status' => $targetStatus,
                'post_id' => $postId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(int $postId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM posts WHERE id = :id');
        $stmt->execute(['id' => $postId]);
    }

    /**
     * Counts queued targets that are currently due for publishing.
     */
    public function countDueTargets(?int $workspaceId = null): int
    {
        if ($workspaceId !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*)
                 FROM post_targets pt
                 INNER JOIN posts p ON p.id = pt.post_id
                 WHERE p.workspace_id = :workspace_id
                   AND pt.publish_status = 'queued'
                   AND pt.scheduled_at IS NOT NULL
                   AND pt.scheduled_at <= UTC_TIMESTAMP()
                   AND (pt.locked_at IS NULL OR pt.locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))"
            );
            $stmt->execute(['workspace_id' => $workspaceId]);
            return (int) $stmt->fetchColumn();
        }

        $stmt = $this->pdo->query(
            "SELECT COUNT(*)
             FROM post_targets
             WHERE publish_status = 'queued'
               AND scheduled_at IS NOT NULL
               AND scheduled_at <= UTC_TIMESTAMP()
               AND (locked_at IS NULL OR locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))"
        );
        return (int) $stmt->fetchColumn();
    }

    /**
     * Atomically claims due queued targets so overlapping cron runs never double-publish.
     */
    public function claimDueTargets(string $workerId, int $limit = 10): array
    {
        $claimStmt = $this->pdo->prepare(
            "UPDATE post_targets
             SET publish_status = 'processing',
                 locked_at = UTC_TIMESTAMP(),
                 locked_by = :worker_id
             WHERE publish_status = 'queued'
               AND scheduled_at IS NOT NULL
               AND scheduled_at <= UTC_TIMESTAMP()
               AND (locked_at IS NULL OR locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))
             ORDER BY scheduled_at ASC
             LIMIT :limit"
        );
        $claimStmt->bindValue(':worker_id', $workerId);
        $claimStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $claimStmt->execute();

        if ($claimStmt->rowCount() === 0) {
            return [];
        }

        $selectStmt = $this->pdo->prepare(
            "SELECT pt.*, p.workspace_id, p.base_caption, p.hashtags, cc.platform, cc.account_handle,
                    cc.external_account_id, cc.encrypted_access_token
             FROM post_targets pt
             INNER JOIN posts p ON p.id = pt.post_id
             INNER JOIN channel_connections cc ON cc.id = pt.channel_id
             WHERE pt.locked_by = :worker_id AND pt.publish_status = 'processing'"
        );
        $selectStmt->execute(['worker_id' => $workerId]);
        return $selectStmt->fetchAll();
    }

    public function markTargetPublished(int $targetId, int $postId, string $externalPostId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE post_targets
             SET publish_status = 'published',
                 external_post_id = :ext_id,
                 published_at = UTC_TIMESTAMP(),
                 locked_at = NULL
             WHERE id = :id"
        );
        $stmt->execute(['ext_id' => $externalPostId, 'id' => $targetId]);

        // Update parent post status if no targets remain queued/processing
        $check = $this->pdo->prepare(
            "SELECT COUNT(*) FROM post_targets WHERE post_id = :post_id AND publish_status IN ('queued','processing','draft')"
        );
        $check->execute(['post_id' => $postId]);
        if ((int) $check->fetchColumn() === 0) {
            $this->pdo->prepare("UPDATE posts SET status = 'published' WHERE id = :id")
                ->execute(['id' => $postId]);
        }
    }

    public function markTargetFailed(int $targetId, string $errorMessage): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE post_targets
             SET publish_status = 'failed',
                 error_message = :error_message,
                 retry_count = retry_count + 1,
                 locked_at = NULL
             WHERE id = :id"
        );
        $stmt->execute([
            'error_message' => mb_substr($errorMessage, 0, 500),
            'id' => $targetId,
        ]);
    }

    public function requeueTargetWithBackoff(int $targetId, string $errorMessage, int $delaySeconds = 300): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE post_targets
             SET publish_status = 'queued',
                 scheduled_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :delay SECOND),
                 error_message = :error_message,
                 retry_count = retry_count + 1,
                 locked_at = NULL,
                 locked_by = NULL
             WHERE id = :id"
        );
        $stmt->bindValue(':delay', $delaySeconds, PDO::PARAM_INT);
        $stmt->bindValue(':error_message', mb_substr($errorMessage, 0, 500));
        $stmt->bindValue(':id', $targetId, PDO::PARAM_INT);
        $stmt->execute();
    }
}
