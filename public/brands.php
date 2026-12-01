<?php
declare(strict_types=1);

use App\Auth;
use App\Database;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$currentUser = Auth::requireAuthPage($pdo);

if ($currentUser['role'] !== 'admin') {
    http_response_code(403);
    echo 'Forbidden: Admin access required.';
    exit;
}

$csrf = Auth::csrfToken();
$timezones = DateTimeZone::listIdentifiers();
$defaultTz = 'Africa/Johannesburg';
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <title>Brand &amp; Workspace Management — Social Media Planner</title>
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
            <strong>Brand &amp; Workspace Management</strong>
            <a href="index.php" class="btn btn--ghost">&larr; Back to Planner</a>
        </div>
        <div class="topbar__actions">
            <a href="https://home.qwiki.wiki/planner/" target="_blank" rel="noopener noreferrer" class="btn btn--ghost" title="Open User Manual">Manual</a>
            <span class="badge"><?= htmlspecialchars($currentUser['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($currentUser['role'], ENT_QUOTES, 'UTF-8') ?>)</span>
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

    <main class="main-stage users-layout">
        <section class="panel">
            <h2>Add Brand</h2>
            <form id="create-brand-form" class="composer-fields">
                <label class="field">
                    <span>Brand Name</span>
                    <input type="text" name="name" maxlength="120" required placeholder="e.g. Acme Coffee">
                </label>
                <label class="field">
                    <span>Timezone</span>
                    <select name="timezone" required>
                        <?php foreach ($timezones as $tz): ?>
                            <option value="<?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>"<?= $tz === $defaultTz ? ' selected' : '' ?>>
                                <?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="btn btn--primary">Create Brand</button>
            </form>
            <p id="brand-feedback" class="sidebar__hint" role="status"></p>
        </section>

        <section class="panel">
            <h2>Brands &amp; Workspaces</h2>
            <p class="sidebar__hint">Each brand has its own isolated calendar, social channels, media library, and publishing timezone.</p>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Brand Name</th>
                            <th>Timezone</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="brands-tbody"></tbody>
                </table>
            </div>
        </section>
    </main>

    <script type="application/json" id="timezones-data"><?= json_encode($timezones, JSON_THROW_ON_ERROR) ?></script>
    <script type="module" src="assets/js/theme.js"></script>
    <script type="module" src="assets/js/brands.js"></script>
</body>
</html>
