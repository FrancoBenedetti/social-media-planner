<?php
declare(strict_types=1);

use App\Auth;
use App\Migrator;
use App\UserRepository;

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Env.php';
require_once $rootDir . '/src/Auth.php';
require_once $rootDir . '/src/Migrator.php';
require_once $rootDir . '/src/UserRepository.php';

$envPath = $rootDir . '/.env';
\App\Env::load($envPath);

// Lock down installer once .env exists and at least one user is registered
if (is_file($envPath)) {
    try {
        $config = require $rootDir . '/src/bootstrap.php';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['db']['host'],
            $config['db']['port'],
            $config['db']['name']
        );
        $pdoCheck = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $hasUsers = (int) $pdoCheck->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
        if ($hasUsers) {
            header('Location: login.php');
            exit;
        }
    } catch (Throwable) {
        // Allow installer to repair incomplete DB/env setup
    }
}

$error = '';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$scriptDir = preg_replace('#/public$#', '', rtrim($scriptDir, '/'));
$defaultUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost:8000') . $scriptDir;

$prefill = [
    'db_host' => \App\Env::get('DB_HOST', '127.0.0.1'),
    'db_port' => \App\Env::get('DB_PORT', '3306'),
    'db_name' => \App\Env::get('DB_NAME', ''),
    'db_user' => \App\Env::get('DB_USER', ''),
    'app_url' => \App\Env::get('APP_URL', $defaultUrl),
    'timezone' => \App\Env::get('APP_TIMEZONE', 'Africa/Johannesburg'),
    'github_repo' => \App\Env::get('GITHUB_REPO', ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfProvided = $_POST['csrf_token'] ?? '';
    if (!Auth::verifyCsrf(is_string($csrfProvided) ? $csrfProvided : null)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $dbHost = trim((string) ($_POST['db_host'] ?? '127.0.0.1'));
        $dbPort = (int) ($_POST['db_port'] ?? 3306);
        $dbName = trim((string) ($_POST['db_name'] ?? ''));
        $dbUser = trim((string) ($_POST['db_user'] ?? ''));
        $dbPass = (string) ($_POST['db_pass'] ?? '');
        $appUrl = rtrim(trim((string) ($_POST['app_url'] ?? $defaultUrl)), '/');
        $timezone = trim((string) ($_POST['timezone'] ?? 'Africa/Johannesburg'));
        $githubRepo = trim((string) ($_POST['github_repo'] ?? ''));

        $adminName = trim((string) ($_POST['admin_name'] ?? ''));
        $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');

        try {
            if ($dbName === '' || $dbUser === '') {
                throw new InvalidArgumentException('Database name and user are required.');
            }
            if ($adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($adminPass) < 8) {
                throw new InvalidArgumentException('Valid admin name, email, and password (min 8 chars) are required.');
            }

            // 1. Test MariaDB connection
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            // 2. Write .env
            $appKey = bin2hex(random_bytes(32));
            $cronSecret = bin2hex(random_bytes(24));
            $envContent = implode("\n", [
                'APP_ENV=production',
                "APP_URL={$appUrl}",
                "APP_TIMEZONE={$timezone}",
                "GITHUB_REPO={$githubRepo}",
                '',
                "DB_HOST={$dbHost}",
                "DB_PORT={$dbPort}",
                "DB_NAME={$dbName}",
                "DB_USER={$dbUser}",
                "DB_PASS=\"{$dbPass}\"",
                '',
                "APP_KEY={$appKey}",
                "CRON_SECRET={$cronSecret}",
                '',
                'AI_API_URL=https://api.openai.com/v1/chat/completions',
                'AI_API_KEY=',
                'AI_MODEL=gpt-4o-mini',
                '',
            ]);
            if (file_put_contents($envPath, $envContent) === false) {
                throw new RuntimeException('Failed to write .env file. Check directory write permissions.');
            }

            // 3. Run all SQL migrations
            Migrator::runPending($pdo, $rootDir . '/sql');

            // 4. Create initial Admin user if none exists
            $userRepo = new UserRepository($pdo);
            if ($userRepo->countUsers() === 0) {
                $userRepo->create($adminName, $adminEmail, $adminPass, 'admin');
            }

            Auth::attemptLogin($pdo, $adminEmail, $adminPass);
            header('Location: index.php');
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$csrf = Auth::csrfToken();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Install — Social Media Planner</title>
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
        <h1>Social Media Planner — Installer</h1>
        <p class="sidebar__hint">Configure MariaDB, initialize the schema, and create your administrator account.</p>

        <?php if ($error !== ''): ?>
            <p class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form method="post" action="install.php" class="composer-fields">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

            <div class="field-row">
                <label class="field">
                    <span>MariaDB Host</span>
                    <input type="text" name="db_host" value="<?= htmlspecialchars($prefill['db_host'], ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
                <label class="field">
                    <span>Port</span>
                    <input type="number" name="db_port" value="<?= htmlspecialchars($prefill['db_port'], ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
            </div>

            <div class="field-row">
                <label class="field">
                    <span>Database Name</span>
                    <input type="text" name="db_name" value="<?= htmlspecialchars($prefill['db_name'], ENT_QUOTES, 'UTF-8') ?>" placeholder="social_planner" required>
                </label>
                <label class="field">
                    <span>Database User</span>
                    <input type="text" name="db_user" value="<?= htmlspecialchars($prefill['db_user'], ENT_QUOTES, 'UTF-8') ?>" placeholder="planner_user" autocomplete="off" required>
                </label>
            </div>

            <label class="field">
                <span>Database Password</span>
                <input type="password" name="db_pass" autocomplete="new-password">
            </label>

            <div class="field-row">
                <label class="field">
                    <span>App URL</span>
                    <input type="url" name="app_url" value="<?= htmlspecialchars($prefill['app_url'], ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
                <label class="field">
                    <span>Default Timezone</span>
                    <input type="text" name="timezone" value="<?= htmlspecialchars($prefill['timezone'], ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
            </div>

            <label class="field">
                <span>GitHub Repo for Update Checks (optional, e.g. owner/repo)</span>
                <input type="text" name="github_repo" value="<?= htmlspecialchars($prefill['github_repo'], ENT_QUOTES, 'UTF-8') ?>" placeholder="your-org/social-media-planner">
            </label>

            <hr style="border:none;border-top:1px solid var(--border);margin:0.25rem 0;">

            <label class="field">
                <span>Admin Full Name</span>
                <input type="text" name="admin_name" required>
            </label>

            <div class="field-row">
                <label class="field">
                    <span>Admin Email</span>
                    <input type="email" name="admin_email" required>
                </label>
                <label class="field">
                    <span>Admin Password (min 8 chars)</span>
                    <input type="password" name="admin_pass" minlength="8" required>
                </label>
            </div>

            <button type="submit" class="btn btn--primary">Install &amp; Initialize Database</button>
        </form>
    </main>
    <script type="module" src="assets/js/theme.js"></script>
</body>
</html>
