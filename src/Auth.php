<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Session-based authentication and CSRF protection helper.
 */
final class Auth
{
    private static ?array $cachedUser = null;
    private static bool $userLoaded = false;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) === '443');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $isHttps,
        ]);
        session_name('smp_session');
        session_start();
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::startSession();
        $expected = $_SESSION['csrf_token'] ?? '';
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    public static function user(PDO $pdo): ?array
    {
        if (self::$userLoaded) {
            return self::$cachedUser;
        }

        self::startSession();
        self::$userLoaded = true;

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            return null;
        }

        $repo = new UserRepository($pdo);
        $user = $repo->findById((int) $userId);
        if (!$user || (int) $user['is_active'] !== 1) {
            self::logout();
            return null;
        }

        self::$cachedUser = $user;
        return $user;
    }

    public static function attemptLogin(PDO $pdo, string $email, string $password): bool
    {
        self::startSession();
        $repo = new UserRepository($pdo);
        $record = $repo->findByEmail($email);

        if (!$record || (int) $record['is_active'] !== 1) {
            return false;
        }

        if (!password_verify($password, $record['password_hash'])) {
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $record['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        self::$userLoaded = false;
        self::$cachedUser = null;

        $repo->touchLastLogin((int) $record['id']);
        return true;
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        session_destroy();
        self::$cachedUser = null;
        self::$userLoaded = false;
    }

    public static function requireAuthPage(PDO $pdo): array
    {
        $user = self::user($pdo);
        if ($user === null) {
            header('Location: login.php');
            exit;
        }
        return $user;
    }

    public static function authenticateBearer(PDO $pdo, ?string $authHeader = null): ?array
    {
        $header = $authHeader ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (!is_string($header) || !preg_match('/^\s*Bearer\s+(.+)\s*$/i', $header, $m)) {
            return null;
        }
        $user = (new ApiTokenRepository($pdo))->findByToken($m[1]);
        if ($user !== null) {
            $user['auth_mode'] = 'bearer';
        }
        return $user;
    }

    public static function requireAuthApi(PDO $pdo): array
    {
        $bearer = self::authenticateBearer($pdo);
        if ($bearer !== null) {
            return $bearer;
        }

        $user = self::user($pdo);
        if ($user === null) {
            http_response_code(401);
            echo json_encode(['error' => 'Authentication required.']);
            exit;
        }
        $user['auth_mode'] = 'session';
        return $user;
    }
}
