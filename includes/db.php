<?php
declare(strict_types=1);

/**
 * SmartAssist Dual-Driver PDO Connection Layer
 * Primary: MySQL on 127.0.0.1:3306 (user: root, password: "", db: smartassist_db)
 * Fallback: Local SQLite database/smartassist.sqlite
 */

function db_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'smartassist.sqlite';
}

function db_driver(): string
{
    return (string) db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function db_now_sql(): string
{
    return db_driver() === 'mysql' ? 'NOW()' : "datetime('now', 'localtime')";
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // 1. Try Primary MySQL (127.0.0.1:3306, root, blank password)
    if (defined('DB_HOST') && defined('DB_NAME')) {
        try {
            $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, (int) DB_PORT);
            $mysql = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 2,
            ]);
            $mysql->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $mysql->exec('USE `' . DB_NAME . '`');

            // Ensure thesis ERD tables exist and are seeded
            $hasTable = (bool) $mysql->query("SHOW TABLES LIKE 'product_location'")->fetchColumn();
            $hasProducts = $hasTable ? (int) $mysql->query('SELECT COUNT(*) FROM product_location')->fetchColumn() : 0;
            if (!$hasTable || $hasProducts === 0) {
                $seedFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seed.php';
                if (file_exists($seedFile)) {
                    require_once $seedFile;
                    seed_smartassist_mysql($mysql);
                }
            }

            $pdo = $mysql;
            return $pdo;
        } catch (Throwable $e) {
            // Fall through to SQLite if MySQL is unavailable
        }
    }

    // 2. Fallback to SQLite (database/smartassist.sqlite)
    $path = db_path();
    if (!file_exists($path)) {
        $seedFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seed.php';
        if (file_exists($seedFile)) {
            require_once $seedFile;
            seed_smartassist_database($path);
        }
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    return $pdo;
}
