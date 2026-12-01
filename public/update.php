<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Migrator;
use App\ReleaseChecker;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$currentUser = Auth::requireAuthPage($pdo);

if ($currentUser['role'] !== 'admin') {
    http_response_code(403);
    echo 'Forbidden: Admin access required.';
    exit;
}

$rootDir = dirname(__DIR__);
$checker = new ReleaseChecker($config['app']['version'], $config['app']['github_repo']);
$message = '';
$error = '';
$forceRefresh = isset($_GET['check']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfProvided = $_POST['csrf_token'] ?? '';
    if (!Auth::verifyCsrf(is_string($csrfProvided) ? $csrfProvided : null)) {
        $error = 'Invalid security token.';
    } else {
        try {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'apply_release') {
                $release = $checker->check(true);
                if (!empty($release['zipball_url'])) {
                    $checker->applyZipRelease($release['zipball_url'], $rootDir);
                }
                $applied = Migrator::runPending($pdo, $rootDir . '/sql');
                $message = 'Update applied. Migrations executed: ' . (count($applied) > 0 ? implode(', ', $applied) : 'none pending.');
                $forceRefresh = true;
            } elseif ($action === 'run_migrations') {
                $applied = Migrator::runPending($pdo, $rootDir . '/sql');
                $message = count($applied) > 0
                    ? 'Applied migrations: ' . implode(', ', $applied)
                    : 'Database schema is already up to date.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$release = $checker->check($forceRefresh);
$pendingMigrations = array_map('basename', Migrator::getPending($pdo, $rootDir . '/sql'));
$csrf = Auth::csrfToken();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Updates &amp; Migrations — Social Media Planner</title>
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
<body>
    <header class="topbar">
        <div class="topbar__brand">
            <strong>Updates &amp; Migrations</strong>
            <a href="index.php" class="btn btn--ghost">&larr; Back to Planner</a>
        </div>
        <div class="topbar__actions">
            <a href="https://home.qwiki.wiki/planner/" target="_blank" rel="noopener noreferrer" class="btn btn--ghost" title="Open User Manual">Manual</a>
            <span class="badge">v<?= htmlspecialchars($config['app']['version'], ENT_QUOTES, 'UTF-8') ?></span>
            <button type="button" id="theme-toggle-btn" class="btn btn--ghost theme-toggle" aria-label="Toggle color theme" title="Toggle color theme">
                <span class="theme-toggle__to-dark" aria-hidden="true">🌙</span>
                <span class="theme-toggle__to-light" aria-hidden="true">☀️</span>
            </button>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="btn btn--ghost">Sign Out</button>
            </form>
        </div>
    </header>

    <main class="main-stage" style="max-width:760px;margin:0 auto;">
        <section class="panel" style="display:flex;flex-direction:column;gap:1rem;">
            <div class="preview-header-row">
                <h2>Release Status</h2>
                <a href="update.php?check=1" class="btn btn--ghost">Check Now</a>
            </div>

            <?php if ($message !== ''): ?>
                <p class="alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <p style="margin:0;">
                <strong>Installed Version:</strong> v<?= htmlspecialchars($release['current_version'], ENT_QUOTES, 'UTF-8') ?><br>
                <strong>GitHub Repository:</strong> <?= $config['app']['github_repo'] !== '' ? htmlspecialchars($config['app']['github_repo'], ENT_QUOTES, 'UTF-8') : '<em>Not configured (set GITHUB_REPO in .env)</em>' ?><br>
                <strong>Latest Release:</strong> v<?= htmlspecialchars($release['latest_version'], ENT_QUOTES, 'UTF-8') ?>
                <?php if ($release['update_available']): ?>
                    <span class="badge badge--danger">Update Available</span>
                <?php endif; ?>
            </p>

            <?php if (!empty($release['error'])): ?>
                <p class="sidebar__hint">Release check notice: <?= htmlspecialchars($release['error'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($release['update_available'] && !empty($release['release_notes'])): ?>
                <div class="preview-card">
                    <strong>Release Notes (v<?= htmlspecialchars($release['latest_version'], ENT_QUOTES, 'UTF-8') ?>)</strong>
                    <p class="preview-card__caption"><?= htmlspecialchars($release['release_notes'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>

            <div>
                <strong>Pending SQL Migrations:</strong>
                <?= $pendingMigrations === [] ? 'None' : htmlspecialchars(implode(', ', $pendingMigrations), ENT_QUOTES, 'UTF-8') ?>
            </div>

            <div class="dialog-actions" style="justify-content:flex-start;">
                <?php if ($release['update_available'] && !empty($release['zipball_url'])): ?>
                    <form method="post" action="update.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="apply_release">
                        <button type="submit" class="btn btn--primary">Download v<?= htmlspecialchars($release['latest_version'], ENT_QUOTES, 'UTF-8') ?> &amp; Run Migrations</button>
                    </form>
                <?php endif; ?>

                <form method="post" action="update.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="run_migrations">
                    <button type="submit" class="btn btn--ghost">Run Pending SQL Migrations</button>
                </form>
            </div>
        </section>
    </main>
    <script type="module" src="assets/js/theme.js"></script>
</body>
</html>
