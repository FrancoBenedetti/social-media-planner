<?php
declare(strict_types=1);

/**
 * Zero-dependency integration test suite for Social Media Planner.
 * Usage: php tests/run.php
 */

use App\AiAssistant;
use App\ApiTokenRepository;
use App\ApprovalRepository;
use App\Auth;
use App\ChannelRepository;
use App\Crypto;
use App\Database;
use App\MediaRepository;
use App\MetricsRepository;
use App\MetricsSyncService;
use App\Migrator;
use App\PostRepository;
use App\Publishers\BlueskyPublisher;
use App\Publishers\DiscordWebhookPublisher;
use App\Publishers\HttpClient;
use App\Publishers\LinkedInPublisher;
use App\Publishers\MastodonPublisher;
use App\Publishers\MetaGraphPublisher;
use App\Publishers\PublishException;
use App\Publishers\TelegramPublisher;
use App\QueueSlotService;
use App\ReleaseChecker;
use App\SchedulerService;
use App\SignatureRepository;
use App\UserRepository;
use App\WebhookDispatcher;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $detail = $msg !== '' ? "{$msg}: " : '';
        throw new RuntimeException($detail . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

// Create isolated test workspace so seed data stays untouched
$pdo->prepare("INSERT INTO workspaces (name, timezone) VALUES ('__Test Workspace__', 'UTC')")->execute();
$testWorkspaceId = (int) $pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO channel_connections (workspace_id, platform, account_name, account_handle, status)
     VALUES (:ws, 'instagram', 'Test IG', '@test_ig', 'connected')"
)->execute(['ws' => $testWorkspaceId]);
$testChannelId = (int) $pdo->lastInsertId();

$testEmail = 'test_' . bin2hex(random_bytes(4)) . '@example.com';
$createdUserId = null;

