<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

/**
 * Idempotent SQL migration runner backed by the schema_migrations table.
 */
final class Migrator
{
    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                filename VARCHAR(190) PRIMARY KEY,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public static function getPending(PDO $pdo, string $sqlDir): array
    {
        self::ensureTable($pdo);
        $applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $appliedSet = array_flip(is_array($applied) ? $applied : []);

        $files = glob(rtrim($sqlDir, '/') . '/*.sql') ?: [];
        sort($files);

        $pending = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (!isset($appliedSet[$name])) {
                $pending[] = $file;
            }
        }
        return $pending;
    }

    public static function runPending(PDO $pdo, string $sqlDir): array
    {
        $pending = self::getPending($pdo, $sqlDir);
        $appliedNow = [];

        $stmt = $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (:filename)');
        foreach ($pending as $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Failed to read migration file: {$file}");
            }
            $pdo->exec($sql);
            $name = basename($file);
            $stmt->execute(['filename' => $name]);
            $appliedNow[] = $name;
        }

        return $appliedNow;
    }
}
