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
    if (!isset($_SESSION['authenticated']) || $_SESSION['authenticated'] !== true) {
        return false;
    }

    $employeeId = (string) ($_SESSION['employee_id'] ?? '');
    if ($employeeId === '') {
        return true;
    }

    try {
        $statement = db()->prepare('SELECT active FROM employees WHERE id = ?');
        $statement->execute([$employeeId]);
        return (int) $statement->fetchColumn() === 1;
    } catch (Throwable $error) {
        error_log($error->__toString());
        return false;
    }
}

function authenticateLogin(string $username, string $password): ?array
{
    $expectedUser = getenv('APP_LOGIN_USER') ?: 'admin';
    $plainPassword = getenv('APP_LOGIN_PASSWORD') ?: '';
    $passwordHash = getenv('APP_LOGIN_PASSWORD_HASH') ?: '';

    $userMatches = hash_equals($expectedUser, $username);
    $passwordMatches = $passwordHash !== ''
        ? password_verify($password, $passwordHash)
        : ($plainPassword !== '' && hash_equals($plainPassword, $password));

    if ($userMatches && $passwordMatches) {
        return ['username' => $expectedUser, 'isAdmin' => true, 'employeeId' => null];
    }

    $email = strtolower(trim($username));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    try {
        $statement = db()->prepare(
            'SELECT id, email, password_hash, active, is_admin FROM employees WHERE email = ? LIMIT 1'
        );
        $statement->execute([$email]);
        $employee = $statement->fetch();
        if (!$employee || (int) $employee['active'] !== 1
            || !password_verify($password, (string) $employee['password_hash'])) {
            return null;
        }

        return [
            'username' => (string) $employee['email'],
            'isAdmin' => (int) $employee['is_admin'] === 1,
            'employeeId' => (string) $employee['id'],
        ];
    } catch (Throwable $error) {
        error_log($error->__toString());
        return null;
    }
}

function verifyLogin(string $username, string $password): bool
{
    return authenticateLogin($username, $password) !== null;
}

function completeLogin(string $username, bool $isAdmin = true, ?string $employeeId = null): void
{
    startAppSession();
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
    $_SESSION['username'] = $username;
    $_SESSION['is_admin'] = $isAdmin;
    $_SESSION['employee_id'] = $employeeId;
    $_SESSION['login_time'] = time();
}

function isCurrentUserAdmin(): bool
{
    if (!isLoggedIn()) {
        return false;
    }
    if (!empty($_SESSION['is_admin'])) {
        return true;
    }

    $employeeId = (string) ($_SESSION['employee_id'] ?? '');
    $sessionUser = (string) ($_SESSION['username'] ?? '');
    $environmentAdmin = getenv('APP_LOGIN_USER') ?: 'admin';
    return $employeeId === '' && hash_equals($environmentAdmin, $sessionUser);
}

function currentSessionDetails(): array
{
    startAppSession();
    return [
        'username' => (string) ($_SESSION['username'] ?? ''),
        'isAdmin' => isCurrentUserAdmin(),
    ];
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

