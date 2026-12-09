<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $sessionPath = __DIR__ . '/storage/sessions';
    if (!is_dir($sessionPath) && !mkdir($sessionPath, 0700, true) && !is_dir($sessionPath)) {
        throw new RuntimeException('Unable to create the protected session storage directory.');
    }
    session_save_path($sessionPath);

    $sessionName = getenv('APP_SESSION_NAME') ?: 'contact_card_session';
    session_name(preg_replace('/[^A-Za-z0-9_\-]/', '', $sessionName) ?: 'contact_card_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function isLoggedIn(): bool
{
    startAppSession();
    return isset($_SESSION['authenticated']) && $_SESSION['authenticated'] === true;
}

function verifyLogin(string $username, string $password): bool
{
    $expectedUser = getenv('APP_LOGIN_USER') ?: 'admin';
    $plainPassword = getenv('APP_LOGIN_PASSWORD') ?: '';
    $passwordHash = getenv('APP_LOGIN_PASSWORD_HASH') ?: '';

    $userMatches = hash_equals($expectedUser, $username);
    $passwordMatches = $passwordHash !== ''
        ? password_verify($password, $passwordHash)
        : ($plainPassword !== '' && hash_equals($plainPassword, $password));

    return $userMatches && $passwordMatches;
}

function completeLogin(string $username): void
{
    startAppSession();
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
    $_SESSION['username'] = $username;
    $_SESSION['login_time'] = time();
}

function requirePageLogin(): void
{
    if (isLoggedIn()) {
        return;
    }

    header('Location: login.php');
    exit;
}

function requireApiLogin(): void
{
    if (isLoggedIn()) {
        return;
    }

    header('Content-Type: application/json; charset=utf-8');
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    exit;
}

function logoutUser(): void
{
    startAppSession();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '',
            (bool) $params['secure'], (bool) $params['httponly']);
    }

    session_destroy();
}

