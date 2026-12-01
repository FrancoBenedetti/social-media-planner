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
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <title>User Management — Social Media Planner</title>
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
            <strong>User Management</strong>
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
            <h2>Add User</h2>
            <form id="create-user-form" class="composer-fields">
                <label class="field">
                    <span>Full Name</span>
                    <input type="text" name="name" required>
                </label>
                <label class="field">
                    <span>Email Address</span>
                    <input type="email" name="email" required>
                </label>
                <label class="field">
                    <span>Role</span>
                    <select name="role">
                        <option value="creator">Creator (draft &amp; submit)</option>
                        <option value="editor">Editor (schedule &amp; approve)</option>
                        <option value="viewer">Viewer (read-only)</option>
                        <option value="admin">Admin (full access)</option>
                    </select>
                </label>
                <label class="field">
                    <span>Initial Password (min 8 chars)</span>
                    <input type="password" name="password" required minlength="8">
                </label>
                <button type="submit" class="btn btn--primary">Create User</button>
            </form>
            <p id="user-feedback" class="sidebar__hint" role="status"></p>
        </section>

        <section class="panel">
            <h2>Team Accounts</h2>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Last Login (UTC)</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="users-tbody"></tbody>
                </table>
            </div>
        </section>
    </main>

    <script type="module" src="assets/js/theme.js"></script>
    <script type="module" src="assets/js/users.js"></script>
</body>
</html>
