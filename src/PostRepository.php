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
            'SELECT p.id, p.workspace_id, p.title, p.base_caption, p.hashtags, p.label_id, p.label_name, p.label_color, p.status,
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
            "SELECT pt.id, pt.post_id, pt.channel_id, pt.format_type, pt.custom_caption, pt.first_comment,
                    pt.tagged_accounts, pt.publish_status, pt.external_post_id, pt.error_message,
                    pt.retry_count, pt.published_at, cc.platform, cc.account_handle, cc.account_name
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

    public function findById(int $postId, int $workspaceId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.workspace_id, p.title, p.base_caption, p.hashtags, p.label_id, p.label_name, p.label_color, p.status,
                    p.scheduled_at, p.is_evergreen, p.created_at
             FROM posts p
             WHERE p.id = :id AND p.workspace_id = :ws
             LIMIT 1'
        );
        $stmt->execute(['id' => $postId, 'ws' => $workspaceId]);
        $post = $stmt->fetch();
        if (!$post) {
            return null;
        }

        $tStmt = $this->pdo->prepare(
            'SELECT pt.id, pt.post_id, pt.channel_id, pt.format_type, pt.custom_caption, pt.first_comment,
                    pt.tagged_accounts, pt.publish_status, pt.external_post_id, pt.error_message,
                    pt.retry_count, pt.published_at, cc.platform, cc.account_handle, cc.account_name
             FROM post_targets pt
             INNER JOIN channel_connections cc ON cc.id = pt.channel_id
             WHERE pt.post_id = :post_id
             ORDER BY pt.id ASC'
        );
        $tStmt->execute(['post_id' => $postId]);
        $post['targets'] = $tStmt->fetchAll();
        $post['media'] = (new MediaRepository($this->pdo))->listForPosts([$postId])[$postId] ?? [];

        return $post;
    }

    public function create(array $data): int
    {
        $this->pdo->beginTransaction();
        try {
            $status = $data['status'] ?? 'draft';
            $scheduledAt = $data['scheduled_at'] ?? null;

            $stmt = $this->pdo->prepare(
                'INSERT INTO posts (workspace_id, author_id, title, base_caption, hashtags, label_id, label_name, label_color, status, scheduled_at, is_evergreen)
                 VALUES (:workspace_id, :author_id, :title, :base_caption, :hashtags, :label_id, :label_name, :label_color, :status, :scheduled_at, :is_evergreen)'
            );
            $stmt->execute([
                'workspace_id' => (int) $data['workspace_id'],
                'author_id' => isset($data['author_id']) ? (int) $data['author_id'] : null,
                'title' => ($data['title'] ?? '') !== '' ? $data['title'] : null,
                'base_caption' => $data['base_caption'],
                'hashtags' => ($data['hashtags'] ?? '') !== '' ? $data['hashtags'] : null,
                'label_id' => !empty($data['label_id']) ? (int) $data['label_id'] : null,
                'label_name' => ($data['label_name'] ?? '') !== '' ? $data['label_name'] : null,
                'label_color' => ($data['label_color'] ?? '') !== '' ? $data['label_color'] : null,
                'status' => $status,
                'scheduled_at' => $scheduledAt,
                'is_evergreen' => !empty($data['is_evergreen']) ? 1 : 0,
            ]);

            $postId = (int) $this->pdo->lastInsertId();
            $channelIds = $data['channel_ids'] ?? [];
            $customCaptions = is_array($data['custom_captions'] ?? null) ? $data['custom_captions'] : [];
            $targetStatus = ($status === 'scheduled' && $scheduledAt !== null) ? 'queued' : 'draft';

            if (is_array($channelIds) && $channelIds !== []) {
                $tStmt = $this->pdo->prepare(
                    'INSERT INTO post_targets (post_id, channel_id, format_type, custom_caption, first_comment, tagged_accounts, scheduled_at, publish_status)
                     VALUES (:post_id, :channel_id, :format_type, :custom_caption, :first_comment, :tagged_accounts, :scheduled_at, :publish_status)'
                );
                foreach ($channelIds as $channelId) {
                    $cid = (int) $channelId;
                    $override = trim((string) ($customCaptions[$cid] ?? $customCaptions[(string) $cid] ?? ''));
                    $tStmt->execute([
                        'post_id' => $postId,
                        'channel_id' => $cid,
                        'format_type' => $data['format_type'] ?? 'feed',
                        'custom_caption' => $override !== '' ? $override : null,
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

    public function update(int $postId, int $workspaceId, array $data): void
    {
        $this->pdo->beginTransaction();
        try {
            $scheduledAt = $data['scheduled_at'] ?? null;
            $requestedStatus = (string) ($data['status'] ?? 'draft');

            $stmt = $this->pdo->prepare(
                'UPDATE posts
                 SET title = :title,
                     base_caption = :base_caption,
                     hashtags = :hashtags,
                     label_id = :label_id,
                     label_name = :label_name,
                     label_color = :label_color,
                     scheduled_at = :scheduled_at,
                     is_evergreen = :is_evergreen,
                     status = CASE WHEN status IN (\'published\', \'partial\') THEN status ELSE :status END
                 WHERE id = :id AND workspace_id = :ws'
            );
            $stmt->execute([
                'title' => ($data['title'] ?? '') !== '' ? $data['title'] : null,
                'base_caption' => $data['base_caption'],
                'hashtags' => ($data['hashtags'] ?? '') !== '' ? $data['hashtags'] : null,
                'label_id' => !empty($data['label_id']) ? (int) $data['label_id'] : null,
                'label_name' => ($data['label_name'] ?? '') !== '' ? $data['label_name'] : null,
                'label_color' => ($data['label_color'] ?? '') !== '' ? $data['label_color'] : null,
                'scheduled_at' => $scheduledAt,
                'is_evergreen' => !empty($data['is_evergreen']) ? 1 : 0,
                'status' => $requestedStatus,
                'id' => $postId,
                'ws' => $workspaceId,
            ]);

            $existingStmt = $this->pdo->prepare(
                'SELECT id, channel_id, publish_status FROM post_targets WHERE post_id = :post_id'
            );
            $existingStmt->execute(['post_id' => $postId]);
            $existingByChannel = [];
            foreach ($existingStmt->fetchAll() as $row) {
                $existingByChannel[(int) $row['channel_id']] = $row;
            }

            $channelIds = array_values(array_unique(array_map('intval', $data['channel_ids'] ?? [])));
            $customCaptions = is_array($data['custom_captions'] ?? null) ? $data['custom_captions'] : [];
            $targetStatus = ($requestedStatus === 'scheduled' && $scheduledAt !== null) ? 'queued' : 'draft';

            // Remove only non-published targets that were unchecked
            foreach ($existingByChannel as $cid => $row) {
                if (!in_array($cid, $channelIds, true) && $row['publish_status'] !== 'published') {
                    $this->pdo->prepare('DELETE FROM post_targets WHERE id = :id')
                        ->execute(['id' => (int) $row['id']]);
                }
            }

            $updStmt = $this->pdo->prepare(
                'UPDATE post_targets
                 SET format_type = :format_type,
                     custom_caption = :custom_caption,
                     first_comment = :first_comment,
                     tagged_accounts = :tagged_accounts,
                     scheduled_at = :scheduled_at,
                     publish_status = CASE WHEN publish_status IN (\'draft\', \'queued\') THEN :publish_status ELSE publish_status END
                 WHERE id = :id AND publish_status <> \'published\''
            );
            $insStmt = $this->pdo->prepare(
                'INSERT INTO post_targets (post_id, channel_id, format_type, custom_caption, first_comment, tagged_accounts, scheduled_at, publish_status)
                 VALUES (:post_id, :channel_id, :format_type, :custom_caption, :first_comment, :tagged_accounts, :scheduled_at, :publish_status)'
            );

            foreach ($channelIds as $cid) {
                $override = trim((string) ($customCaptions[$cid] ?? $customCaptions[(string) $cid] ?? ''));
                if (isset($existingByChannel[$cid])) {
                    if ($existingByChannel[$cid]['publish_status'] !== 'published') {
                        $updStmt->execute([
                            'format_type' => $data['format_type'] ?? 'feed',
                            'custom_caption' => $override !== '' ? $override : null,
                            'first_comment' => !empty($data['first_comment']) ? $data['first_comment'] : null,
                            'tagged_accounts' => !empty($data['tagged_accounts']) ? $data['tagged_accounts'] : null,
                            'scheduled_at' => $scheduledAt,
                            'publish_status' => $targetStatus,
                            'id' => (int) $existingByChannel[$cid]['id'],
                        ]);
                    }
                } else {
                    $insStmt->execute([
                        'post_id' => $postId,
                        'channel_id' => $cid,
                        'format_type' => $data['format_type'] ?? 'feed',
                        'custom_caption' => $override !== '' ? $override : null,
                        'first_comment' => !empty($data['first_comment']) ? $data['first_comment'] : null,
                        'tagged_accounts' => !empty($data['tagged_accounts']) ? $data['tagged_accounts'] : null,
                        'scheduled_at' => $scheduledAt,
                        'publish_status' => $targetStatus,
                    ]);
                }
            }

            if (array_key_exists('media_ids', $data) && is_array($data['media_ids'])) {
                $this->pdo->prepare('UPDATE media_assets SET post_id = NULL WHERE post_id = :post_id AND workspace_id = :ws')
                    ->execute(['post_id' => $postId, 'ws' => $workspaceId]);
                if ($data['media_ids'] !== []) {
                    (new MediaRepository($this->pdo))->attachToPost($postId, $workspaceId, $data['media_ids']);
                }
            }

            $this->syncParentStatus($postId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function retryFailedTargets(int $postId, int $workspaceId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE post_targets pt
             INNER JOIN posts p ON p.id = pt.post_id
             SET pt.publish_status = 'queued',
                 pt.scheduled_at = UTC_TIMESTAMP(),
                 pt.error_message = NULL,
                 pt.locked_at = NULL,
                 pt.locked_by = NULL
             WHERE pt.post_id = :post_id
               AND p.workspace_id = :ws
               AND pt.publish_status = 'failed'"
        );
        $stmt->execute(['post_id' => $postId, 'ws' => $workspaceId]);
        $count = $stmt->rowCount();

        if ($count > 0) {
            $this->syncParentStatus($postId);
        }

        return $count;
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
                 error_message = NULL,
                 published_at = UTC_TIMESTAMP(),
                 locked_at = NULL,
                 locked_by = NULL
             WHERE id = :id"
        );
        $stmt->execute(['ext_id' => $externalPostId, 'id' => $targetId]);

        $this->syncParentStatus($postId);
    }

    public function markTargetFailed(int $targetId, string $errorMessage): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE post_targets
             SET publish_status = 'failed',
                 error_message = :error_message,
                 retry_count = retry_count + 1,
                 locked_at = NULL,
                 locked_by = NULL
             WHERE id = :id"
        );
        $stmt->execute([
            'error_message' => mb_substr($errorMessage, 0, 500),
            'id' => $targetId,
        ]);

        $postStmt = $this->pdo->prepare('SELECT post_id FROM post_targets WHERE id = :id LIMIT 1');
        $postStmt->execute(['id' => $targetId]);
        $postId = (int) ($postStmt->fetchColumn() ?: 0);
        if ($postId > 0) {
            $this->syncParentStatus($postId);
        }
    }

    public function syncParentStatus(int $postId): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT publish_status, COUNT(*) AS cnt
             FROM post_targets
             WHERE post_id = :post_id
             GROUP BY publish_status'
        );
        $stmt->execute(['post_id' => $postId]);
        $counts = [
            'draft' => 0,
            'queued' => 0,
            'processing' => 0,
            'published' => 0,
            'failed' => 0,
        ];
        $total = 0;
        foreach ($stmt->fetchAll() as $row) {
            $st = (string) $row['publish_status'];
            $cnt = (int) $row['cnt'];
            if (isset($counts[$st])) {
                $counts[$st] = $cnt;
            }
            $total += $cnt;
        }

        if ($total === 0) {
            return;
        }

        $nextStatus = null;
        if ($counts['queued'] === 0 && $counts['processing'] === 0 && $counts['draft'] === 0) {
            if ($counts['published'] === $total) {
                $nextStatus = 'published';
            } elseif ($counts['failed'] === $total) {
                $nextStatus = 'failed';
            } elseif ($counts['published'] > 0 && $counts['failed'] > 0) {
                $nextStatus = 'partial';
            }
        } elseif ($counts['queued'] > 0 || $counts['processing'] > 0) {
            $nextStatus = 'scheduled';
        }

        if ($nextStatus !== null) {
            $this->pdo->prepare(
                "UPDATE posts
                 SET status = :status
                 WHERE id = :id AND status <> 'pending_approval'"
            )->execute(['status' => $nextStatus, 'id' => $postId]);
        }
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
