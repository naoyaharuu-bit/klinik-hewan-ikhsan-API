<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

final class Auth
{
    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            ]);
            session_start();
        }
    }

    public static function login(string $username, string $password): array
    {
        self::start();
        $stmt = Database::connection()->prepare(
            'SELECT id, username, password_hash, full_name, role
             FROM staff WHERE username = :username AND active = 1'
        );
        $stmt->execute(['username' => $username]);
        $staff = $stmt->fetch();

        if (!$staff || !password_verify($password, $staff['password_hash'])) {
            throw new RuntimeException('Username atau password salah.', 401);
        }

        session_regenerate_id(true);
        $_SESSION['staff'] = [
            'id' => (int) $staff['id'],
            'username' => $staff['username'],
            'full_name' => $staff['full_name'],
            'role' => $staff['role'],
        ];
        return $_SESSION['staff'];
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public static function staff(): ?array
    {
        self::start();
        return $_SESSION['staff'] ?? null;
    }

    public static function requireStaff(): array
    {
        $staff = self::staff();
        if (!$staff) {
            json_response(['success' => false, 'error' => 'Anda harus login sebagai staf.'], 401);
        }
        return $staff;
    }

    public static function createPasswordHash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }
}
