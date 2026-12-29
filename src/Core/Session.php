<?php

declare(strict_types=1);

namespace App\Core;

class Session
{
    private const TIMEOUT_SECONDS = 900; // 15 minutes of inactivity

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::checkTimeout();
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        self::checkTimeout();

        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    private static function checkTimeout(): void
    {
        if (isset($_SESSION['user_id']) && isset($_SESSION['last_activity'])) {
            if ((time() - (int) $_SESSION['last_activity']) > self::TIMEOUT_SECONDS) {
                self::destroy();
                return;
            }
        }

        if (isset($_SESSION['user_id'])) {
            $_SESSION['last_activity'] = time();
        }
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $_SESSION['last_activity'] = time();
        }
    }

    public static function destroy(): void
    {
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

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        self::start();
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::start();
        if (empty($token) || empty($_SESSION['csrf_token'])) {
            return false;
        }

        return hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function setOldInput(array $input): void
    {
        unset($input['password'], $input['current_password'], $input['new_password'], $input['confirm_password'], $input['csrf_token']);
        $_SESSION['_old_input'] = $input;
    }

    public static function old(string $key, string $default = ''): string
    {
        $val = $_SESSION['_old_input'][$key] ?? $default;
        return is_scalar($val) ? (string) $val : $default;
    }

    public static function clearOldInput(): void
    {
        unset($_SESSION['_old_input']);
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    /**
     * @return array<int, array{type: string, message: string}>
     */
    public static function pullFlashes(): array
    {
        $flashes = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return is_array($flashes) ? $flashes : [];
    }
}