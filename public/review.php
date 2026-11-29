<?php
declare(strict_types=1);

use App\ApprovalRepository;
use App\Auth;
use App\Database;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$approvalRepo = new ApprovalRepository($pdo);

$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
$post = $approvalRepo->findPostByToken($token);

if ($post === null) {
    http_response_code(404);
    ?><!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Review Link Invalid — Social Media Planner</title>
        <meta name="color-scheme" content="light dark">
        <script>
            try {
                const s = localStorage.getItem('color-scheme');
                if (s === 'light' || s === 'dark') {
                    document.querySelector('meta[name="color-scheme"]').content = s;
                }
            } catch (e) {}
        </script>
        <link rel="stylesheet" href="assets/css/app.css">
    </head>
    <body class="auth-page">
        <main class="auth-card">
            <h1>Review Link Not Found</h1>
            <p class="sidebar__hint">This approval link is invalid or the post has been removed.</p>
        </main>
        <script type="module" src="assets/js/theme.js"></script>
    </body>
    </html>
    <?php
    exit;
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfProvided = $_POST['csrf_token'] ?? '';
    if (!Auth::verifyCsrf(is_string($csrfProvided) ? $csrfProvided : null)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        try {
            $decision = (string) ($_POST['decision'] ?? '');
            $reviewer = (string) ($_POST['reviewer_name'] ?? '');
            $comment = isset($_POST['comment']) ? (string) $_POST['comment'] : null;
            $approvalRepo->recordDecision((int) $post['id'], $reviewer, $decision, $comment);
            $post = $approvalRepo->findPostByToken($token);
            $message = $decision === 'approved'
                ? 'Thank you! This post has been approved.'
                : 'Feedback recorded. This post has been returned to drafts.';
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$csrf = Auth::csrfToken();
$scheduledDisplay = 'Unscheduled (Draft)';
if (!empty($post['scheduled_at'])) {
    $dt = new DateTimeImmutable($post['scheduled_at'], new DateTimeZone('UTC'));
    $local = $dt->setTimezone(new DateTimeZone($post['timezone'] ?: 'UTC'));
    $scheduledDisplay = $local->format('D, M j, Y · H:i') . ' (' . $post['timezone'] . ')';
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Post Review — <?= htmlspecialchars($post['workspace_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="color-scheme" content="light dark">
    <script>
        try {
            const s = localStorage.getItem('color-scheme');
            if (s === 'light' || s === 'dark') {
                document.querySelector('meta[name="color-scheme"]').content = s;
            }
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-page">
    <main class="auth-card review-card">
        <div class="preview-card__header">
            <strong><?= htmlspecialchars($post['workspace_name'], ENT_QUOTES, 'UTF-8') ?></strong>
            <span class="badge"><?= htmlspecialchars($post['status'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>

        <h1>Content Review</h1>
        <p class="sidebar__hint">Scheduled: <?= htmlspecialchars($scheduledDisplay, ENT_QUOTES, 'UTF-8') ?></p>

        <?php if ($message !== ''): ?>
            <p class="alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="preview-card">
            <div class="preview-card__header">
                <span>
                    <?php
                    $labels = array_map(
                        static fn(array $t): string => $t['platform'] . ' (' . ($t['account_handle'] ?: $t['format_type']) . ')',
                        $post['targets']
                    );
                    echo htmlspecialchars($labels ? implode(', ', $labels) : 'No channels', ENT_QUOTES, 'UTF-8');
                    ?>
                </span>
            </div>

            <?php if (!empty($post['media'])): ?>
                <div class="media-strip" style="margin-bottom:0.75rem;">
                    <?php foreach ($post['media'] as $asset): ?>
                        <img src="<?= htmlspecialchars($asset['file_path'], ENT_QUOTES, 'UTF-8') ?>"
                             alt="<?= htmlspecialchars($asset['alt_text'] ?? 'Post media', ENT_QUOTES, 'UTF-8') ?>"
                             style="max-height:180px;border-radius:6px;">
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <p class="preview-card__caption"><?= htmlspecialchars($post['base_caption'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php if (!empty($post['hashtags'])): ?>
                <p class="preview-card__hashtags"><?= htmlspecialchars($post['hashtags'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>

        <form method="post" action="review.php?token=<?= urlencode($token) ?>" class="composer-fields">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">

            <label class="field">
                <span>Your Name</span>
                <input type="text" name="reviewer_name" required placeholder="e.g. Sarah (Client)">
            </label>

            <label class="field">
                <span>Feedback / Revision Notes (optional)</span>
                <textarea name="comment" rows="3" placeholder="Looks great, or suggest changes..."></textarea>
            </label>

            <div class="dialog-actions">
                <button type="submit" name="decision" value="rejected" class="btn btn--danger">Request Changes</button>
                <button type="submit" name="decision" value="approved" class="btn btn--primary">Approve Post</button>
            </div>
        </form>

        <?php if (!empty($post['events'])): ?>
            <section>
                <h2 style="font-size:0.95rem;margin:0.5rem 0;">Approval History</h2>
                <ul class="approval-history">
                    <?php foreach ($post['events'] as $ev): ?>
                        <li>
                            <strong><?= htmlspecialchars($ev['reviewer_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                            — <?= htmlspecialchars($ev['decision'], ENT_QUOTES, 'UTF-8') ?>
                            (<?= htmlspecialchars($ev['created_at'], ENT_QUOTES, 'UTF-8') ?>)
                            <?php if (!empty($ev['comment'])): ?>
                                <div class="sidebar__hint"><?= htmlspecialchars($ev['comment'], ENT_QUOTES, 'UTF-8') ?></div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </main>
    <script type="module" src="assets/js/theme.js"></script>
</body>
</html>
