<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

require_once __DIR__ . '/config.php';

/**
 * Normalizes a host string that may optionally include a :port suffix (e.g., "127.0.0.1:3307").
 *
 * @return array{host: string, port: string}
 */
function parse_db_host_and_port(string $host, string $port): array
{
    $cleanHost = trim($host);
    $cleanPort = trim($port) !== '' ? trim($port) : '3306';

    if (preg_match('/^\[([^\]]+)\]:(\d{1,5})$/', $cleanHost, $m)) {
        return ['host' => $m[1], 'port' => $m[2]];
    }

    if (substr_count($cleanHost, ':') === 1 && preg_match('/^([^:]+):(\d{1,5})$/', $cleanHost, $m)) {
        return ['host' => $m[1], 'port' => $m[2]];
    }

    return ['host' => $cleanHost, 'port' => $cleanPort];
}

/**
 * Returns the canonical list of core application tables required for system readiness.
 *
 * @return array<int, string>
 */
function required_core_tables(): array
{
    return [
        'roles',
        'users',
        'doctors',
        'doctor_schedules',
        'patients',
        'appointments',
        'consultations',
        'prescriptions',
        'prescription_items',
        'invoices',
        'invoice_items',
        'invoice_payments',
        'audit_logs',
        'login_attempts',
    ];
}

/**
 * Translates database/PDO exceptions into clear, actionable messages without exposing secrets.
 */
function format_db_connection_error(
    Throwable $e,
    string $host,
    string $port,
    string $user,
    ?string $dbName = null
): string {
    $msg = $e->getMessage();

    if ($e instanceof PDOException) {
        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
        if ($driverCode === 0 && preg_match('/\[(\d{4})\]/', $msg, $m)) {
            $driverCode = (int) $m[1];
        }

        return match ($driverCode) {
            2002, 2003 => sprintf(
                'Cannot connect to MySQL server at %s:%s. Verify MySQL is running in XAMPP Control Panel and check the port (usually 3306 or 3307).',
                $host,
                $port
            ),
            2005 => sprintf(
                'Unknown MySQL host "%s". Use 127.0.0.1 or localhost.',
                $host
            ),
            1045 => sprintf(
                'MySQL access denied for user "%s"@%s. Check your MySQL username/password (fresh XAMPP root usually has a blank password).',
                $user,
                $host
            ),
            1044 => sprintf(
                'MySQL user "%s" does not have permission to create or access database "%s".',
                $user,
                (string) $dbName
            ),
            1049 => sprintf(
                'Database "%s" does not exist yet on %s:%s.',
                (string) $dbName,
                $host,
                $port
            ),
            default => $msg,
        };
    }

    return $msg;
}

/**
 * Returns a shared PDO connection to the configured application database.
 *
 * @throws Throwable when required extensions are missing or the database connection fails.
 */
function get_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo = create_pdo_connection(DB_HOST, DB_PORT, DB_USER, DB_PASS, DB_NAME, DB_CHARSET);
    return $pdo;
}

/**
 * Creates a fresh PDO connection using explicit credentials (used by setup.php and get_db).
 * When $dbName is null, connects to the MySQL server without selecting a database.
 */
function create_pdo_connection(
    string $host,
    string $port,
    string $username,
    string $password,
    ?string $dbName = null,
    string $charset = 'utf8mb4'
): PDO {
    if (!extension_loaded('pdo') || !extension_loaded('pdo_mysql')) {
        throw new RuntimeException('PHP PDO and pdo_mysql extensions are required. Enable extension=pdo_mysql in php.ini.');
    }

    $parsed       = parse_db_host_and_port($host, $port);
    $resolvedHost = $parsed['host'];
    $resolvedPort = $parsed['port'];

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ];

    $buildDsn = static function (string $targetHost) use ($resolvedPort, $charset, $dbName): string {
        $dsn = sprintf('mysql:host=%s;port=%s;charset=%s', $targetHost, $resolvedPort, $charset);
        if ($dbName !== null && $dbName !== '') {
            $dsn .= ';dbname=' . $dbName;
        }
        return $dsn;
    };

    try {
        return new PDO($buildDsn($resolvedHost), $username, $password, $options);
    } catch (PDOException $e) {
        // On Windows XAMPP, "localhost" can fail via IPv6/pipe when MySQL listens on 127.0.0.1
        if (strcasecmp($resolvedHost, 'localhost') === 0 && str_contains($e->getMessage(), '[2002]')) {
            return new PDO($buildDsn('127.0.0.1'), $username, $password, $options);
        }
        throw $e;
    }
}

/**
 * Checks whether the database is reachable and core application tables exist.
 *
 * @return array{connected: bool, schema_ready: bool, admin_exists: bool, error: ?string}
 */
function check_system_status(): array
{
    $status = [
        'connected'    => false,
        'schema_ready' => false,
        'admin_exists' => false,
        'error'        => null,
    ];

    try {
        $pdo = get_db();
        $status['connected'] = true;

        $requiredTables = required_core_tables();
        $placeholders   = implode(',', array_fill(0, count($requiredTables), '?'));
        $stmt           = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = ? AND table_name IN ($placeholders)"
        );
        $params = array_merge([DB_NAME], $requiredTables);
        $stmt->execute($params);
        $foundCount = (int) $stmt->fetchColumn();

        if ($foundCount === count($requiredTables)) {
            $status['schema_ready'] = true;

            $adminStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE r.slug = ?"
            );
            $adminStmt->execute([ROLE_ADMIN]);
            $status['admin_exists'] = ((int) $adminStmt->fetchColumn()) > 0;
        }
    } catch (Throwable $e) {
        if (function_exists('app_log_error')) {
            app_log_error('SYSTEM_STATUS', $e);
        }
        $status['error'] = (APP_ENV === 'production')
            ? 'Database connection unavailable.'
            : format_db_connection_error($e, DB_HOST, DB_PORT, DB_USER, DB_NAME);
    }

    return $status;
}
