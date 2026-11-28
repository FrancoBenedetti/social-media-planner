<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Manages post approval submissions, external review tokens, and approval audit events.
 */
final class ApprovalRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function submitForApproval(int $postId): string
    {
        $stmt = $this->pdo->prepare('SELECT approval_token FROM posts WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $existing = $stmt->fetchColumn();
        if ($existing === false) {
            throw new InvalidArgumentException('Post not found.');
        }

        $token = is_string($existing) && $existing !== ''
            ? $existing
            : bin2hex(random_bytes(24));

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "UPDATE posts
                 SET status = 'pending_approval', approval_token = :token
                 WHERE id = :id"
            )->execute(['token' => $token, 'id' => $postId]);

            // Ensure targets cannot auto-publish while awaiting review
            $this->pdo->prepare(
                "UPDATE post_targets
                 SET publish_status = 'draft'
                 WHERE post_id = :post_id AND publish_status = 'queued'"
            )->execute(['post_id' => $postId]);

            $this->pdo->commit();
            return $token;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function findPostByToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.workspace_id, p.title, p.base_caption, p.hashtags, p.status,
                    p.scheduled_at, p.approval_token, w.name AS workspace_name, w.timezone
             FROM posts p
             INNER JOIN workspaces w ON w.id = p.workspace_id
             WHERE p.approval_token = :token
             LIMIT 1'
        );
        $stmt->execute(['token' => $token]);
        $post = $stmt->fetch();
        if (!$post) {
            return null;
        }

        $postId = (int) $post['id'];

        $tStmt = $this->pdo->prepare(
            'SELECT pt.format_type, pt.first_comment, cc.platform, cc.account_handle
             FROM post_targets pt
             INNER JOIN channel_connections cc ON cc.id = pt.channel_id
             WHERE pt.post_id = :post_id'
        );
        $tStmt->execute(['post_id' => $postId]);
        $post['targets'] = $tStmt->fetchAll();

        $post['media'] = (new MediaRepository($this->pdo))->listForPosts([$postId])[$postId] ?? [];

        $eStmt = $this->pdo->prepare(
            'SELECT reviewer_name, decision, comment, created_at
             FROM approval_events
             WHERE post_id = :post_id
             ORDER BY id DESC'
        );
        $eStmt->execute(['post_id' => $postId]);
        $post['events'] = $eStmt->fetchAll();

        return $post;
    }

    public function recordDecision(int $postId, string $reviewerName, string $decision, ?string $comment = null): void
    {
        $reviewerName = trim($reviewerName);
        if ($reviewerName === '') {
            throw new InvalidArgumentException('Reviewer name is required.');
        }
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Invalid approval decision.');
        }

        $stmt = $this->pdo->prepare('SELECT workspace_id, scheduled_at FROM posts WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new InvalidArgumentException('Post not found.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO approval_events (post_id, reviewer_name, decision, comment)
                 VALUES (:post_id, :reviewer_name, :decision, :comment)'
            )->execute([
                'post_id' => $postId,
                'reviewer_name' => $reviewerName,
                'decision' => $decision,
                'comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : null,
            ]);

            if ($decision === 'approved') {
                $hasSchedule = !empty($row['scheduled_at']);
                $nextPostStatus = $hasSchedule ? 'scheduled' : 'approved';
                $this->pdo->prepare('UPDATE posts SET status = :status WHERE id = :id')
                    ->execute(['status' => $nextPostStatus, 'id' => $postId]);

                if ($hasSchedule) {
                    $this->pdo->prepare(
                        "UPDATE post_targets
                         SET publish_status = 'queued'
                         WHERE post_id = :post_id AND publish_status = 'draft'"
                    )->execute(['post_id' => $postId]);
                }
            } else {
                $this->pdo->prepare("UPDATE posts SET status = 'draft' WHERE id = :id")
                    ->execute(['id' => $postId]);
                $this->pdo->prepare(
                    "UPDATE post_targets
                     SET publish_status = 'draft'
                     WHERE post_id = :post_id AND publish_status = 'queued'"
                )->execute(['post_id' => $postId]);
            }

            $this->pdo->commit();

            (new WebhookDispatcher($this->pdo))->dispatch(
                (int) $row['workspace_id'],
                $decision === 'approved' ? 'post.approved' : 'post.rejected',
                [
                    'post_id' => $postId,
                    'reviewer_name' => $reviewerName,
                    'comment' => $comment,
                ]
            );
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
