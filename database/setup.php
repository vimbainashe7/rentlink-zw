<?php
declare(strict_types=1);

/**
 * CLI Setup & Migration Script for RentLink ZW.
 * Usage:
 *   php database/setup.php
 *   php database/setup.php --reset-demo
 */

require_once dirname(__DIR__) . '/api/config/env.php';
require_once dirname(__DIR__) . '/api/config/db.php';
require_once __DIR__ . '/seed_data.php';

$reset = in_array('--reset-demo', $argv ?? [], true);
$configured = strtolower((string)Env::get('DB_DRIVER', 'auto'));

echo "RentLink ZW Database Setup\n";
echo "Configured DB_DRIVER: {$configured}\n";

try {
    if ($configured === 'mysql' || $configured === 'auto') {
        try {
            $host = (string)Env::get('DB_HOST', '127.0.0.1');
            $port = (string)Env::get('DB_PORT', '3306');
            $user = (string)Env::get('DB_USER', 'root');
            $pass = (string)Env::get('DB_PASS', '');
            $name = (string)Env::get('DB_NAME', 'rentlink_zw');

            $bootstrap = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            if ($reset) {
                $bootstrap->exec("DROP DATABASE IF EXISTS `{$name}`");
            }
            $bootstrap->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo = Database::pdo();
            Database::applySchemaAndSeed($pdo, 'mysql');
            echo "SUCCESS: MySQL database '{$name}' migrated and seeded.\n";
            exit(0);
        } catch (Throwable $e) {
            if ($configured === 'mysql') {
                fwrite(STDERR, "ERROR (MySQL): " . $e->getMessage() . "\n");
                exit(1);
            }
            echo "MySQL not reachable locally ({$e->getMessage()}); falling back to SQLite...\n";
        }
    }

    $relPath = (string)Env::get('DB_SQLITE_PATH', 'storage/data/rentlink_zw.sqlite');
    $fullPath = Database::rootDir() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
    if ($reset && is_file($fullPath)) {
        unlink($fullPath);
    }
    $pdo = Database::pdo();
    Database::applySchemaAndSeed($pdo, 'sqlite');
    echo "SUCCESS: SQLite database migrated and seeded at {$fullPath}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: " . $e->getMessage() . "\n");
    exit(1);
}
