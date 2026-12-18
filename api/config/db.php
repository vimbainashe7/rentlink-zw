<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * PDO Database Connection Manager.
 * Supports MySQL (production / XAMPP / cPanel) and SQLite (zero-config local fallback).
 */
final class Database
{
    private static ?PDO $pdo = null;
    private static string $driver = 'mysql';

    public static function rootDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function driver(): string
    {
        self::pdo();
        return self::$driver;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $configured = strtolower((string)Env::get('DB_DRIVER', 'auto'));

        if ($configured === 'mysql' || $configured === 'auto') {
            try {
                self::$pdo = self::connectMySql();
                self::$driver = 'mysql';
                return self::$pdo;
            } catch (Throwable $e) {
                if ($configured === 'mysql') {
                    throw new RuntimeException('MySQL connection failed: ' . $e->getMessage(), 0, $e);
                }
                // Auto fallback to SQLite when MySQL daemon is not running locally
            }
        }

        self::$pdo = self::connectSqlite();
        self::$driver = 'sqlite';
        return self::$pdo;
    }

    private static function connectMySql(): PDO
    {
        $host = (string)Env::get('DB_HOST', '127.0.0.1');
        $port = (int)Env::get('DB_PORT', '3306');
        $name = (string)Env::get('DB_NAME', 'rentlink_zw');
        $user = (string)Env::get('DB_USER', 'root');
        $pass = (string)Env::get('DB_PASS', '');

        $sock = @fsockopen($host, $port, $errno, $errstr, 0.25);
        if (!$sock) {
            throw new RuntimeException("MySQL port {$host}:{$port} unreachable ({$errstr})");
        }
        fclose($sock);

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        return $pdo;
    }

    private static function connectSqlite(): PDO
    {
        $relPath = (string)Env::get('DB_SQLITE_PATH', 'storage/data/rentlink_zw.sqlite');
        $fullPath = self::rootDir() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $needsInit = !is_file($fullPath) || filesize($fullPath) === 0;
        $pdo = new PDO('sqlite:' . $fullPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA journal_mode = WAL;');

        if ($needsInit) {
            self::applySchemaAndSeed($pdo, 'sqlite');
        }
        return $pdo;
    }

    public static function applySchemaAndSeed(PDO $pdo, string $driver): void
    {
        $schemaFile = self::rootDir() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR
            . ($driver === 'mysql' ? 'schema.mysql.sql' : 'schema.sqlite.sql');

        if (is_file($schemaFile)) {
            $sql = file_get_contents($schemaFile);
            if ($sql !== false) {
                if ($driver === 'sqlite') {
                    $pdo->exec($sql);
                } else {
                    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
                        if ($stmt !== '' && !str_starts_with($stmt, '--')) {
                            $pdo->exec($stmt);
                        }
                    }
                }
            }
        }

        require_once self::rootDir() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seed_data.php';
        seedRentLinkDatabase($pdo, $driver);
    }

    public static function nowExpr(): string
    {
        return self::driver() === 'mysql' ? 'NOW()' : "datetime('now')";
    }

    public static function resetConnection(): void
    {
        self::$pdo = null;
    }
}
