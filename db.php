<?php
declare(strict_types=1);

/**
 * Loads KEY=VALUE entries from a local .env file without requiring Composer.
 * Existing server-level environment variables take precedence.
 */
function loadEnvironmentFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }
        if (getenv($key) !== false) {
            continue;
        }

        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}

loadEnvironmentFile(__DIR__ . '/.env');

/**
 * Creates a PDO connection and installs the small application schema on demand.
 * XAMPP defaults are used when no environment variables are supplied.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('CONTACT_DB_HOST') ?: '127.0.0.1';
    $port = getenv('CONTACT_DB_PORT') ?: '3306';
    $name = getenv('CONTACT_DB_NAME') ?: 'contact_card';
    $user = getenv('CONTACT_DB_USER') ?: 'root';
    $pass = getenv('CONTACT_DB_PASS') ?: '';

    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('CONTACT_DB_NAME may contain only letters, numbers, and underscores.');
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $options);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$name}`");

    installSchema($pdo);
    return $pdo;
}

function installSchema(PDO $pdo): void
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS app_settings (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            mode VARCHAR(20) NOT NULL DEFAULT 'commercial',
            active_tab VARCHAR(40) NOT NULL DEFAULT 'profile',
            selected_id VARCHAR(100) NULL,
            active_list_id VARCHAR(100) NULL,
            next_commercial_seq INT UNSIGNED NOT NULL DEFAULT 1001,
            sender_json LONGTEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS companies (
            id VARCHAR(100) NOT NULL PRIMARY KEY,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            data_json LONGTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS people (
            id VARCHAR(100) NOT NULL PRIMARY KEY,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            data_json LONGTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS contact_lists (
            id VARCHAR(100) NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS list_members (
            list_id VARCHAR(100) NOT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            record_mode VARCHAR(20) NOT NULL,
            record_id VARCHAR(100) NOT NULL,
            PRIMARY KEY (list_id, sort_order),
            CONSTRAINT fk_list_members_list FOREIGN KEY (list_id)
                REFERENCES contact_lists(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS employees (
            id CHAR(32) NOT NULL PRIMARY KEY,
            email VARCHAR(255) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            is_admin TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_employees_active (active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
}

