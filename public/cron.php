<?php
declare(strict_types=1);

use App\Database;
use App\PostRepository;
use App\SchedulerService;

/**
 * Token-protected HTTP cron endpoint for shared hosting (e.g., Xneelo Volume Plan)
 * where CLI cron intervals may be coarse.
 */
$config = require dirname(__DIR__) . '/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

$expected = $config['app']['cron_secret'] ?? '';
$provided = $_GET['token'] ?? ($_SERVER['HTTP_X_CRON_TOKEN'] ?? '');

if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$pdo = Database::connect($config['db']);
$scheduler = new SchedulerService(
    new PostRepository($pdo),
    $config['app']['key'],
    $config['app']['url'],
    $pdo
);
$summary = $scheduler->runOnce(10);

echo json_encode(['ok' => true, 'summary' => $summary]);
