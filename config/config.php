<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

if (!defined('APP_BOOTSTRAPPED')) {
    define('APP_BOOTSTRAPPED', true);
}

define('APP_ROOT', dirname(__DIR__));
define('LOGS_DIR', APP_ROOT . '/logs');
define('APP_NAME', 'MedCore Practice');
define('APP_SUBTITLE', 'Doctor Practice Management System');
define('APP_VERSION', '3.0.0');
if (!defined('APP_CURRENCY_SYMBOL')) {
    define('APP_CURRENCY_SYMBOL', '₹');
}

// Load local overrides if present (never overwrite existing config.local.php automatically)
$localConfigFile = __DIR__ . '/config.local.php';
if (is_file($localConfigFile) && is_readable($localConfigFile)) {
    require_once $localConfigFile;
}

// Application environment
if (!defined('APP_ENV')) {
    define('APP_ENV', 'development');
}
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'UTC');
}
date_default_timezone_set(APP_TIMEZONE);

if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

// Database defaults (XAMPP MySQL defaults)
if (!defined('DB_HOST')) {
    define('DB_HOST', '127.0.0.1');
}
if (!defined('DB_PORT')) {
    define('DB_PORT', '3306');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'doctor_practice_db');
}
if (!defined('DB_USER')) {
    define('DB_USER', 'root');
}
if (!defined('DB_PASS')) {
    define('DB_PASS', '');
}
if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}

// Security & session settings
define('SESSION_COOKIE_NAME', 'dpms_session');
define('SESSION_IDLE_TIMEOUT', 1800);        // 30 minutes
define('SESSION_REGENERATE_INTERVAL', 300);  // 5 minutes
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 15);

// Canonical role slugs (matched against roles.slug)
define('ROLE_ADMIN', 'system_admin');
define('ROLE_DOCTOR', 'doctor');
define('ROLE_RECEPTIONIST', 'receptionist');

// Compute BASE_URL dynamically so app works in /doctor-management-system, Apache aliases, or root docroot
if (!defined('BASE_URL')) {
    $appRootRaw  = rtrim(str_replace('\\', '/', APP_ROOT), '/');
    $appRootNorm = rtrim(str_replace('\\', '/', realpath(APP_ROOT) ?: APP_ROOT), '/');
    $computedBase = null;

    if (PHP_SAPI !== 'cli' && !empty($_SERVER['SCRIPT_FILENAME']) && !empty($_SERVER['SCRIPT_NAME'])) {
        $scriptName = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
        $candidates = [
            [str_replace('\\', '/', (string) $_SERVER['SCRIPT_FILENAME']), $appRootRaw],
            [str_replace('\\', '/', realpath((string) $_SERVER['SCRIPT_FILENAME']) ?: (string) $_SERVER['SCRIPT_FILENAME']), $appRootNorm],
        ];

        foreach ($candidates as [$scriptFile, $rootPath]) {
            if ($scriptFile !== '' && $rootPath !== '' && stripos($scriptFile, $rootPath . '/') === 0) {
                $relScript = substr($scriptFile, strlen($rootPath));
                if (strlen($scriptName) >= strlen($relScript)
                    && strcasecmp(substr($scriptName, -strlen($relScript)), $relScript) === 0
                ) {
                    $base = substr($scriptName, 0, strlen($scriptName) - strlen($relScript));
                    $computedBase = rtrim($base, '/');
                    break;
                }
            }
        }
    }

    if ($computedBase === null) {
        $docRootRaw  = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $docRootNorm = $docRootRaw !== '' ? rtrim(str_replace('\\', '/', realpath($docRootRaw) ?: $docRootRaw), '/') : '';
        $computedBase = '';

        if ($docRootNorm !== '' && stripos($appRootNorm, $docRootNorm) === 0) {
            $relative = substr($appRootNorm, strlen($docRootNorm));
            $computedBase = '/' . trim($relative, '/');
            if ($computedBase === '/') {
                $computedBase = '';
            }
        }
    }

    define('BASE_URL', $computedBase);
}
