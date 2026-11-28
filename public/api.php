<?php
declare(strict_types=1);

use App\AiAssistant;
use App\ApprovalRepository;
use App\Auth;
use App\Database;
use App\MediaRepository;
use App\MetricsRepository;
use App\MetricsSyncService;
use App\PostRepository;
use App\UserRepository;
use App\WorkspaceRepository;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = Database::connect($config['db']);
    $currentUser = Auth::requireAuthApi($pdo);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? '';

    if ($method === 'POST') {
        $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!Auth::verifyCsrf(is_string($csrfHeader) ? $csrfHeader : null)) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid CSRF token.']);
            exit;
        }
    }

    $workspaceRepo = new WorkspaceRepository($pdo);
    $postRepo = new PostRepository($pdo);
    $userRepo = new UserRepository($pdo);

    if ($method === 'GET' && $action === 'bootstrap') {
        $workspaces = $workspaceRepo->listWorkspaces();
        $workspaceId = isset($_GET['workspace_id'])
            ? (int) $_GET['workspace_id']
            : (int) ($workspaces[0]['id'] ?? 1);

        echo json_encode([
            'current_user' => $currentUser,
            'workspaces' => $workspaces,
            'active_workspace_id' => $workspaceId,
            'channels' => $workspaceRepo->listChannels($workspaceId),
            'posts' => $postRepo->listByWorkspace($workspaceId),
        ], JSON_THROW_ON_ERROR);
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

            if ($action === 'posts.create') {
                $caption = trim((string) ($payload['base_caption'] ?? ''));
                if ($caption === '') {
                    http_response_code(422);
                    echo json_encode(['error' => 'Caption is required.']);
                    exit;
                }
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

        if (str_starts_with($action, 'users.')) {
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
