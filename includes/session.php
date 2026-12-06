<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Initializes a hardened PHP session with cookie protections and idle timeout.
 */
function init_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');

    session_name(SESSION_COOKIE_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!@session_start()) {
        $fallbackDir = sys_get_temp_dir();
        if ($fallbackDir !== '' && is_dir($fallbackDir) && is_writable($fallbackDir)) {
            session_save_path($fallbackDir);
            @session_start();
        }
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $now = time();

    // Enforce idle session timeout for authenticated sessions
    if (!empty($_SESSION['auth_user_id'])) {
        $lastActivity = (int) ($_SESSION['_last_activity'] ?? $now);
        if (($now - $lastActivity) > SESSION_IDLE_TIMEOUT) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    [
                        'expires'  => $now - 42000,
                        'path'     => $params['path'],
                        'domain'   => $params['domain'],
                        'secure'   => $params['secure'],
                        'httponly' => $params['httponly'],
                        'samesite' => $params['samesite'] ?? 'Lax',
                    ]
                );
            }
            session_destroy();
            session_start();
            $_SESSION['_flashes'][] = [
                'type'    => 'warning',
                'message' => 'Your session expired due to inactivity. Please sign in again.',
            ];
        }
    }

    $_SESSION['_last_activity'] = $now;

    // Periodically regenerate session ID to reduce fixation/hijacking window
    if (empty($_SESSION['_regenerated_at'])) {
        $_SESSION['_regenerated_at'] = $now;
    } elseif (($now - (int) $_SESSION['_regenerated_at']) > SESSION_REGENERATE_INTERVAL) {
        session_regenerate_id(true);
        $_SESSION['_regenerated_at'] = $now;
    }
}
