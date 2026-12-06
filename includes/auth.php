<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Writes an entry to audit_logs safely without breaking user flow on logging errors.
 */
function log_audit(
    ?int $userId,
    string $action,
    ?string $entityType = null,
    ?int $entityId = null,
    ?string $details = null
): void {
    try {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $action,
            $entityType,
            $entityId,
            $details,
            get_client_ip(),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    } catch (Throwable $e) {
        // Silently avoid crashing primary request if audit write fails
    }
}

/**
 * Returns the currently authenticated active user record, or null.
 */
function current_user(): ?array
{
    static $cachedUser = false;

    if ($cachedUser !== false) {
        return $cachedUser;
    }

    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['auth_user_id'])) {
        $cachedUser = null;
        return null;
    }

    $userId = (int) $_SESSION['auth_user_id'];
    if ($userId <= 0) {
        $cachedUser = null;
        return null;
    }

    try {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT u.id, u.role_id, u.full_name, u.username, u.email, u.phone, u.status, u.last_login_at,
                    r.slug AS role_slug, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user || $user['status'] !== 'active') {
            unset($_SESSION['auth_user_id'], $_SESSION['auth_role_slug']);
            $cachedUser = null;
            return null;
        }

        $_SESSION['auth_role_slug'] = $user['role_slug'];
        $cachedUser = $user;
        return $cachedUser;
    } catch (Throwable $e) {
        $cachedUser = null;
        return null;
    }
}

/**
 * Returns true when an active user is signed in.
 */
function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Checks whether the current user possesses any of the given role slugs.
 */
function has_role(string ...$roles): bool
{
    $user = current_user();
    if ($user === null) {
        return false;
    }

    return in_array($user['role_slug'], $roles, true);
}

/**
 * Ensures the request is authenticated; otherwise redirects to login.php.
 */
function require_auth(): array
{
    $user = current_user();
    if ($user === null) {
        set_flash('warning', 'Please sign in to access the practice portal.');
        redirect('login.php');
    }

    return $user;
}

/**
 * Ensures the authenticated user belongs to one of $allowedRoles.
 */
function require_role(array $allowedRoles): array
{
    $user = require_auth();

    if (!in_array($user['role_slug'], $allowedRoles, true)) {
        log_audit(
            (int) $user['id'],
            'access_denied',
            'route',
            null,
            'Attempted access to ' . current_relative_path() . ' with role ' . $user['role_slug']
        );
        redirect('unauthorized.php');
    }

    return $user;
}

/**
 * Checks whether failed login attempts exceed per-account (5) or shared-IP spray (20) thresholds.
 */
function is_login_rate_limited(string $identifier, string $ip): bool
{
    try {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT
                SUM(CASE WHEN identifier = ? THEN 1 ELSE 0 END) AS id_failures,
                SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END) AS ip_failures
             FROM login_attempts
             WHERE (identifier = ? OR ip_address = ?)
               AND success = 0
               AND attempted_at >= (NOW() - INTERVAL ? MINUTE)'
        );
        $stmt->execute([$identifier, $ip, $identifier, $ip, LOGIN_LOCKOUT_MINUTES]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }

        return ((int) $row['id_failures']) >= LOGIN_MAX_ATTEMPTS
            || ((int) $row['ip_failures']) >= (LOGIN_MAX_ATTEMPTS * 4);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Records a login attempt (successful or failed).
 */
function record_login_attempt(string $identifier, string $ip, bool $success): void
{
    try {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'INSERT INTO login_attempts (identifier, ip_address, success) VALUES (?, ?, ?)'
        );
        $stmt->execute([substr($identifier, 0, 150), $ip, $success ? 1 : 0]);
    } catch (Throwable $e) {
        // Non-fatal if login_attempts table is unavailable
    }
}

/**
 * Attempts user authentication using username or email and password.
 *
 * @return array{ok: bool, error: ?string, user: ?array}
 */
function attempt_login(string $identifier, string $password): array
{
    $cleanId = trim($identifier);
    $ip      = get_client_ip();

    if ($cleanId === '' || $password === '') {
        return ['ok' => false, 'error' => 'Please enter both username/email and password.', 'user' => null];
    }

    if (is_login_rate_limited($cleanId, $ip)) {
        return [
            'ok'    => false,
            'error' => sprintf(
                'Too many failed login attempts. Please wait %d minutes before trying again.',
                LOGIN_LOCKOUT_MINUTES
            ),
            'user'  => null,
        ];
    }

    $pdo  = get_db();
    $stmt = $pdo->prepare(
        'SELECT u.*, r.slug AS role_slug, r.name AS role_name
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE u.username = ? OR u.email = ?
         LIMIT 1'
    );
    $stmt->execute([$cleanId, $cleanId]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        record_login_attempt($cleanId, $ip, false);
        log_audit($user ? (int) $user['id'] : null, 'login_failed', 'user', $user ? (int) $user['id'] : null, 'Invalid credentials for: ' . $cleanId);
        return ['ok' => false, 'error' => 'Invalid username/email or password.', 'user' => null];
    }

    if ($user['status'] !== 'active') {
        log_audit((int) $user['id'], 'login_blocked', 'user', (int) $user['id'], 'Inactive/suspended account status: ' . $user['status']);
        return ['ok' => false, 'error' => 'Your account is currently ' . $user['status'] . '. Contact the System Admin.', 'user' => null];
    }

    // Rehash password automatically if PHP default algorithm/cost changes
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $rehashStmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $rehashStmt->execute([$newHash, (int) $user['id']]);
    }

    // Regenerate session ID on login to prevent session fixation
    session_regenerate_id(true);
    rotate_csrf_token();

    $_SESSION['auth_user_id']   = (int) $user['id'];
    $_SESSION['auth_role_slug'] = $user['role_slug'];
    $_SESSION['_last_activity'] = time();
    $_SESSION['_regenerated_at'] = time();

    $updateLogin = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
    $updateLogin->execute([(int) $user['id']]);

    record_login_attempt($cleanId, $ip, true);
    log_audit((int) $user['id'], 'login_success', 'user', (int) $user['id'], 'Signed in as ' . $user['role_name']);

    return ['ok' => true, 'error' => null, 'user' => $user];
}

/**
 * Logs out the current user and destroys session state cleanly.
 */
function logout_user(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        init_secure_session();
    }

    $userId = isset($_SESSION['auth_user_id']) ? (int) $_SESSION['auth_user_id'] : null;
    if ($userId) {
        log_audit($userId, 'logout', 'user', $userId, 'User signed out');
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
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
    rotate_csrf_token();
}
