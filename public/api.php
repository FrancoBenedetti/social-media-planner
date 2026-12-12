<?php
declare(strict_types=1);

use App\AiAssistant;
use App\ApiTokenRepository;
use App\ApprovalRepository;
use App\Auth;
use App\Database;
use App\LabelRepository;
use App\MediaRepository;
use App\MetricsRepository;
use App\MetricsSyncService;
use App\PlatformRules;
use App\PostRepository;
use App\QueueSlotService;
use App\SchedulerService;
use App\SignatureRepository;
use App\UserRepository;
use App\WebhookDispatcher;
use App\WorkspaceRepository;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = Database::connect($config['db']);
    $currentUser = Auth::requireAuthApi($pdo);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? '';

    if ($method === 'POST' && ($currentUser['auth_mode'] ?? 'session') !== 'bearer') {
        $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!Auth::verifyCsrf(is_string($csrfHeader) ? $csrfHeader : null)) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid CSRF token.']);
            exit;
        }
    }

    $enforceTokenWorkspace = static function (int $requestedWsId) use ($currentUser): void {
        if (($currentUser['auth_mode'] ?? '') === 'bearer' && isset($currentUser['token_workspace_id'])) {
            if ($requestedWsId > 0 && $requestedWsId !== (int) $currentUser['token_workspace_id']) {
                http_response_code(403);
                echo json_encode(['error' => 'API token is scoped to another workspace.']);
                exit;
            }
        }
    };

    $workspaceRepo = new WorkspaceRepository($pdo);
    $postRepo = new PostRepository($pdo);
    $userRepo = new UserRepository($pdo);

    if ($method === 'GET' && $action === 'bootstrap') {
        $workspaces = $workspaceRepo->listWorkspaces();
        $validIds = array_map(static fn(array $w): int => (int) $w['id'], $workspaces);
        $requestedId = isset($_GET['workspace_id']) ? (int) $_GET['workspace_id'] : 0;

        if (($currentUser['auth_mode'] ?? '') === 'bearer' && isset($currentUser['token_workspace_id'])) {
            $workspaceId = $requestedId > 0 ? $requestedId : (int) $currentUser['token_workspace_id'];
            $enforceTokenWorkspace($workspaceId);
        } else {
            $sessionId = isset($_SESSION['active_workspace_id']) ? (int) $_SESSION['active_workspace_id'] : 0;
            if ($requestedId > 0 && in_array($requestedId, $validIds, true)) {
                $workspaceId = $requestedId;
                $_SESSION['active_workspace_id'] = $workspaceId;
            } elseif ($sessionId > 0 && in_array($sessionId, $validIds, true)) {
                $workspaceId = $sessionId;
            } else {
                $workspaceId = (int) ($workspaces[0]['id'] ?? 1);
                $_SESSION['active_workspace_id'] = $workspaceId;
            }
        }

        echo json_encode([
            'current_user' => $currentUser,
            'workspaces' => $workspaces,
            'active_workspace_id' => $workspaceId,
            'channels' => $workspaceRepo->listChannels($workspaceId),
            'posts' => $postRepo->listByWorkspace($workspaceId),
            'signatures' => (new SignatureRepository($pdo))->listByWorkspace($workspaceId),
            'labels' => (new LabelRepository($pdo))->listByWorkspace($workspaceId),
            'platforms' => PlatformRules::all(),
            'due_queue_count' => $postRepo->countDueTargets(),
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'labels.list') {
        $wsId = (int) ($_GET['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
        $enforceTokenWorkspace($wsId);
        echo json_encode(['labels' => (new LabelRepository($pdo))->listByWorkspace($wsId)], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'signatures.list') {
        $wsId = (int) ($_GET['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
        $enforceTokenWorkspace($wsId);
        echo json_encode(['signatures' => (new SignatureRepository($pdo))->listByWorkspace($wsId)], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'channels.slots') {
        $channelId = (int) ($_GET['channel_id'] ?? 0);
        echo json_encode(['slots' => (new QueueSlotService($pdo))->listSlots($channelId)], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'tokens.list') {
        $wsId = (int) ($_GET['workspace_id'] ?? 1);
        $enforceTokenWorkspace($wsId);
        echo json_encode(['tokens' => (new ApiTokenRepository($pdo))->listByWorkspace($wsId)], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'webhooks.list') {
        $wsId = (int) ($_GET['workspace_id'] ?? 1);
        $enforceTokenWorkspace($wsId);
        echo json_encode(['webhooks' => (new WebhookDispatcher($pdo))->listByWorkspace($wsId)], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'users.list') {
        if ($currentUser['role'] !== 'admin') {
            http_response_code(403);
            echo json_encode(['error' => 'Admin access required.']);
            exit;
        }
        echo json_encode(['users' => $userRepo->listAll()], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && $action === 'workspaces.list') {
        if ($currentUser['role'] !== 'admin') {
            http_response_code(403);
            echo json_encode(['error' => 'Admin access required.']);
            exit;
        }
        echo json_encode(['workspaces' => $workspaceRepo->listWorkspaces()], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'GET' && ($action === 'analytics.summary' || $action === 'analytics.export_csv')) {
        $workspaceId = (int) ($_GET['workspace_id'] ?? 1);
        $days = max(1, min(365, (int) ($_GET['days'] ?? 30)));
        $platform = isset($_GET['platform']) ? trim((string) $_GET['platform']) : null;
        $endDate = isset($_GET['end']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['end'])
            ? (string) $_GET['end']
            : gmdate('Y-m-d');
        $startDate = isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['start'])
            ? (string) $_GET['start']
            : gmdate('Y-m-d', strtotime($endDate . ' -' . ($days - 1) . ' days'));

        $metricsRepo = new MetricsRepository($pdo);
        $data = $metricsRepo->getWorkspaceAnalytics($workspaceId, $startDate, $endDate, $platform);

        if ($action === 'analytics.export_csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="analytics_' . $workspaceId . '_' . $startDate . '_to_' . $endDate . '.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Section', 'Date / Platform', 'Followers / Format', 'Impressions', 'Reach', 'Interactions', 'Engagement Rate %']);
            foreach ($data['time_series'] as $pt) {
                fputcsv($out, ['Daily', $pt['date'], $pt['followers'], $pt['impressions'], $pt['reach'], $pt['interactions'], '']);
            }
            foreach ($data['top_posts'] as $post) {
                fputcsv($out, [
                    'Post',
                    $post['published_at'] . ' (' . $post['platform'] . ')',
                    $post['format_type'],
                    $post['impressions'],
                    $post['reach'],
                    $post['interactions'],
                    $post['engagement_rate'],
                ]);
            }
            fclose($out);
            exit;
        }

        echo json_encode($data, JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'POST' && $action === 'media.upload') {
        if ($currentUser['role'] === 'viewer') {
            http_response_code(403);
            echo json_encode(['error' => 'Viewers have read-only access.']);
            exit;
        }
        $workspaceId = (int) ($_POST['workspace_id'] ?? 0);
        if ($workspaceId <= 0) {
            http_response_code(422);
            echo json_encode(['error' => 'workspace_id is required.']);
            exit;
        }
        $mediaRepo = new MediaRepository($pdo);
        $asset = $mediaRepo->uploadMedia($workspaceId, $_FILES['file'] ?? [], __DIR__);
        echo json_encode(['ok' => true, 'asset' => $asset], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'POST' && $action === 'media.upload_cover') {
        if ($currentUser['role'] === 'viewer') {
            http_response_code(403);
            echo json_encode(['error' => 'Viewers have read-only access.']);
            exit;
        }
        $workspaceId = (int) ($_POST['workspace_id'] ?? 0);
        $assetId = (int) ($_POST['asset_id'] ?? 0);
        $file = $_FILES['file'] ?? [];
        if ($workspaceId <= 0 || $assetId <= 0 || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            http_response_code(422);
            echo json_encode(['error' => 'workspace_id, asset_id, and cover image file are required.']);
            exit;
        }
        $mediaRepo = new MediaRepository($pdo);
        $coverPath = $mediaRepo->attachCoverImage($assetId, $workspaceId, (string) $file['tmp_name'], __DIR__, true);
        echo json_encode(['ok' => true, 'cover_image_path' => $coverPath], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method === 'POST') {
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);

        if ($action === 'media.delete') {
            if ($currentUser['role'] === 'viewer') {
                http_response_code(403);
                echo json_encode(['error' => 'Viewers have read-only access.']);
                exit;
            }
            $mediaRepo = new MediaRepository($pdo);
            $mediaRepo->deleteAsset(
                (int) ($payload['id'] ?? 0),
                (int) ($payload['workspace_id'] ?? 0),
                __DIR__
            );
            echo json_encode(['ok' => true]);
            exit;
        }

        if (str_starts_with($action, 'posts.')) {
            if ($currentUser['role'] === 'viewer') {
                http_response_code(403);
                echo json_encode(['error' => 'Viewers have read-only access.']);
                exit;
            }

            if ($action === 'posts.queue_next') {
                $channelId = (int) ($payload['channel_id'] ?? 0);
                $workspaceId = (int) ($payload['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
                $enforceTokenWorkspace($workspaceId);
                $ws = null;
                foreach ($workspaceRepo->listWorkspaces() as $w) {
                    if ((int) $w['id'] === $workspaceId) {
                        $ws = $w;
                        break;
                    }
                }
                $tz = (string) ($ws['timezone'] ?? 'UTC');
                $nextUtc = (new QueueSlotService($pdo))->findNextAvailableSlot($channelId, $tz);
                if ($nextUtc === null) {
                    http_response_code(422);
                    echo json_encode(['error' => 'No active queue slots configured for this channel.']);
                    exit;
                }
                echo json_encode(['ok' => true, 'scheduled_at_utc' => $nextUtc], JSON_THROW_ON_ERROR);
                exit;
            }

            $validatePostRules = static function (int $wsId, array $payload) use ($pdo, $workspaceRepo): void {
                $status = (string) ($payload['status'] ?? 'draft');
                if (!in_array($status, ['scheduled', 'pending_approval'], true)) {
                    return;
                }
                $channelIds = array_map('intval', (array) ($payload['channel_ids'] ?? []));
                if ($channelIds === []) {
                    return;
                }
                $allChannels = $workspaceRepo->listChannels($wsId);
                $selectedChannels = array_values(array_filter(
                    $allChannels,
                    static fn(array $c): bool => in_array((int) $c['id'], $channelIds, true)
                ));
                $mediaIds = array_values(array_filter(array_map('intval', (array) ($payload['media_ids'] ?? []))));
                $mediaAssets = [];
                if ($mediaIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($mediaIds), '?'));
                    $mStmt = $pdo->prepare("SELECT id, media_type FROM media_assets WHERE workspace_id = ? AND id IN ({$placeholders})");
                    $mStmt->execute(array_merge([$wsId], $mediaIds));
                    $mediaAssets = $mStmt->fetchAll();
                }
                $errors = PlatformRules::validatePost(
                    $selectedChannels,
                    (string) ($payload['base_caption'] ?? ''),
                    is_array($payload['custom_captions'] ?? null) ? $payload['custom_captions'] : [],
                    $mediaAssets
                );
                if ($errors !== []) {
                    http_response_code(422);
                    echo json_encode(['error' => implode(' ', $errors), 'validation_errors' => $errors]);
                    exit;
                }
            };

            $resolveLabel = static function (int $wsId, array $payload) use ($pdo): array {
                $labelName = trim((string) ($payload['label_name'] ?? ''));
                $labelColor = trim((string) ($payload['label_color'] ?? '#6366f1'));
                $labelId = !empty($payload['label_id']) ? (int) $payload['label_id'] : null;
                $labelRepo = new LabelRepository($pdo);
                if ($labelId !== null) {
                    foreach ($labelRepo->listByWorkspace($wsId) as $lbl) {
                        if ((int) $lbl['id'] === $labelId) {
                            $payload['label_name'] = $lbl['name'];
                            $payload['label_color'] = $lbl['color'];
                            return $payload;
                        }
                    }
                }
                if ($labelName !== '') {
                    $payload['label_id'] = $labelRepo->upsert($wsId, $labelName, $labelColor);
                }
                return $payload;
            };

            if ($action === 'posts.create') {
                $wsId = (int) ($payload['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
                $payload['workspace_id'] = $wsId;
                $enforceTokenWorkspace($wsId);
                $caption = trim((string) ($payload['base_caption'] ?? ''));
                if ($caption === '') {
                    http_response_code(422);
                    echo json_encode(['error' => 'Caption is required.']);
                    exit;
                }
                $validatePostRules($wsId, $payload);
                $payload = $resolveLabel($wsId, $payload);
                $payload['author_id'] = (int) $currentUser['id'];
                if ($currentUser['role'] === 'creator' && ($payload['status'] ?? '') === 'scheduled') {
                    $payload['status'] = 'pending_approval';
                }
                $postId = $postRepo->create($payload);
                if (($payload['status'] ?? '') === 'pending_approval') {
                    (new ApprovalRepository($pdo))->submitForApproval($postId);
                }
                echo json_encode(['ok' => true, 'id' => $postId]);
                exit;
            }

            if ($action === 'posts.update') {
                $postId = (int) ($payload['id'] ?? 0);
                $wsId = (int) ($payload['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
                $enforceTokenWorkspace($wsId);
                if ($postId <= 0 || $postRepo->findById($postId, $wsId) === null) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Post not found.']);
                    exit;
                }
                $caption = trim((string) ($payload['base_caption'] ?? ''));
                if ($caption === '') {
                    http_response_code(422);
                    echo json_encode(['error' => 'Caption is required.']);
                    exit;
                }
                $validatePostRules($wsId, $payload);
                $payload = $resolveLabel($wsId, $payload);
                if ($currentUser['role'] === 'creator' && ($payload['status'] ?? '') === 'scheduled') {
                    $payload['status'] = 'pending_approval';
                }
                $postRepo->update($postId, $wsId, $payload);
                if (($payload['status'] ?? '') === 'pending_approval') {
                    (new ApprovalRepository($pdo))->submitForApproval($postId);
                }
                echo json_encode(['ok' => true, 'id' => $postId]);
                exit;
            }

            if ($action === 'posts.retry') {
                $postId = (int) ($payload['id'] ?? 0);
                $wsId = (int) ($payload['workspace_id'] ?? ($currentUser['token_workspace_id'] ?? 1));
                $enforceTokenWorkspace($wsId);
                $retried = $postRepo->retryFailedTargets($postId, $wsId);
                if ($retried === 0) {
                    http_response_code(422);
                    echo json_encode(['error' => 'No failed targets to retry for this post.']);
                    exit;
                }
                echo json_encode(['ok' => true, 'retried' => $retried]);
                exit;
            }

            if ($action === 'posts.reschedule') {
                $postId = (int) ($payload['id'] ?? 0);
                $scheduledAt = $payload['scheduled_at'] ?? null;
                $status = (string) ($payload['status'] ?? ($scheduledAt ? 'scheduled' : 'unscheduled'));
                if ($currentUser['role'] === 'creator' && $status === 'scheduled') {
                    $status = 'pending_approval';
                }
                $postRepo->reschedule($postId, $scheduledAt ?: null, $status);
                if ($status === 'pending_approval') {
                    (new ApprovalRepository($pdo))->submitForApproval($postId);
                }
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'posts.delete') {
                $postId = (int) ($payload['id'] ?? 0);
                $postRepo->delete($postId);
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'posts.submit_approval') {
                $postId = (int) ($payload['id'] ?? 0);
                $token = (new ApprovalRepository($pdo))->submitForApproval($postId);
                echo json_encode([
                    'ok' => true,
                    'approval_token' => $token,
                    'review_url' => 'review.php?token=' . $token,
                ]);
                exit;
            }

            if ($action === 'posts.approve' || $action === 'posts.reject') {
                if (!in_array($currentUser['role'], ['admin', 'editor'], true)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only editors or admins can approve or reject posts.']);
                    exit;
                }
                $postId = (int) ($payload['id'] ?? 0);
                $decision = $action === 'posts.approve' ? 'approved' : 'rejected';
                $comment = isset($payload['comment']) ? (string) $payload['comment'] : null;
                (new ApprovalRepository($pdo))->recordDecision($postId, (string) $currentUser['name'], $decision, $comment);
                echo json_encode(['ok' => true]);
                exit;
            }
        }

        if ($action === 'ai.suggest') {
            if ($currentUser['role'] === 'viewer') {
                http_response_code(403);
                echo json_encode(['error' => 'Viewers have read-only access.']);
                exit;
            }
            $ai = new AiAssistant(
                $config['ai']['url'],
                $config['ai']['key'],
                $config['ai']['model']
            );
            $suggestion = $ai->suggest(
                (string) ($payload['topic'] ?? ''),
                (string) ($payload['platform'] ?? 'instagram'),
                (string) ($payload['tone'] ?? 'engaging')
            );
            echo json_encode(['ok' => true] + $suggestion, JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action === 'signatures.create') {
            if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $wsId = (int) ($payload['workspace_id'] ?? 0);
                $enforceTokenWorkspace($wsId);
                $id = (new SignatureRepository($pdo))->create(
                    $wsId,
                    (string) ($payload['name'] ?? ''),
                    (string) ($payload['content'] ?? '')
                );
                echo json_encode(['ok' => true, 'id' => $id]);
                exit;
            }

            if ($action === 'signatures.delete') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $wsId = (int) ($payload['workspace_id'] ?? 0);
                $enforceTokenWorkspace($wsId);
                (new SignatureRepository($pdo))->delete((int) ($payload['id'] ?? 0), $wsId);
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'labels.create') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $wsId = (int) ($payload['workspace_id'] ?? 0);
                $enforceTokenWorkspace($wsId);
                $id = (new LabelRepository($pdo))->upsert(
                    $wsId,
                    (string) ($payload['name'] ?? ''),
                    (string) ($payload['color'] ?? '#6366f1')
                );
                echo json_encode(['ok' => true, 'id' => $id]);
                exit;
            }

            if ($action === 'labels.delete') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $wsId = (int) ($payload['workspace_id'] ?? 0);
                $enforceTokenWorkspace($wsId);
                (new LabelRepository($pdo))->delete((int) ($payload['id'] ?? 0), $wsId);
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'channels.slots_save') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                (new QueueSlotService($pdo))->saveSlots(
                    (int) ($payload['channel_id'] ?? 0),
                    is_array($payload['slots'] ?? null) ? $payload['slots'] : []
                );
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'tokens.create') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $wsId = (int) ($payload['workspace_id'] ?? 0);
                $created = (new ApiTokenRepository($pdo))->create(
                    $wsId,
                    (int) $currentUser['id'],
                    (string) ($payload['name'] ?? '')
                );
                echo json_encode(['ok' => true, 'id' => $created['id'], 'token' => $created['token']]);
                exit;
            }

            if ($action === 'tokens.revoke') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                (new ApiTokenRepository($pdo))->revoke(
                    (int) ($payload['id'] ?? 0),
                    (int) ($payload['workspace_id'] ?? 0)
                );
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'webhooks.create') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                $id = (new WebhookDispatcher($pdo))->create(
                    (int) ($payload['workspace_id'] ?? 0),
                    (string) ($payload['url'] ?? ''),
                    (string) ($payload['events'] ?? 'post.published,post.failed,post.approved,post.rejected'),
                    isset($payload['secret']) ? (string) $payload['secret'] : null
                );
                echo json_encode(['ok' => true, 'id' => $id]);
                exit;
            }

            if ($action === 'webhooks.delete') {
                if ($currentUser['role'] === 'viewer') {
                    http_response_code(403);
                    echo json_encode(['error' => 'Viewers have read-only access.']);
                    exit;
                }
                (new WebhookDispatcher($pdo))->delete(
                    (int) ($payload['id'] ?? 0),
                    (int) ($payload['workspace_id'] ?? 0)
                );
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'analytics.sync') {
                $workspaceId = (int) ($payload['workspace_id'] ?? 0);
                if ($workspaceId <= 0) {
                    http_response_code(422);
                    echo json_encode(['error' => 'workspace_id is required.']);
                    exit;
                }
                $sync = new MetricsSyncService($pdo, (string) ($config['app']['key'] ?? ''));
                $result = $sync->syncWorkspace($workspaceId);
                echo json_encode(['ok' => true, 'sync' => $result], JSON_THROW_ON_ERROR);
                exit;
            }

            if ($action === 'queue.process') {
                $isAuto = !empty($payload['auto']);
                $lastAuto = isset($_SESSION['last_auto_queue_at']) ? (int) $_SESSION['last_auto_queue_at'] : 0;
                if ($isAuto && $lastAuto > 0 && (time() - $lastAuto) < 30) {
                    echo json_encode([
                        'ok' => true,
                        'throttled' => true,
                        'summary' => null,
                        'due_queue_count' => $postRepo->countDueTargets(),
                    ], JSON_THROW_ON_ERROR);
                    exit;
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['last_auto_queue_at'] = time();
                }
                $scheduler = new SchedulerService(
                    $postRepo,
                    (string) ($config['app']['key'] ?? ''),
                    (string) ($config['app']['url'] ?? ''),
                    $pdo
                );
                $summary = $scheduler->runOnce(10);
                echo json_encode([
                    'ok' => true,
                    'throttled' => false,
                    'summary' => $summary,
                    'due_queue_count' => $postRepo->countDueTargets(),
                ], JSON_THROW_ON_ERROR);
                exit;
            }

        if (str_starts_with($action, 'users.') || str_starts_with($action, 'workspaces.')) {
            if ($currentUser['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['error' => 'Admin access required.']);
                exit;
            }

            if ($action === 'users.create') {
                $newId = $userRepo->create(
                    (string) ($payload['name'] ?? ''),
                    (string) ($payload['email'] ?? ''),
                    (string) ($payload['password'] ?? ''),
                    (string) ($payload['role'] ?? 'creator')
                );
                echo json_encode(['ok' => true, 'id' => $newId]);
                exit;
            }

            if ($action === 'users.update') {
                $targetId = (int) ($payload['id'] ?? 0);
                if ($targetId === (int) $currentUser['id']) {
                    if (isset($payload['is_active']) && !$payload['is_active']) {
                        http_response_code(422);
                        echo json_encode(['error' => 'You cannot deactivate your own account.']);
                        exit;
                    }
                    if (isset($payload['role']) && $payload['role'] !== 'admin') {
                        http_response_code(422);
                        echo json_encode(['error' => 'You cannot demote your own admin role.']);
                        exit;
                    }
                }
                $userRepo->update($targetId, $payload);
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'workspaces.create') {
                $newId = $workspaceRepo->create(
                    (string) ($payload['name'] ?? ''),
                    (string) ($payload['timezone'] ?? 'Africa/Johannesburg')
                );
                echo json_encode(['ok' => true, 'id' => $newId]);
                exit;
            }

            if ($action === 'workspaces.update') {
                $workspaceRepo->update(
                    (int) ($payload['id'] ?? 0),
                    (string) ($payload['name'] ?? ''),
                    (string) ($payload['timezone'] ?? 'Africa/Johannesburg')
                );
                echo json_encode(['ok' => true]);
                exit;
            }

            if ($action === 'workspaces.delete') {
                $workspaceRepo->delete((int) ($payload['id'] ?? 0));
                echo json_encode(['ok' => true]);
                exit;
            }
        }
    }

    http_response_code(404);
    echo json_encode(['error' => 'Unknown action']);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
