<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\UserRepository;

$rootDir = dirname(__DIR__);
if (!is_file($rootDir . '/.env')) {
    header('Location: install.php');
    exit;
}

$config = require $rootDir . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);

try {
    $userRepo = new UserRepository($pdo);
    $userCount = $userRepo->countUsers();
} catch (PDOException) {
    // Database connected, but schema is not initialized yet
    header('Location: install.php');
    exit;
}

if (Auth::user($pdo) !== null) {
    header('Location: index.php');
    exit;
}

$isFirstRun = $userCount === 0;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!Auth::verifyCsrf(is_string($token) ? $token : null)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($isFirstRun) {
        try {
            $name = (string) ($_POST['name'] ?? '');
            $email = (string) ($_POST['email'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $userRepo->create($name, $email, $password, 'admin');
            Auth::attemptLogin($pdo, $email, $password);
            $_SESSION['last_auto_queue_at'] = 0;
            header('Location: index.php');
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } else {
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        if (Auth::attemptLogin($pdo, $email, $password)) {
            $_SESSION['last_auto_queue_at'] = 0;
            header('Location: index.php');
            exit;
        }
        $error = 'Invalid email or password.';
    }
}

$csrf = Auth::csrfToken();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isFirstRun ? 'Initial Admin Setup' : 'Sign In' ?> — Social Media Planner</title>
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
        <h1><?= $isFirstRun ? 'Create Admin Account' : 'Sign In' ?></h1>
        <p class="sidebar__hint">
            <?= $isFirstRun
                ? 'No users exist yet. Create the initial administrator account to lock down the planner.'
                : 'Sign in to access your Social Media Planner workspace.' ?>
        </p>

        <?php if ($error !== ''): ?>
            <p class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form method="post" action="login.php" class="composer-fields">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

            <?php if ($isFirstRun): ?>
                <label class="field">
                    <span>Full Name</span>
                    <input type="text" name="name" required autocomplete="name" autofocus>
                </label>
            <?php endif; ?>

            <label class="field">
                <span>Email Address</span>
                <input type="email" name="email" required autocomplete="email" <?= $isFirstRun ? '' : 'autofocus' ?>>
            </label>

            <label class="field">
                <span>Password <?= $isFirstRun ? '(min 8 characters)' : '' ?></span>
                <input type="password" name="password" required minlength="8"
                       autocomplete="<?= $isFirstRun ? 'new-password' : 'current-password' ?>">
            </label>

            <button type="submit" class="btn btn--primary">
                <?= $isFirstRun ? 'Create Admin & Sign In' : 'Sign In' ?>
            </button>
        </form>
    </main>
    <script type="module" src="assets/js/theme.js"></script>
</body>
</html>
