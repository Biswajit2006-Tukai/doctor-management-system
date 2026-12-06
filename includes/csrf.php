<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Generates or returns the active CSRF token for the current session.
 */
function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        init_secure_session();
    }

    if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_csrf_token'];
}

/**
 * Returns a hidden HTML input containing the CSRF token.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Validates a submitted CSRF token against the session token using hash_equals().
 */
function verify_csrf_token(?string $submittedToken = null): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }

    $sessionToken = $_SESSION['_csrf_token'] ?? '';
    $token        = $submittedToken ?? ($_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));

    if (!is_string($sessionToken) || !is_string($token) || $sessionToken === '' || $token === '') {
        return false;
    }

    return hash_equals($sessionToken, $token);
}

/**
 * Rotates the CSRF token (e.g., after authentication state changes).
 */
function rotate_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        init_secure_session();
    }

    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf_token'];
}

/**
 * Halts request processing with HTTP 403 if the CSRF token is missing or invalid.
 */
function require_valid_csrf(): void
{
    if (!verify_csrf_token()) {
        http_response_code(403);
        $message = empty($_COOKIE[SESSION_COOKIE_NAME])
            ? 'Security validation failed (session cookie missing or blocked). Ensure browser cookies are enabled and try again.'
            : 'Security validation failed (invalid or expired CSRF token). Please try again.';
        set_flash('danger', $message);
        $rel = current_relative_path();
        if ($rel !== '' && str_ends_with($rel, '.php')) {
            redirect($rel);
        }
        redirect('login.php');
    }
}
