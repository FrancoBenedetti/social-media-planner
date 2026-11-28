<?php
declare(strict_types=1);

use App\Database;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);

$sqlDir = dirname(__DIR__) . '/sql';
$files = glob($sqlDir . '/*.sql') ?: [];
sort($files);

foreach ($files as $file) {
    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "Failed to read {$file}\n");
        exit(1);
    }
    $pdo->exec($sql);
    echo "Applied: " . basename($file) . "\n";
}

echo "Migrations complete.\n";