try {
    $userRepo = new UserRepository($pdo);
    $postRepo = new PostRepository($pdo);
    $scheduler = new SchedulerService($postRepo);

    test('UserRepository creates user with hashed password and verifies it', function () use ($userRepo, $testEmail, &$createdUserId): void {
        $createdUserId = $userRepo->create('Test User', $testEmail, 'StrongPass123!', 'creator');
        assertTrue($createdUserId > 0, 'User ID should be positive');

        $found = $userRepo->findByEmail($testEmail);
        assertTrue($found !== null, 'User should be found by email');
        assertTrue(password_verify('StrongPass123!', $found['password_hash']), 'Password hash should verify');
        assertSame('creator', $found['role']);
    });

    test('UserRepository rejects weak password and invalid role', function () use ($userRepo): void {
        $rejectedShort = false;
        try {
            $userRepo->create('Bad', 'bad@example.com', 'short', 'creator');
        } catch (InvalidArgumentException) {
            $rejectedShort = true;
        }
        assertTrue($rejectedShort, 'Should reject password < 8 chars');

        $rejectedRole = false;
        try {
            $userRepo->create('Bad', 'bad2@example.com', 'StrongPass123!', 'superadmin');
        } catch (InvalidArgumentException) {
            $rejectedRole = true;
        }
        assertTrue($rejectedRole, 'Should reject invalid role');
    });

    test('UserRepository updates role, active status, and password', function () use ($userRepo, $testEmail, &$createdUserId): void {
        assertTrue($createdUserId !== null);
        $userRepo->update($createdUserId, [
            'role' => 'editor',
            'is_active' => false,
            'password' => 'NewStrongPass456!',
        ]);
        $updated = $userRepo->findByEmail($testEmail);
        assertSame('editor', $updated['role']);
        assertSame(0, (int) $updated['is_active']);
        assertTrue(password_verify('NewStrongPass456!', $updated['password_hash']));
    });

    test('PostRepository creates draft, reschedules to queued, and deletes', function () use ($postRepo, $testWorkspaceId, $testChannelId, &$createdUserId): void {
        $postId = $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'author_id' => $createdUserId,
            'title' => 'Draft Test',
            'base_caption' => 'Hello world',
            'hashtags' => '#test',
            'first_comment' => 'First!',
            'format_type' => 'feed',
            'channel_ids' => [$testChannelId],
            'scheduled_at' => null,
            'status' => 'draft',
        ]);

        $list = $postRepo->listByWorkspace($testWorkspaceId);
        assertSame(1, count($list));
        assertSame('draft', $list[0]['status']);
        assertSame('First!', $list[0]['targets'][0]['first_comment']);

        $futureUtc = gmdate('Y-m-d H:i:s', time() + 3600);
        $postRepo->reschedule($postId, $futureUtc, 'scheduled');
        $listAfter = $postRepo->listByWorkspace($testWorkspaceId);
        assertSame('scheduled', $listAfter[0]['status']);
        assertSame('queued', $listAfter[0]['targets'][0]['publish_status']);

        $postRepo->delete($postId);
        assertSame(0, count($postRepo->listByWorkspace($testWorkspaceId)));
    });

    test('SchedulerService atomically claims and publishes due post once', function () use ($postRepo, $scheduler, $testWorkspaceId, $testChannelId): void {
        $pastUtc = gmdate('Y-m-d H:i:s', time() - 60);
        $postId = $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'title' => 'Due Post',
            'base_caption' => 'Publish me now',
            'hashtags' => '',
            'first_comment' => '',
            'format_type' => 'feed',
            'channel_ids' => [$testChannelId],
            'scheduled_at' => $pastUtc,
            'status' => 'scheduled',
        ]);

        $firstRun = $scheduler->runOnce(10);
        assertTrue($firstRun['claimed'] >= 1, 'Should claim due target');
        assertTrue($firstRun['published'] >= 1, 'Should publish due target');
        assertSame(0, $firstRun['failed']);

        $posts = $postRepo->listByWorkspace($testWorkspaceId);
        $match = array_values(array_filter($posts, static fn(array $p): bool => (int) $p['id'] === $postId));
        assertSame('published', $match[0]['status']);
        assertSame('published', $match[0]['targets'][0]['publish_status']);

        // Second run must not double-publish the same post
        $secondRun = $scheduler->runOnce(10);
        assertSame(0, $secondRun['claimed'], 'Already-published post must not be claimed again');
    });

    test('MediaRepository rejects non-image MIME types', function () use ($pdo, $testWorkspaceId): void {
        $mediaRepo = new MediaRepository($pdo);
        $tmpTxt = sys_get_temp_dir() . '/spoofed_' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($tmpTxt, '<?php echo "not an image";');
        $publicDir = dirname(__DIR__) . '/public';

        $rejected = false;
        try {
            $mediaRepo->storeValidatedImage($testWorkspaceId, $tmpTxt, $publicDir, false);
        } catch (InvalidArgumentException) {
            $rejected = true;
        } finally {
            @unlink($tmpTxt);
        }
        assertTrue($rejected, 'Should reject PHP/text file disguised as .jpg');
    });

    test('MediaRepository stores valid PNGs, preserves carousel sort_order, and deletes files', function () use ($pdo, $postRepo, $testWorkspaceId, $testChannelId): void {
        $mediaRepo = new MediaRepository($pdo);
        $publicDir = dirname(__DIR__) . '/public';
        // Minimal valid 1x1 transparent PNG
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

        $tmp1 = sys_get_temp_dir() . '/img1_' . bin2hex(random_bytes(4)) . '.png';
        $tmp2 = sys_get_temp_dir() . '/img2_' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($tmp1, $pngBytes);
        file_put_contents($tmp2, $pngBytes);

        try {
            $a1 = $mediaRepo->storeValidatedImage($testWorkspaceId, $tmp1, $publicDir, false);
            $a2 = $mediaRepo->storeValidatedImage($testWorkspaceId, $tmp2, $publicDir, false);
            assertTrue(is_file($publicDir . '/' . $a1['file_path']), 'Stored image 1 should exist on disk');

            // Attach in reverse order [a2, a1] to verify carousel ordering
            $postId = $postRepo->create([
                'workspace_id' => $testWorkspaceId,
                'title' => 'Carousel Test',
                'base_caption' => 'Slide show',
                'hashtags' => '',
                'first_comment' => '',
                'format_type' => 'carousel',
                'channel_ids' => [$testChannelId],
                'media_ids' => [$a2['id'], $a1['id']],
                'scheduled_at' => null,
                'status' => 'draft',
            ]);

            $posts = $postRepo->listByWorkspace($testWorkspaceId);
            $match = array_values(array_filter($posts, static fn(array $p): bool => (int) $p['id'] === $postId));
            assertSame(2, count($match[0]['media']));
            assertSame($a2['id'], (int) $match[0]['media'][0]['id']);
            assertSame($a1['id'], (int) $match[0]['media'][1]['id']);

            $mediaRepo->deleteAsset($a1['id'], $testWorkspaceId, $publicDir);
            $mediaRepo->deleteAsset($a2['id'], $testWorkspaceId, $publicDir);
            assertTrue(!is_file($publicDir . '/' . $a1['file_path']), 'Deleted image 1 should be removed from disk');
        } finally {
            @unlink($tmp1);
            @unlink($tmp2);
        }
    });

    test('ApprovalRepository blocks publishing until approved, logs events, and queues on approval', function () use ($pdo, $postRepo, $scheduler, $testWorkspaceId, $testChannelId): void {
        $approvalRepo = new ApprovalRepository($pdo);
        $pastUtc = gmdate('Y-m-d H:i:s', time() - 60);

        $postId = $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'title' => 'Approval Test',
            'base_caption' => 'Needs client sign-off',
            'hashtags' => '',
            'first_comment' => '',
            'format_type' => 'feed',
            'channel_ids' => [$testChannelId],
            'scheduled_at' => $pastUtc,
            'status' => 'scheduled',
        ]);

        $token = $approvalRepo->submitForApproval($postId);
        assertTrue(strlen($token) >= 32, 'Approval token should be generated');

        // Scheduler must NOT publish while pending_approval
        $whilePending = $scheduler->runOnce(10);
        assertSame(0, $whilePending['claimed'], 'Pending post must not be claimed');

        // Rejecting returns post to draft and logs event
        $approvalRepo->recordDecision($postId, 'Client A', 'rejected', 'Please tweak headline');
        $afterReject = $approvalRepo->findPostByToken($token);
        assertSame('draft', $afterReject['status']);
        assertSame('rejected', $afterReject['events'][0]['decision']);
        assertSame(0, $scheduler->runOnce(10)['claimed'], 'Rejected post must not be claimed');

        // Approving re-queues scheduled post so scheduler publishes it
        $approvalRepo->recordDecision($postId, 'Client A', 'approved', 'Looks great');
        $afterApprove = $approvalRepo->findPostByToken($token);
        assertSame('scheduled', $afterApprove['status']);
        assertSame('approved', $afterApprove['events'][0]['decision']);

        $afterRun = $scheduler->runOnce(10);
        assertSame(1, $afterRun['published'], 'Approved due post should now publish');
    });

    test('Crypto encrypts/decrypts with AES-256-GCM and rejects tampered ciphertext', function (): void {
        $key = 'unit_test_secret_key_32_bytes_min';
        $cipher = Crypto::encrypt('oauth_token_123', $key);
        assertTrue($cipher !== 'oauth_token_123', 'Ciphertext must not equal plaintext');
        assertSame('oauth_token_123', Crypto::decrypt($cipher, $key));

        $raw = base64_decode($cipher, true);
        $tampered = base64_encode(substr($raw, 0, -1) . chr(ord($raw[-1]) ^ 0xFF));
        $failedDecrypt = false;
        try {
            Crypto::decrypt($tampered, $key);
        } catch (RuntimeException) {
            $failedDecrypt = true;
        }
        assertTrue($failedDecrypt, 'Tampered ciphertext must fail authentication tag');
    });

    test('ChannelRepository encrypts access token at rest', function () use ($pdo, $testWorkspaceId): void {
        $key = 'channel_test_key';
        $repo = new ChannelRepository($pdo, $key);
        $chId = $repo->connect($testWorkspaceId, 'linkedin', 'Test LI', 'Acme', 'urn:li:organization:99', 'secret_li_tok');

        $stored = $pdo->prepare('SELECT encrypted_access_token FROM channel_connections WHERE id = :id');
        $stored->execute(['id' => $chId]);
        $enc = (string) $stored->fetchColumn();

        assertTrue($enc !== 'secret_li_tok' && $enc !== '', 'Token must be encrypted in DB');
        assertSame('secret_li_tok', $repo->decryptToken($enc));
    });

    test('MetaGraphPublisher publishes IG container, post, and first_comment', function (): void {
        $calls = [];
        $mockHttp = new HttpClient(function (string $method, string $url, array $payload) use (&$calls): array {
            $calls[] = [$method, $url, $payload];
            if (str_ends_with($url, '/media')) {
                return ['id' => 'creation_999'];
            }
            if (str_ends_with($url, '/media_publish')) {
                return ['id' => 'ig_post_777'];
            }
            if (str_ends_with($url, '/comments')) {
                return ['id' => 'comment_111'];
            }
            return [];
        });

        $pub = new MetaGraphPublisher($mockHttp);
        $id = $pub->publish([
            'platform' => 'instagram',
            'external_account_id' => '17841400',
            'base_caption' => 'Hello IG',
            'hashtags' => '#launch',
            'first_comment' => 'Check bio!',
        ], ['https://example.com/img.jpg'], 'tok_abc');

        assertSame('ig_post_777', $id);
        assertSame(3, count($calls), 'Should call /media, /media_publish, and /comments');
        assertSame('Check bio!', $calls[2][2]['message']);
    });

    test('LinkedInPublisher publishes post and first_comment', function (): void {
        $calls = [];
        $mockHttp = new HttpClient(function (string $method, string $url, array $payload) use (&$calls): array {
            $calls[] = [$method, $url, $payload];
            if (str_ends_with($url, '/posts')) {
                return ['id' => 'urn:li:share:555'];
            }
            return ['id' => 'urn:li:comment:1'];
        });

        $pub = new LinkedInPublisher($mockHttp);
        $id = $pub->publish([
            'platform' => 'linkedin',
            'external_account_id' => 'urn:li:organization:42',
            'base_caption' => 'Hello LinkedIn',
            'hashtags' => '',
            'first_comment' => 'Read more in comments',
        ], [], 'li_tok');

        assertSame('urn:li:share:555', $id);
        assertSame(2, count($calls), 'Should call /posts and /comments');
    });

    test('SchedulerService requeues target with backoff on transient HTTP error', function () use ($pdo, $postRepo, $testWorkspaceId): void {
        $key = 'scheduler_retry_key';
        $chRepo = new ChannelRepository($pdo, $key);
        $liChId = $chRepo->connect($testWorkspaceId, 'linkedin', 'Retry LI', 'Acme', 'urn:li:org:1', 'tok');

        $pastUtc = gmdate('Y-m-d H:i:s', time() - 60);
        $postId = $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'title' => 'Retry Test',
            'base_caption' => 'Transient fail',
            'hashtags' => '',
            'first_comment' => '',
            'format_type' => 'feed',
            'channel_ids' => [$liChId],
            'scheduled_at' => $pastUtc,
            'status' => 'scheduled',
        ]);

        $failingHttp = new HttpClient(function (): array {
            throw new PublishException('Rate limited', true, 429);
        });
        $retryScheduler = new SchedulerService($postRepo, $key, 'http://localhost', $pdo, $failingHttp);
        $res = $retryScheduler->runOnce(10);

        assertSame(1, $res['retried'], 'Transient error should trigger retry');
        assertSame(0, $res['failed']);

        $posts = $postRepo->listByWorkspace($testWorkspaceId);
        $match = array_values(array_filter($posts, static fn(array $p): bool => (int) $p['id'] === $postId));
        assertSame('queued', $match[0]['targets'][0]['publish_status']);
    });

    test('MediaRepository stores MP4 video with custom cover and PostRepository saves tagged_accounts', function () use ($pdo, $postRepo, $testWorkspaceId, $testChannelId): void {
        $mediaRepo = new MediaRepository($pdo);
        $publicDir = dirname(__DIR__) . '/public';

        // Minimal ISO Base Media File (MP4) ftyp header recognized by libmagic/finfo
        $mp4Bytes = hex2bin('000000186674797069736f6d0000020069736f6d69736f326d703431');
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

        $tmpVid = sys_get_temp_dir() . '/vid_' . bin2hex(random_bytes(4)) . '.mp4';
        $tmpCover = sys_get_temp_dir() . '/cov_' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($tmpVid, $mp4Bytes);
        file_put_contents($tmpCover, $pngBytes);

        try {
            $vid = $mediaRepo->storeValidatedMedia($testWorkspaceId, $tmpVid, $publicDir, false);
            assertSame('video', $vid['media_type']);

            $coverPath = $mediaRepo->attachCoverImage($vid['id'], $testWorkspaceId, $tmpCover, $publicDir, false);
            assertTrue(is_file($publicDir . '/' . $coverPath), 'Cover image should exist on disk');

            $postId = $postRepo->create([
                'workspace_id' => $testWorkspaceId,
                'title' => 'Reel Test',
                'base_caption' => 'Watch this reel',
                'hashtags' => '#reels',
                'tagged_accounts' => '@partner1, @creator2',
                'first_comment' => '',
                'format_type' => 'reel',
                'channel_ids' => [$testChannelId],
                'media_ids' => [$vid['id']],
                'scheduled_at' => null,
                'status' => 'draft',
            ]);

            $posts = $postRepo->listByWorkspace($testWorkspaceId);
            $match = array_values(array_filter($posts, static fn(array $p): bool => (int) $p['id'] === $postId));
            assertSame('@partner1, @creator2', $match[0]['targets'][0]['tagged_accounts']);
            assertSame($coverPath, $match[0]['media'][0]['cover_image_path']);

            $mediaRepo->deleteAsset($vid['id'], $testWorkspaceId, $publicDir);
            assertTrue(!is_file($publicDir . '/' . $vid['file_path']), 'Video should be deleted');
            assertTrue(!is_file($publicDir . '/' . $coverPath), 'Cover should be deleted with video');
        } finally {
            @unlink($tmpVid);
            @unlink($tmpCover);
        }
    });

    test('AiAssistant handles missing API key gracefully and parses mocked suggestion', function (): void {
        $unconfigured = new AiAssistant('https://api.openai.com/v1/chat/completions', '');
        $threw = false;
        try {
            $unconfigured->suggest('Summer sale');
        } catch (RuntimeException) {
            $threw = true;
        }
        assertTrue($threw, 'Should throw clear error when AI_API_KEY is empty');

        $mockHttp = new HttpClient(fn(): array => [
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'caption' => 'Brighten your weekend with our summer drop!',
                        'hashtags' => '#summer #newdrop',
                    ]),
                ],
            ]],
        ]);

        $ai = new AiAssistant('https://api.openai.com/v1/chat/completions', 'sk-test', 'gpt-4o-mini', $mockHttp);
        $res = $ai->suggest('Summer drop', 'instagram');
        assertSame('Brighten your weekend with our summer drop!', $res['caption']);
        assertSame('#summer #newdrop', $res['hashtags']);
    });

    test('Migrator tracks applied migrations idempotently', function () use ($pdo): void {
        $sqlDir = dirname(__DIR__) . '/sql';
        Migrator::runPending($pdo, $sqlDir);
        $pending = Migrator::getPending($pdo, $sqlDir);
        assertSame(0, count($pending), 'All SQL migrations should be recorded in schema_migrations');
    });

    test('ReleaseChecker detects newer GitHub release and handles equal/offline gracefully', function (): void {
        $newer = new ReleaseChecker('1.0.0', 'acme/planner', fn(): array => [
            'tag_name' => 'v1.2.0',
            'html_url' => 'https://github.com/acme/planner/releases/tag/v1.2.0',
            'zipball_url' => 'https://api.github.com/repos/acme/planner/zipball/v1.2.0',
            'body' => 'Added analytics',
        ]);
        $resNew = $newer->check(true);
        assertTrue($resNew['update_available'], 'v1.2.0 should be detected as newer than 1.0.0');
        assertSame('1.2.0', $resNew['latest_version']);

        $same = new ReleaseChecker('1.2.0', 'acme/planner', fn(): array => [
            'tag_name' => 'v1.2.0',
        ]);
        assertTrue(!$same->check(true)['update_available'], 'Same version should not prompt update');

        $offline = new ReleaseChecker('1.0.0', 'acme/planner', function (): array {
            throw new RuntimeException('Network timeout');
        });
        $resErr = $offline->check(true);
        assertTrue(!$resErr['update_available']);
        assertSame('Network timeout', $resErr['error']);
    });

    test('MetricsRepository aggregates daily channel metrics, post metrics, and continuous time series', function () use ($pdo, $postRepo): void {
        $pdo->prepare("INSERT INTO workspaces (name, timezone) VALUES ('__MetricsRepo__', 'UTC')")->execute();
        $repoWsId = (int) $pdo->lastInsertId();

        try {
            $pdo->prepare(
                "INSERT INTO channel_connections (workspace_id, platform, account_name, account_handle, status)
                 VALUES (:ws, 'instagram', 'Repo IG', '@repo_ig', 'connected')"
            )->execute(['ws' => $repoWsId]);
            $repoChId = (int) $pdo->lastInsertId();

            $metricsRepo = new MetricsRepository($pdo);
            $day1 = gmdate('Y-m-d', strtotime('-2 days'));
            $day2 = gmdate('Y-m-d');

            $metricsRepo->upsertChannelDailyMetric($repoChId, $day1, [
                'followers_count' => 100,
                'impressions' => 450,
                'reach' => 300,
                'profile_views' => 25,
            ]);
            $metricsRepo->upsertChannelDailyMetric($repoChId, $day2, [
                'followers_count' => 112,
                'impressions' => 600,
                'reach' => 400,
                'profile_views' => 40,
            ]);

            $postId = $postRepo->create([
                'workspace_id' => $repoWsId,
                'title' => 'Analytics Test Post',
                'base_caption' => 'Testing post metrics',
                'hashtags' => '#test',
                'scheduled_at' => gmdate('Y-m-d H:i:s'),
                'channel_ids' => [$repoChId],
                'format_type' => 'feed',
            ]);
            $tStmt = $pdo->prepare('SELECT id FROM post_targets WHERE post_id = :pid LIMIT 1');
            $tStmt->execute(['pid' => $postId]);
            $targetId = (int) $tStmt->fetchColumn();
            $pdo->prepare("UPDATE post_targets SET publish_status = 'published', external_post_id = 'ig_media_99', published_at = UTC_TIMESTAMP() WHERE id = :id")
                ->execute(['id' => $targetId]);

            $metricsRepo->upsertPostMetric($targetId, [
                'impressions' => 500,
                'reach' => 350,
                'likes' => 40,
                'comments' => 10,
                'shares' => 5,
                'saves' => 15,
                'video_views' => 0,
            ]);

            $analytics = $metricsRepo->getWorkspaceAnalytics($repoWsId, $day1, $day2);
            assertSame(112, $analytics['summary']['followers']);
            assertSame(12, $analytics['summary']['followers_delta']);
            assertSame(1050, $analytics['summary']['impressions']);
            assertSame(70, $analytics['summary']['interactions']);
            assertSame(10.0, $analytics['summary']['engagement_rate']);
            assertSame(3, count($analytics['time_series']), 'Should fill missing middle day');
            assertSame(100, $analytics['time_series'][1]['followers'], 'Middle day should carry forward followers');
            assertSame(1, count($analytics['top_posts']));
            assertSame(70, $analytics['top_posts'][0]['interactions']);
        } finally {
            $pdo->prepare('DELETE FROM workspaces WHERE id = :id')->execute(['id' => $repoWsId]);
        }
    });

    test('MetricsSyncService syncs Meta IG and LinkedIn organization metrics via mocked HttpClient', function () use ($pdo): void {
        $key = bin2hex(random_bytes(16));
        $encToken = Crypto::encrypt('tok_test_123', $key);

        $pdo->prepare("INSERT INTO workspaces (name, timezone) VALUES ('__MetricsSync__', 'UTC')")->execute();
        $syncWsId = (int) $pdo->lastInsertId();

        try {
            $pdo->prepare(
                "INSERT INTO channel_connections (workspace_id, platform, account_name, external_account_id, encrypted_access_token, status)
                 VALUES (:ws, 'linkedin', 'Org Page', 'urn:li:organization:555', :tok, 'connected')"
            )->execute(['ws' => $syncWsId, 'tok' => $encToken]);
            $liChannelId = (int) $pdo->lastInsertId();

            $mockHttp = new HttpClient(static function (string $method, string $url): array {
                assertSame('GET', $method);
                if (str_contains($url, 'organizationalEntityFollowerStatistics')) {
                    return ['elements' => [['followerCountsByAssociationType' => [['followerCounts' => ['organicFollowerCount' => 250, 'paidFollowerCount' => 10]]]]]];
                }
                if (str_contains($url, 'organizationPageStatistics')) {
                    return ['elements' => [['totalPageStatistics' => ['views' => ['allPageViews' => ['pageViews' => 88]]]]]];
                }
                return [];
            });

            $sync = new MetricsSyncService($pdo, $key, $mockHttp);
            $res = $sync->syncWorkspace($syncWsId);
            assertSame(1, $res['channels_synced'], 'LinkedIn organization channel should sync');
            assertSame([], $res['errors']);

            $row = $pdo->prepare('SELECT followers_count, profile_views FROM channel_daily_metrics WHERE channel_id = :cid');
            $row->execute(['cid' => $liChannelId]);
            $saved = $row->fetch();
            assertSame(260, (int) $saved['followers_count']);
            assertSame(88, (int) $saved['profile_views']);
        } finally {
            $pdo->prepare('DELETE FROM workspaces WHERE id = :id')->execute(['id' => $syncWsId]);
        }
    });

    test('SignatureRepository and PostRepository labels persist per workspace', function () use ($pdo, $testWorkspaceId, $postRepo): void {
        $sigRepo = new SignatureRepository($pdo);
        $sigId = $sigRepo->create($testWorkspaceId, 'Default CTA', 'Follow us @acme #marketing');
        assertTrue($sigId > 0);
        $list = $sigRepo->listByWorkspace($testWorkspaceId);
        assertTrue(count($list) >= 1);

        $postId = $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'title' => 'Labeled Post',
            'base_caption' => 'Hello labels',
            'hashtags' => '#launch',
            'label_name' => 'Launch',
            'label_color' => '#10b981',
            'status' => 'unscheduled',
        ]);
        $posts = $postRepo->listByWorkspace($testWorkspaceId);
        $found = array_values(array_filter($posts, static fn(array $p): bool => (int) $p['id'] === $postId));
        assertSame('Launch', $found[0]['label_name']);
        assertSame('#10b981', $found[0]['label_color']);

        $sigRepo->delete($sigId, $testWorkspaceId);
    });

    test('QueueSlotService finds next open slot and skips occupied slots', function () use ($pdo, $testWorkspaceId, $testChannelId, $postRepo): void {
        $slots = new QueueSlotService($pdo);
        $nowUtc = new DateTimeImmutable('2026-12-01 06:00:00', new DateTimeZone('UTC')); // Tuesday
        $slots->saveSlots($testChannelId, [
            ['day_of_week' => 2, 'time_local' => '09:00'], // Tuesday 09:00 UTC
            ['day_of_week' => 4, 'time_local' => '09:00'], // Thursday 09:00 UTC
        ]);

        $first = $slots->findNextAvailableSlot($testChannelId, 'UTC', $nowUtc);
        assertSame('2026-12-01 09:00:00', $first);

        // Book the Tuesday slot
        $postRepo->create([
            'workspace_id' => $testWorkspaceId,
            'title' => 'Booked Slot',
            'base_caption' => 'Occupying Tuesday slot',
            'hashtags' => '',
            'scheduled_at' => $first,
            'status' => 'scheduled',
            'channel_ids' => [$testChannelId],
        ]);

        $second = $slots->findNextAvailableSlot($testChannelId, 'UTC', $nowUtc);
        assertSame('2026-12-03 09:00:00', $second, 'Should skip booked Tuesday and pick Thursday');
    });

    test('ApiTokenRepository authenticates Bearer token and WebhookDispatcher signs payloads', function () use ($pdo, $testWorkspaceId, $userRepo): void {
        $tokUserEmail = 'tok_' . bin2hex(random_bytes(4)) . '@example.com';
        $tokUserId = $userRepo->create('Token Owner', $tokUserEmail, 'StrongPass123!', 'creator');
        try {
            $tokenRepo = new ApiTokenRepository($pdo);
            $created = $tokenRepo->create($testWorkspaceId, $tokUserId, 'CI Agent');
            assertTrue(str_starts_with($created['token'], 'smp_'));

            $authUser = Auth::authenticateBearer($pdo, 'Bearer ' . $created['token']);
            assertTrue($authUser !== null, 'Bearer auth should return active user');
            assertSame('bearer', $authUser['auth_mode']);
            assertSame($testWorkspaceId, $authUser['token_workspace_id']);

            $dispatched = [];
            $mockHttp = new HttpClient(static function (string $method, string $url, array $payload, array $headers) use (&$dispatched): array {
                $dispatched[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
                return ['ok' => true];
            });

            $dispatcher = new WebhookDispatcher($pdo, $mockHttp);
            $hookId = $dispatcher->create($testWorkspaceId, 'https://example.com/hook', 'post.published', 'sec_123');
            $sent = $dispatcher->dispatch($testWorkspaceId, 'post.published', ['post_id' => 42]);
            assertSame(1, $sent);
            assertSame('https://example.com/hook', $dispatched[0]['url']);
            assertTrue(str_starts_with($dispatched[0]['headers'][1] ?? '', 'X-Webhook-Signature: sha256='));

            $dispatcher->delete($hookId, $testWorkspaceId);
            $tokenRepo->revoke($created['id'], $testWorkspaceId);
            assertSame(null, Auth::authenticateBearer($pdo, 'Bearer ' . $created['token']));
        } finally {
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $tokUserId]);
        }
    });

    test('Low-friction publishers (Bluesky, Mastodon, Discord, Telegram) publish via mocked HttpClient', function (): void {
        $calls = [];
        $http = new HttpClient(static function (string $method, string $url, array $payload) use (&$calls): array {
            $calls[] = [$method, $url, $payload];
            if (str_contains($url, 'createSession')) {
                return ['accessJwt' => 'jwt_1', 'did' => 'did:plc:abc'];
            }
            if (str_contains($url, 'createRecord')) {
                return ['uri' => 'at://did:plc:abc/app.bsky.feed.post/1'];
            }
            if (str_contains($url, '/api/v1/statuses')) {
                return ['id' => 'masto_99'];
            }
            if (str_contains($url, 'discord.com/api/webhooks')) {
                return ['id' => 'disc_77'];
            }
            if (str_contains($url, 'api.telegram.org')) {
                return ['ok' => true, 'result' => ['message_id' => 555]];
            }
            return [];
        });

        $bsky = new BlueskyPublisher($http);
        assertSame('at://did:plc:abc/app.bsky.feed.post/1', $bsky->publish(['external_account_id' => 'acme.bsky.social', 'base_caption' => 'Hello Bsky'], [], 'app_pw'));

        $masto = new MastodonPublisher($http);
        assertSame('masto_99', $masto->publish(['external_account_id' => 'https://mastodon.social', 'base_caption' => 'Hello Masto'], [], 'masto_tok'));

        $disc = new DiscordWebhookPublisher($http);
        assertSame('disc_77', $disc->publish(['base_caption' => 'Hello Discord'], ['https://cdn.example.com/a.jpg'], 'https://discord.com/api/webhooks/1/abc'));

        $tg = new TelegramPublisher($http);
        assertSame('555', $tg->publish(['external_account_id' => '@mychan', 'base_caption' => 'Hello TG'], [], 'bot_123'));
        assertSame(5, count($calls));
    });

    test('WorkspaceRepository creates, updates, validates, and deletes brands', function () use ($pdo): void {
        $repo = new \App\WorkspaceRepository($pdo);
        $newId = $repo->create('  Acme Brand  ', 'America/New_York');
        assertTrue($newId > 0);

        $all = $repo->listWorkspaces();
        $found = array_values(array_filter($all, static fn (array $w): bool => (int) $w['id'] === $newId));
        assertSame(1, count($found));
        assertSame('Acme Brand', $found[0]['name']);
        assertSame('America/New_York', $found[0]['timezone']);

        $repo->update($newId, 'Acme Brand Renamed', 'Europe/London');
        $updated = array_values(array_filter($repo->listWorkspaces(), static fn (array $w): bool => (int) $w['id'] === $newId));
        assertSame('Acme Brand Renamed', $updated[0]['name']);
        assertSame('Europe/London', $updated[0]['timezone']);

        $badTzThrown = false;
        try {
            $repo->create('Bad TZ', 'Mars/Olympus');
        } catch (InvalidArgumentException) {
            $badTzThrown = true;
        }
        assertTrue($badTzThrown);

        $badNameThrown = false;
        try {
            $repo->update($newId, '   ', 'UTC');
        } catch (InvalidArgumentException) {
            $badNameThrown = true;
        }
        assertTrue($badNameThrown);

        $repo->delete($newId);
        $afterDelete = array_values(array_filter($repo->listWorkspaces(), static fn (array $w): bool => (int) $w['id'] === $newId));
        assertSame(0, count($afterDelete));
    });

    test('PostRepository::countDueTargets counts due targets and clears after SchedulerService::runOnce', function () use ($pdo, $testWorkspaceId, $testChannelId, $createdUserId): void {
        $posts = new PostRepository($pdo);
        $beforeWs = $posts->countDueTargets($testWorkspaceId);
        $postId = $posts->create([
            'workspace_id' => $testWorkspaceId,
            'author_id' => $createdUserId,
            'title' => 'Due Queue Count Test',
            'base_caption' => 'Testing countDueTargets',
            'status' => 'scheduled',
            'scheduled_at' => gmdate('Y-m-d H:i:s', time() - 60),
            'channel_ids' => [$testChannelId],
        ]);
        assertSame($beforeWs + 1, $posts->countDueTargets($testWorkspaceId));
        assertTrue($posts->countDueTargets() >= 1);

        $scheduler = new SchedulerService($posts);
        $summary = $scheduler->runOnce(10);
        assertTrue($summary['published'] >= 1);
        assertSame(0, $posts->countDueTargets($testWorkspaceId));

        $posts->delete($postId);
    });

    test('PostRepository supports custom_caption, partial status, update idempotency, and retryFailedTargets', function () use ($pdo, $testWorkspaceId, $testChannelId, $createdUserId): void {
        $xChannelStmt = $pdo->prepare(
            "INSERT INTO channel_connections (workspace_id, platform, account_name, account_handle, status)
             VALUES (:ws, 'x', 'Test X', '@test_x', 'connected')"
        );
        $xChannelStmt->execute(['ws' => $testWorkspaceId]);
        $xChannelId = (int) $pdo->lastInsertId();

        $posts = new PostRepository($pdo);
        $postId = $posts->create([
            'workspace_id' => $testWorkspaceId,
            'author_id' => $createdUserId,
            'title' => 'Multi-channel Partial Test',
            'base_caption' => 'Long shared caption for Instagram',
            'custom_captions' => [$xChannelId => 'Short X version'],
            'status' => 'scheduled',
            'scheduled_at' => gmdate('Y-m-d H:i:s', time() + 3600),
            'channel_ids' => [$testChannelId, $xChannelId],
        ]);

        $loaded = $posts->findById($postId, $testWorkspaceId);
        assertTrue($loaded !== null);
        assertSame(2, count($loaded['targets']));
        $t1 = $loaded['targets'][0];
        $t2 = $loaded['targets'][1];
        assertSame('Short X version', $t2['custom_caption']);

        // Mark first target published, second target failed -> parent status becomes 'partial'
        $posts->markTargetPublished((int) $t1['id'], $postId, 'ext_ig_123');
        $posts->markTargetFailed((int) $t2['id'], 'Rate limited by X');

        $afterFail = $posts->findById($postId, $testWorkspaceId);
        assertSame('partial', $afterFail['status']);

        // Updating post must preserve published target and update non-published target
        $posts->update($postId, $testWorkspaceId, [
            'base_caption' => 'Updated IG caption',
            'custom_captions' => [$xChannelId => 'Updated X version'],
            'channel_ids' => [$testChannelId, $xChannelId],
            'status' => 'scheduled',
            'scheduled_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $afterUpdate = $posts->findById($postId, $testWorkspaceId);
        assertSame('published', $afterUpdate['targets'][0]['publish_status']);
        assertSame('Updated X version', $afterUpdate['targets'][1]['custom_caption']);

        // Retry failed targets only requeues failed target, never published target
        $retried = $posts->retryFailedTargets($postId, $testWorkspaceId);
        assertSame(1, $retried);
        $afterRetry = $posts->findById($postId, $testWorkspaceId);
        assertSame('published', $afterRetry['targets'][0]['publish_status']);
        assertSame('queued', $afterRetry['targets'][1]['publish_status']);
        assertSame('scheduled', $afterRetry['status']);

        $posts->delete($postId);
    });

    test('LabelRepository upserts, lists, and deletes workspace labels', function () use ($pdo, $testWorkspaceId): void {
        $labels = new App\LabelRepository($pdo);
        $id1 = $labels->upsert($testWorkspaceId, 'Launch', '#ef4444');
        $id2 = $labels->upsert($testWorkspaceId, 'Launch', '#10b981');
        assertSame($id1, $id2);

        $list = $labels->listByWorkspace($testWorkspaceId);
        $found = array_values(array_filter($list, static fn (array $l): bool => (int) $l['id'] === $id1));
        assertSame(1, count($found));
        assertSame('#10b981', $found[0]['color']);

        $labels->delete($id1, $testWorkspaceId);
        $after = array_values(array_filter($labels->listByWorkspace($testWorkspaceId), static fn (array $l): bool => (int) $l['id'] === $id1));
        assertSame(0, count($after));
    });

    test('PlatformRules validates character limits, custom_caption overrides, and media rules', function (): void {
        $channels = [
            ['id' => 1, 'platform' => 'x'],
            ['id' => 2, 'platform' => 'instagram'],
        ];
        $longCaption = str_repeat('a', 300);

        // Fails X 280-char limit when no override is given
        $errors = App\PlatformRules::validatePost($channels, $longCaption, [], []);
        assertTrue(count($errors) === 1);

        // Passes when X has a short custom_caption override
        $okErrors = App\PlatformRules::validatePost($channels, $longCaption, [1 => 'Short tweet'], []);
        assertSame(0, count($okErrors));

        // Fails when video is attached for X
        $vidErrors = App\PlatformRules::validatePost($channels, 'Hi', [1 => 'Hi'], [['media_type' => 'video']]);
        assertTrue(count($vidErrors) === 1);
    });

    test('XPublisher and TikTokPublisher publish via mocked HttpClient', function (): void {
        $calls = [];
        $mock = new App\Publishers\HttpClient(static function (string $method, string $url, array $headers, ?array $body) use (&$calls): array {
            $calls[] = $url;
            if (str_contains($url, 'api.x.com/2/tweets')) {
                return ['data' => ['id' => 'tweet_999']];
            }
            if (str_contains($url, 'open.tiktokapis.com/v2/post/publish/video/init/')) {
                return ['data' => ['publish_id' => 'tt_pub_1']];
            }
            if (str_contains($url, 'open.tiktokapis.com/v2/post/publish/status/fetch/')) {
                return ['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => ['tt_post_777']]];
            }
            return [];
        });

        $xPub = new App\Publishers\XPublisher($mock);
        $tweetId = $xPub->publish(['base_caption' => 'Hello X', 'custom_caption' => 'Custom X'], [], 'x_token');
        assertSame('tweet_999', $tweetId);

        $ttPub = new App\Publishers\TikTokPublisher($mock, 2, 0);
        $ttId = $ttPub->publish(['base_caption' => 'Hello TikTok'], ['https://example.com/clip.mp4'], 'tt_token');
        assertSame('tt_post_777', $ttId);
        assertSame(3, count($calls));
    });
} finally {
    // Cleanup test workspace & test user
    $pdo->prepare('DELETE FROM workspaces WHERE id = :id')->execute(['id' => $testWorkspaceId]);
    if ($createdUserId !== null) {
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $createdUserId]);
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
