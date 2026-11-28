<?php
declare(strict_types=1);

use App\Auth;

require dirname(__DIR__) . '/src/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (Auth::verifyCsrf(is_string($token) ? $token : null)) {
        Auth::logout();
    }
}

header('Location: login.php');
exit;
