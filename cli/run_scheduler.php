<?php
declare(strict_types=1);

use App\Database;
use App\MetricsSyncService;
use App\PostRepository;
use App\SchedulerService;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);

$scheduler = new SchedulerService(
    new PostRepository($pdo),
    $config['app']['key'],
    $config['app']['url'],
    $pdo
);
$summary = $scheduler->runOnce(20);
$metricsSummary = null;
if (($config['app']['key'] ?? '') !== '') {
    $metricsSummary = (new MetricsSyncService($pdo, $config['app']['key']))->syncAll();
}

echo json_encode(['scheduler' => $summary, 'metrics' => $metricsSummary], JSON_THROW_ON_ERROR) . "\n";
