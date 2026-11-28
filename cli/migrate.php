<?php
declare(strict_types=1);

use App\Database;
use App\Migrator;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);

$applied = Migrator::runPending($pdo, dirname(__DIR__) . '/sql');
if ($applied === []) {
    echo "No pending migrations.\n";
} else {
    foreach ($applied as $name) {
        echo "Applied: {$name}\n";
    }
}

echo "Migrations complete.\n";
