<?php
declare(strict_types=1);

/**
 * Zero-dependency integration test suite for Social Media Planner.
 * Usage: php tests/run.php
 */

use App\Database;
use App\PostRepository;
use App\SchedulerService;
use App\UserRepository;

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
} finally {
    // Cleanup test workspace & test user
    $pdo->prepare('DELETE FROM workspaces WHERE id = :id')->execute(['id' => $testWorkspaceId]);
    if ($createdUserId !== null) {
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $createdUserId]);
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
