<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/schema_upgrade.php';

/**
 * Splits a SQL file into individual statements using a quote- and comment-aware scanner.
 *
 * @return array<int, string>
 */
function parse_non_destructive_sql(string $sqlContent): array
{
    $len         = strlen($sqlContent);
    $statements  = [];
    $buffer      = '';
    $inSingle    = false;
    $inDouble    = false;
    $inBacktick  = false;
    $inLineCmt   = false;
    $inBlockCmt  = false;
    $preserveCmt = false;

    for ($i = 0; $i < $len; $i++) {
        $ch   = $sqlContent[$i];
        $next = ($i + 1 < $len) ? $sqlContent[$i + 1] : '';

        if ($inLineCmt) {
            if ($ch === "\n" || $ch === "\r") {
                $inLineCmt = false;
                $buffer   .= "\n";
            }
            continue;
        }

        if ($inBlockCmt) {
            if ($preserveCmt) {
                $buffer .= $ch;
            }
            if ($ch === '*' && $next === '/') {
                if ($preserveCmt) {
                    $buffer .= '/';
                }
                $inBlockCmt  = false;
                $preserveCmt = false;
                $i++;
            }
            continue;
        }

        if ($inSingle) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === "'") {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inSingle = false;
                }
            }
            continue;
        }

        if ($inDouble) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === '"') {
                if ($next === '"') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inDouble = false;
                }
            }
            continue;
        }

        if ($inBacktick) {
            $buffer .= $ch;
            if ($ch === '`') {
                if ($next === '`') {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inBacktick = false;
                }
            }
            continue;
        }

        // Detect comment starts outside quotes
        if ($ch === '#') {
            $inLineCmt = true;
            continue;
        }

        if ($ch === '-' && $next === '-') {
            $after = ($i + 2 < $len) ? $sqlContent[$i + 2] : '';
            if ($after === ' ' || $after === "\t" || $after === "\r" || $after === "\n" || $after === '') {
                $inLineCmt = true;
                $i++;
                continue;
            }
        }

        if ($ch === '/' && $next === '*') {
            $after       = ($i + 2 < $len) ? $sqlContent[$i + 2] : '';
            $preserveCmt = ($after === '!');
            $inBlockCmt  = true;
            if ($preserveCmt) {
                $buffer .= '/*';
            }
            $i++;
            continue;
        }

        // Detect quotes
        if ($ch === "'") {
            $inSingle = true;
            $buffer  .= $ch;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            $buffer  .= $ch;
            continue;
        }
        if ($ch === '`') {
            $inBacktick = true;
            $buffer    .= $ch;
            continue;
        }

        // Statement delimiter
        if ($ch === ';') {
            $stmt = trim($buffer);
            $buffer = '';
            if ($stmt !== '') {
                if (is_destructive_sql_statement($stmt)) {
                    throw new RuntimeException('Refused destructive SQL statement in installer.');
                }
                $statements[] = $stmt;
            }
            continue;
        }

        $buffer .= $ch;
    }

    $trailing = trim($buffer);
    if ($trailing !== '') {
        if (is_destructive_sql_statement($trailing)) {
            throw new RuntimeException('Refused destructive SQL statement in installer.');
        }
        $statements[] = $trailing;
    }

    return $statements;
}

/**
 * Guards against destructive SQL commands in the installer.
 */
function is_destructive_sql_statement(string $stmt): bool
{
    if (preg_match('/^\s*(DROP|TRUNCATE|DELETE|RENAME)\b/i', $stmt)) {
        return true;
    }

    if (preg_match('/^\s*ALTER\s+TABLE\b[\s\S]*\bDROP\s+(COLUMN|INDEX|KEY|PRIMARY|FOREIGN|CONSTRAINT)\b/i', $stmt)) {
        return true;
    }

    return false;
}

/**
 * Ensures canonical system roles exist non-destructively.
 */
function ensure_default_roles(PDO $pdo): void
{
    $pdo->exec(
        "INSERT IGNORE INTO `roles` (`slug`, `name`, `description`) VALUES
         ('system_admin', 'System Admin', 'Full system configuration, user & role management, and audit oversight.'),
         ('doctor', 'Doctor', 'Clinical queue, patient consultations, medical records, and prescriptions.'),
         ('receptionist', 'Receptionist', 'Front-desk patient registration, appointment scheduling, check-in, and billing.')"
    );
}

/**
 * Returns any required core tables missing from the active database.
 *
 * @return array<int, string>
 */
function get_missing_core_tables(PDO $pdo, string $dbName): array
{
    $required     = required_core_tables();
    $placeholders = implode(',', array_fill(0, count($required), '?'));
    $stmt         = $pdo->prepare(
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = ? AND table_name IN ($placeholders)"
    );
    $stmt->execute(array_merge([$dbName], $required));
    $existing = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $missing = [];
    foreach ($required as $tbl) {
        if (!in_array(strtolower($tbl), $existing, true)) {
            $missing[] = $tbl;
        }
    }

    return $missing;
}

/**
 * Saves config/config.local.php safely using var_export and clears OPcache for immediate reload.
 */
function write_local_config_file(string $host, string $port, string $dbName, string $user, string $pass): bool
{
    $parsed     = parse_db_host_and_port($host, $port);
    $targetPath = APP_ROOT . '/config/config.local.php';
    $exportDefine = static function (string $name, mixed $value): string {
        return "if (!defined(" . var_export($name, true) . ")) {\n"
            . "    define(" . var_export($name, true) . ", " . var_export($value, true) . ");\n"
            . "}\n";
    };

    $content = "<?php\n"
        . "/**\n * Generated by setup.php (Non-destructive local DB config)\n */\n\n"
        . $exportDefine('APP_ENV', APP_ENV)
        . $exportDefine('APP_TIMEZONE', APP_TIMEZONE)
        . $exportDefine('APP_CURRENCY_SYMBOL', APP_CURRENCY_SYMBOL) . "\n"
        . $exportDefine('DB_HOST', $parsed['host'])
        . $exportDefine('DB_PORT', $parsed['port'])
        . $exportDefine('DB_NAME', $dbName)
        . $exportDefine('DB_USER', $user)
        . $exportDefine('DB_PASS', $pass)
        . $exportDefine('DB_CHARSET', 'utf8mb4');

    $written = @file_put_contents($targetPath, $content, LOCK_EX) !== false;
    if ($written) {
        clearstatcache(true, $targetPath);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($targetPath, true);
        }
    }

    return $written;
}

/**
 * Checks whether the session storage path is active and usable.
 */
function is_session_environment_ready(): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }

    $savePath = (string) session_save_path();
    if ($savePath !== '') {
        // Handle optional N;path syntax in php.ini session.save_path
        $parts = explode(';', $savePath);
        $dir   = end($parts);
        if (is_string($dir) && $dir !== '' && (!is_dir($dir) || !is_writable($dir))) {
            return false;
        }
    }

    return true;
}

$schemaPath        = APP_ROOT . '/database/schema.sql';
$localConfigPath   = APP_ROOT . '/config/config.local.php';
$localConfigExists = is_file($localConfigPath);

$phpVersionOk   = version_compare(PHP_VERSION, '8.1.0', '>=');
$pdoLoaded      = extension_loaded('pdo');
$pdoMysqlLoaded = extension_loaded('pdo_mysql');
$opensslLoaded  = extension_loaded('openssl');
$mbstringLoaded = extension_loaded('mbstring');
$sessionReady   = is_session_environment_ready();
$schemaReadable = is_file($schemaPath) && is_readable($schemaPath);
$configWritable = is_writable(APP_ROOT . '/config') && (!$localConfigExists || is_writable($localConfigPath));

$envChecks = [
    'PHP 8.1+ (' . PHP_VERSION . ')' => $phpVersionOk,
    'PDO Extension'                  => $pdoLoaded,
    'PDO MySQL (pdo_mysql)'          => $pdoMysqlLoaded,
    'OpenSSL'                        => $opensslLoaded,
    'Mbstring'                       => $mbstringLoaded,
    'Session Storage'                => $sessionReady,
    'schema.sql Readable'            => $schemaReadable,
    'config/ Writable'               => $configWritable,
];

$criticalPrereqsMet = $phpVersionOk && $pdoLoaded && $pdoMysqlLoaded && $opensslLoaded && $mbstringLoaded && $schemaReadable;

$status           = check_system_status();
$isFullyInstalled = $status['connected'] && $status['schema_ready'] && $status['admin_exists'];
$loggedInAdmin    = has_role(ROLE_ADMIN);
$setupLocked      = $isFullyInstalled && !$loggedInAdmin;

$form = [
    'db_host'        => DB_HOST,
    'db_port'        => DB_PORT,
    'db_name'        => DB_NAME,
    'db_user'        => DB_USER,
    'db_pass'        => '',
    'save_config'    => !$localConfigExists,
    'admin_name'     => '',
    'admin_username' => 'admin',
    'admin_email'    => '',
    'seed_demo'      => false,
];

$errors          = [];
$successMessages = [];
$createdDemoInfo = [];

// Pull one-time completion data stored across PRG redirect (when demo passwords are generated)
if (session_status() === PHP_SESSION_ACTIVE) {
    if (!empty($_SESSION['_setup_messages']) && is_array($_SESSION['_setup_messages'])) {
        $successMessages = $_SESSION['_setup_messages'];
        unset($_SESSION['_setup_messages']);
    }
    if (!empty($_SESSION['_setup_demo_info']) && is_array($_SESSION['_setup_demo_info'])) {
        $createdDemoInfo = $_SESSION['_setup_demo_info'];
        unset($_SESSION['_setup_demo_info']);
    }
}

if (!$phpVersionOk) {
    $errors[] = 'PHP 8.1 or higher is required (detected PHP ' . PHP_VERSION . '). Please upgrade XAMPP to PHP 8.1+ / 8.3.';
}
if (!$pdoLoaded || !$pdoMysqlLoaded) {
    $errors[] = 'Required PHP database extensions (PDO and pdo_mysql) are not loaded. Enable extension=pdo_mysql in php.ini and restart Apache.';
}
if (!$opensslLoaded) {
    $errors[] = 'Required PHP OpenSSL extension is not loaded. Enable extension=openssl in php.ini and restart Apache.';
}
if (!$mbstringLoaded) {
    $errors[] = 'Required PHP Mbstring extension is not loaded. Enable extension=mbstring in php.ini and restart Apache.';
}
if (!$schemaReadable) {
    $errors[] = 'Database schema file database/schema.sql is missing or unreadable.';
}

if (is_post()) {
    require_valid_csrf();

    if ($setupLocked) {
        $errors[] = 'System is already installed. Sign in as a System Admin to run non-destructive schema verification.';
    } elseif (!$criticalPrereqsMet) {
        $errors[] = 'Cannot run setup until all required PHP extensions and database/schema.sql checks pass.';
    } else {
        $action = (string) ($_POST['action'] ?? 'install');

        if ($action === 'verify_only' && $loggedInAdmin) {
            try {
                $pdo        = get_db();
                $sqlContent = file_get_contents($schemaPath);
                if ($sqlContent === false) {
                    throw new RuntimeException('Unable to read database/schema.sql.');
                }
                $statements = parse_non_destructive_sql($sqlContent);
                foreach ($statements as $stmt) {
                    $pdo->exec($stmt);
                }
                $upgraded = ensure_phase2_schema($pdo);
                ensure_default_roles($pdo);
                $missingTables = get_missing_core_tables($pdo, DB_NAME);
                if (!empty($missingTables)) {
                    throw new RuntimeException('Schema verification incomplete; missing tables: ' . implode(', ', $missingTables));
                }

                $successMessages[] = sprintf(
                    'Verified database schema non-destructively (%d statements checked; %d schema upgrades applied; existing data untouched).',
                    count($statements),
                    count($upgraded)
                );
                $status = check_system_status();
            } catch (Throwable $e) {
                app_log_error('SETUP_VERIFY', $e);
                $errors[] = 'Schema verification failed: ' . format_db_connection_error($e, DB_HOST, DB_PORT, DB_USER, DB_NAME);
            }
        } else {
            $parsedInput            = parse_db_host_and_port((string) ($_POST['db_host'] ?? '127.0.0.1'), (string) ($_POST['db_port'] ?? '3306'));
            $form['db_host']        = $parsedInput['host'];
            $form['db_port']        = $parsedInput['port'];
            $form['db_name']        = trim((string) ($_POST['db_name'] ?? 'doctor_practice_db'));
            $form['db_user']        = trim((string) ($_POST['db_user'] ?? 'root'));
            $form['db_pass']        = (string) ($_POST['db_pass'] ?? '');
            $form['save_config']    = isset($_POST['save_config']);
            $form['admin_name']     = trim((string) ($_POST['admin_name'] ?? ''));
            $form['admin_username'] = trim((string) ($_POST['admin_username'] ?? ''));
            $form['admin_email']    = trim((string) ($_POST['admin_email'] ?? ''));
            $adminPassword          = (string) ($_POST['admin_password'] ?? '');
            $adminPasswordConfirm   = (string) ($_POST['admin_password_confirm'] ?? '');
            $form['seed_demo']      = isset($_POST['seed_demo']);

            if ($form['db_host'] === '') {
                $errors[] = 'Database host is required.';
            }
            if (!preg_match('/^\d{1,5}$/', $form['db_port']) || (int) $form['db_port'] < 1 || (int) $form['db_port'] > 65535) {
                $errors[] = 'Database port must be a valid port number (1-65535).';
            }
            if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $form['db_name'])) {
                $errors[] = 'Database name may only contain letters, numbers, and underscores (max 64 chars).';
            }
            if ($form['db_user'] === '') {
                $errors[] = 'Database username is required.';
            }

            // Connect & run non-destructive database + schema creation if input is valid
            if (empty($errors)) {
                try {
                    $serverPdo = create_pdo_connection(
                        $form['db_host'],
                        $form['db_port'],
                        $form['db_user'],
                        $form['db_pass']
                    );

                    // Non-destructive database creation
                    $serverPdo->exec(sprintf(
                        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                        $form['db_name']
                    ));

                    $dbPdo = create_pdo_connection(
                        $form['db_host'],
                        $form['db_port'],
                        $form['db_user'],
                        $form['db_pass'],
                        $form['db_name']
                    );

                    $sqlContent = file_get_contents($schemaPath);
                    if ($sqlContent === false) {
                        throw new RuntimeException('Unable to read database/schema.sql.');
                    }

                    $statements = parse_non_destructive_sql($sqlContent);
                    foreach ($statements as $stmt) {
                        $dbPdo->exec($stmt);
                    }
                    $upgraded = ensure_phase2_schema($dbPdo);
                    ensure_default_roles($dbPdo);

                    $missingTables = get_missing_core_tables($dbPdo, $form['db_name']);
                    if (!empty($missingTables)) {
                        throw new RuntimeException('Database schema is incomplete. Missing tables: ' . implode(', ', $missingTables));
                    }

                    $successMessages[] = sprintf(
                        'Database "%s" verified/created and all %d core tables initialized non-destructively (%d SQL statements, %d schema upgrades).',
                        $form['db_name'],
                        count(required_core_tables()),
                        count($statements),
                        count($upgraded)
                    );

                    // Save configuration only when requested and safe (never overwrite an already-installed working config)
                    $savedConfigMatches = false;
                    $activeParsed       = parse_db_host_and_port(DB_HOST, DB_PORT);
                    $activeMatchesForm  = (
                        strcasecmp($activeParsed['host'], $form['db_host']) === 0
                        && $activeParsed['port'] === $form['db_port']
                        && $form['db_name'] === DB_NAME
                        && $form['db_user'] === DB_USER
                        && $form['db_pass'] === DB_PASS
                    );

                    if ($form['save_config']) {
                        if (!$localConfigExists || !$isFullyInstalled) {
                            if (write_local_config_file(
                                $form['db_host'],
                                $form['db_port'],
                                $form['db_name'],
                                $form['db_user'],
                                $form['db_pass']
                            )) {
                                $localConfigExists  = true;
                                $savedConfigMatches = true;
                                $successMessages[]  = 'Saved database configuration to config/config.local.php.';
                            } else {
                                $errors[] = 'Could not write config/config.local.php (check folder/file write permissions on config/).';
                            }
                        } else {
                            $savedConfigMatches = $activeMatchesForm;
                        }
                    } else {
                        $savedConfigMatches = $activeMatchesForm;
                    }

                    // Check if System Admin already exists
                    $adminCheck = $dbPdo->prepare(
                        'SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = ?'
                    );
                    $adminCheck->execute([ROLE_ADMIN]);
                    $hasAdmin = ((int) $adminCheck->fetchColumn()) > 0;

                    if ($hasAdmin) {
                        $successMessages[] = 'An existing System Admin account was detected and preserved (no users overwritten).';
                    } else {
                        if ($form['admin_name'] === '' || $form['admin_username'] === '' || $form['admin_email'] === '') {
                            $errors[] = 'Full Name, Username, and Email are required to create the initial System Admin.';
                        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $form['admin_username'])) {
                            $errors[] = 'Admin username must be 3-50 characters (letters, numbers, dot, underscore, hyphen).';
                        } elseif (!filter_var($form['admin_email'], FILTER_VALIDATE_EMAIL)) {
                            $errors[] = 'Please provide a valid System Admin email address.';
                        } elseif (($pwErr = validate_password_strength($adminPassword)) !== null) {
                            $errors[] = $pwErr;
                        } elseif ($adminPassword !== $adminPasswordConfirm) {
                            $errors[] = 'System Admin password confirmation does not match.';
                        } else {
                            $roleStmt = $dbPdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
                            $roleStmt->execute([ROLE_ADMIN]);
                            $adminRoleId = (int) $roleStmt->fetchColumn();
                            if ($adminRoleId <= 0) {
                                throw new RuntimeException('System Admin role ("system_admin") was not found in roles table.');
                            }

                            $dupStmt = $dbPdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
                            $dupStmt->execute([$form['admin_username'], $form['admin_email']]);
                            if ((int) $dupStmt->fetchColumn() > 0) {
                                $errors[] = 'A user with that username or email already exists.';
                            } else {
                                $insertAdmin = $dbPdo->prepare(
                                    'INSERT INTO users (role_id, full_name, username, email, password_hash, status)
                                     VALUES (?, ?, ?, ?, ?, ?)'
                                );
                                $insertAdmin->execute([
                                    $adminRoleId,
                                    $form['admin_name'],
                                    $form['admin_username'],
                                    $form['admin_email'],
                                    password_hash($adminPassword, PASSWORD_DEFAULT),
                                    'active',
                                ]);
                                $newAdminId        = (int) $dbPdo->lastInsertId();
                                $successMessages[] = 'Created initial System Admin account: ' . $form['admin_username'];
                                $hasAdmin          = true;

                                // Record audit entry using the active setup PDO connection
                                try {
                                    $auditStmt = $dbPdo->prepare(
                                        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, ip_address, user_agent)
                                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                                    );
                                    $auditStmt->execute([
                                        $newAdminId,
                                        'system_installed',
                                        'user',
                                        $newAdminId,
                                        'Initial System Admin provisioned via setup.php',
                                        get_client_ip(),
                                        substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                                    ]);
                                } catch (Throwable $ignored) {
                                    // Non-fatal audit logging
                                }
                            }
                        }
                    }

                    // Optional non-destructive demo accounts (Doctor & Receptionist)
                    if (empty($errors) && $form['seed_demo']) {
                        $demoAccounts = [
                            [
                                'role'     => ROLE_DOCTOR,
                                'name'     => 'Dr. Elena Patel',
                                'username' => 'doctor.demo',
                                'email'    => 'doctor.demo@medcore.local',
                                'license'  => 'LIC-DEMO-1001',
                                'spec'     => 'Internal Medicine',
                            ],
                            [
                                'role'     => ROLE_RECEPTIONIST,
                                'name'     => 'Jordan Rivera',
                                'username' => 'reception.demo',
                                'email'    => 'reception.demo@medcore.local',
                            ],
                        ];

                        foreach ($demoAccounts as $demo) {
                            $existsStmt = $dbPdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
                            $existsStmt->execute([$demo['username'], $demo['email']]);
                            if ((int) $existsStmt->fetchColumn() > 0) {
                                continue; // Never overwrite existing accounts
                            }

                            $roleLookup = $dbPdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
                            $roleLookup->execute([$demo['role']]);
                            $demoRoleId = (int) $roleLookup->fetchColumn();
                            if ($demoRoleId <= 0) {
                                continue;
                            }

                            $generatedPass = bin2hex(random_bytes(6));
                            $insUser       = $dbPdo->prepare(
                                'INSERT INTO users (role_id, full_name, username, email, password_hash, status)
                                 VALUES (?, ?, ?, ?, ?, ?)'
                            );
                            $insUser->execute([
                                $demoRoleId,
                                $demo['name'],
                                $demo['username'],
                                $demo['email'],
                                password_hash($generatedPass, PASSWORD_DEFAULT),
                                'active',
                            ]);
                            $newUserId = (int) $dbPdo->lastInsertId();

                            if ($demo['role'] === ROLE_DOCTOR) {
                                $insDoc = $dbPdo->prepare(
                                    'INSERT IGNORE INTO doctors (user_id, specialization, license_number, qualification, consultation_fee, room_number)
                                     VALUES (?, ?, ?, ?, ?, ?)'
                                );
                                $insDoc->execute([
                                    $newUserId,
                                    $demo['spec'],
                                    $demo['license'],
                                    'MD, FACP',
                                    75.00,
                                    'Suite 201',
                                ]);
                            }

                            $createdDemoInfo[] = [
                                'role'     => $demo['role'] === ROLE_DOCTOR ? 'Doctor' : 'Receptionist',
                                'username' => $demo['username'],
                                'password' => $generatedPass,
                            ];
                        }
                    }

                    if (empty($errors) && $hasAdmin && !$savedConfigMatches) {
                        $configSource = $localConfigExists ? 'config/config.local.php' : 'config/config.php defaults';
                        $errors[]     = sprintf(
                            'Database and System Admin are ready, but %s uses different credentials and was not updated. Check "%s" below and click Run Non-Destructive Setup again (existing data and users will be preserved), or update config/config.local.php manually before signing in.',
                            $configSource,
                            $localConfigExists ? 'Update existing config/config.local.php with these working credentials' : 'Save credentials to config/config.local.php'
                        );
                    }

                    $status = [
                        'connected'    => $savedConfigMatches,
                        'schema_ready' => $savedConfigMatches,
                        'admin_exists' => $hasAdmin,
                        'error'        => null,
                    ];

                    $isFullyInstalled = empty($errors) && $hasAdmin && $savedConfigMatches;
                    $setupLocked      = $isFullyInstalled && !$loggedInAdmin;

                    if ($isFullyInstalled) {
                        rotate_csrf_token();

                        if (!empty($createdDemoInfo)) {
                            $_SESSION['_setup_messages']  = $successMessages;
                            $_SESSION['_setup_demo_info'] = $createdDemoInfo;
                            redirect('setup.php');
                        }

                        set_flash('success', 'Installation complete! Database schema is ready and your System Admin account has been configured. Please sign in.');
                        redirect('login.php');
                    }
                } catch (Throwable $e) {
                    app_log_error('SETUP_INSTALL', $e);
                    $errors[] = format_db_connection_error(
                        $e,
                        $form['db_host'],
                        $form['db_port'],
                        $form['db_user'],
                        $form['db_name']
                    );
                }
            }
        }
    }
}

$pageTitle    = 'System Setup & Installer';
$isAuthLayout = true;
require_once __DIR__ . '/includes/header.php';
?>
<div class="auth-card setup-card">
    <div class="p-4 p-sm-5">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div class="d-flex align-items-center gap-3">
                <span class="brand-mark"><i class="bi bi-database-check"></i></span>
                <div>
                    <h1 class="h4 fw-bold mb-0"><?= e(APP_NAME) ?> &mdash; Installer</h1>
                    <p class="text-muted small mb-0">Non-destructive database initialization &amp; admin provisioning</p>
                </div>
            </div>
            <?php if ($isFullyInstalled): ?>
                <span class="badge bg-success fs-6"><i class="bi bi-check-circle me-1"></i>Installed</span>
            <?php else: ?>
                <span class="badge bg-warning text-dark fs-6"><i class="bi bi-wrench me-1"></i>Setup Required</span>
            <?php endif; ?>
        </div>

        <div class="alert alert-info small d-flex align-items-start gap-2" role="alert">
            <i class="bi bi-shield-check fs-5 mt-1"></i>
            <div>
                <strong>Non-Destructive Guarantee:</strong> This installer only uses
                <code>CREATE DATABASE IF NOT EXISTS</code>, <code>CREATE TABLE IF NOT EXISTS</code>, and
                <code>INSERT IGNORE</code>. It never drops or overwrites existing databases, tables, or users.
            </div>
        </div>

        <?php if (!$isFullyInstalled && $status['error'] !== null && empty($errors)): ?>
            <div class="alert alert-warning small" role="alert">
                <div class="fw-semibold mb-1">
                    <i class="bi bi-plug me-1"></i>Current Configuration Status:
                </div>
                <div><?= e($status['error']) ?></div>
                <?php if ($localConfigExists): ?>
                    <div class="mt-1 text-muted">
                        An existing <code>config/config.local.php</code> file is present. Enter the working MySQL credentials for this machine below and check
                        <strong>Update existing config/config.local.php</strong> if you want the installer to update it.
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach (get_flashes() as $flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?> small" role="alert"><?= e($flash['message']) ?></div>
        <?php endforeach; ?>

        <?php foreach ($errors as $err): ?>
            <div class="alert alert-danger small" role="alert">
                <i class="bi bi-exclamation-octagon-fill me-2"></i><?= e($err) ?>
            </div>
        <?php endforeach; ?>

        <?php foreach ($successMessages as $msg): ?>
            <div class="alert alert-success small" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i><?= e($msg) ?>
            </div>
        <?php endforeach; ?>

        <?php if (!empty($createdDemoInfo)): ?>
            <div class="alert alert-warning small" role="alert">
                <strong>One-Time Demo Account Passwords (save these now):</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($createdDemoInfo as $demo): ?>
                        <li>
                            <strong><?= e($demo['role']) ?>:</strong>
                            username <code><?= e($demo['username']) ?></code> &middot;
                            password <code><?= e($demo['password']) ?></code>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Environment Readiness -->
        <h2 class="h6 fw-bold text-uppercase text-muted mb-2">1. Environment Checks</h2>
        <div class="row g-2 mb-4">
            <?php foreach ($envChecks as $label => $passed): ?>
                <div class="col-6 col-md-4">
                    <div class="border rounded p-2 d-flex align-items-center justify-content-between bg-light small">
                        <span><?= e($label) ?></span>
                        <?php if ($passed): ?>
                            <span class="badge bg-success"><i class="bi bi-check-lg"></i></span>
                        <?php else: ?>
                            <span class="badge bg-danger"><i class="bi bi-x-lg"></i></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($setupLocked): ?>
            <div class="card border-success mb-4">
                <div class="card-body">
                    <h2 class="h6 fw-bold text-success mb-2">
                        <i class="bi bi-lock-fill me-1"></i>Installation Complete &amp; Protected
                    </h2>
                    <p class="small text-muted mb-3">
                        Database <code><?= e(DB_NAME) ?></code> is connected, all required tables are present,
                        and a System Admin account is configured. Setup modifications are locked unless signed in as System Admin.
                    </p>
                    <a href="<?= e(url('login.php')) ?>" class="btn btn-primary">
                        <i class="bi bi-box-arrow-in-right me-2"></i>Proceed to Portal Sign In
                    </a>
                </div>
            </div>
        <?php elseif ($isFullyInstalled && $loggedInAdmin): ?>
            <div class="card border-primary mb-4">
                <div class="card-body">
                    <h2 class="h6 fw-bold mb-2">System Admin Schema Verification</h2>
                    <p class="small text-muted mb-3">
                        Signed in as System Admin. You can safely re-verify <code>database/schema.sql</code> without altering existing records.
                        For versioned incremental updates, run the CLI migration runner from the project directory:
                        <code>php database/migrate.php status</code> / <code>php database/migrate.php migrate</code>.
                    </p>
                    <div class="d-flex flex-wrap gap-2">
                        <form method="post" action="<?= e(url('setup.php')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="verify_only">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="bi bi-check2-all me-1"></i>Verify Schema Non-Destructively
                            </button>
                        </form>
                        <a href="<?= e(url('dashboards/admin.php')) ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left me-1"></i>Back to Admin Dashboard
                        </a>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('setup.php')) ?>" class="needs-validation" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="install">

                <h2 class="h6 fw-bold text-uppercase text-muted mb-3">2. MySQL Database Configuration (PDO)</h2>
                <div class="row g-3 mb-4">
                    <div class="col-md-5">
                        <label for="db_host" class="form-label small fw-semibold">MySQL Host</label>
                        <input type="text" class="form-control" id="db_host" name="db_host" value="<?= e($form['db_host']) ?>" required>
                        <div class="invalid-feedback">Please enter the MySQL host (e.g. 127.0.0.1).</div>
                    </div>
                    <div class="col-md-2">
                        <label for="db_port" class="form-label small fw-semibold">Port</label>
                        <input type="text" class="form-control" id="db_port" name="db_port" value="<?= e($form['db_port']) ?>" pattern="\d{1,5}" required>
                        <div class="invalid-feedback">Enter a valid port (e.g. 3306).</div>
                    </div>
                    <div class="col-md-5">
                        <label for="db_name" class="form-label small fw-semibold">Database Name</label>
                        <input type="text" class="form-control" id="db_name" name="db_name" value="<?= e($form['db_name']) ?>" pattern="[a-zA-Z0-9_]{1,64}" required>
                        <div class="invalid-feedback">Use letters, numbers, and underscores only (max 64 chars).</div>
                    </div>
                    <div class="col-md-6">
                        <label for="db_user" class="form-label small fw-semibold">Database Username</label>
                        <input type="text" class="form-control" id="db_user" name="db_user" value="<?= e($form['db_user']) ?>" required>
                        <div class="invalid-feedback">Please enter the MySQL username (e.g. root).</div>
                    </div>
                    <div class="col-md-6">
                        <label for="db_pass" class="form-label small fw-semibold">Database Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="db_pass" name="db_pass" placeholder="Leave blank for default XAMPP root">
                            <button type="button" class="btn btn-outline-secondary" data-toggle-password="db_pass" aria-label="Toggle database password visibility">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="save_config" name="save_config" <?= $form['save_config'] ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="save_config">
                                <?php if ($localConfigExists): ?>
                                    Update existing <code>config/config.local.php</code> with these working credentials
                                <?php else: ?>
                                    Save credentials to <code>config/config.local.php</code>
                                <?php endif; ?>
                            </label>
                        </div>
                    </div>
                </div>

                <?php if (!$status['admin_exists']): ?>
                    <h2 class="h6 fw-bold text-uppercase text-muted mb-3">3. Initial System Admin Account</h2>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="admin_name" class="form-label small fw-semibold">Full Name</label>
                            <input type="text" class="form-control" id="admin_name" name="admin_name" value="<?= e($form['admin_name']) ?>" placeholder="Practice Administrator" required>
                            <div class="invalid-feedback">Please enter the administrator's full name.</div>
                        </div>
                        <div class="col-md-4">
                            <label for="admin_username" class="form-label small fw-semibold">Username</label>
                            <input type="text" class="form-control" id="admin_username" name="admin_username" value="<?= e($form['admin_username']) ?>" pattern="[a-zA-Z0-9._-]{3,50}" required>
                            <div class="invalid-feedback">Username must be 3-50 chars (letters, numbers, ., _, -).</div>
                        </div>
                        <div class="col-md-4">
                            <label for="admin_email" class="form-label small fw-semibold">Email</label>
                            <input type="email" class="form-control" id="admin_email" name="admin_email" value="<?= e($form['admin_email']) ?>" placeholder="admin@clinic.local" required>
                            <div class="invalid-feedback">Please provide a valid email address.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="admin_password" class="form-label small fw-semibold">Password (min 8 chars, letter + number)</label>
                            <div class="input-group">
                                <input type="password" class="form-control" id="admin_password" name="admin_password" minlength="8" required>
                                <button type="button" class="btn btn-outline-secondary" data-toggle-password="admin_password" aria-label="Toggle admin password visibility">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <div class="invalid-feedback">Password must be at least 8 characters long.</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="admin_password_confirm" class="form-label small fw-semibold">Confirm Password</label>
                            <div class="input-group">
                                <input type="password" class="form-control" id="admin_password_confirm" name="admin_password_confirm" data-match-target="admin_password" minlength="8" required>
                                <button type="button" class="btn btn-outline-secondary" data-toggle-password="admin_password_confirm" aria-label="Toggle confirm password visibility">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <div class="invalid-feedback">Please enter a matching confirmation password.</div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" id="seed_demo" name="seed_demo" <?= $form['seed_demo'] ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="seed_demo">
                        Optionally create sample <strong>Doctor</strong> (<code>doctor.demo</code>) and <strong>Receptionist</strong> (<code>reception.demo</code>) accounts with generated passwords (skips if already present).
                    </label>
                </div>

                <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
                    <button type="submit" class="btn btn-primary px-4 fw-semibold">
                        <i class="bi bi-play-circle me-2"></i>Run Non-Destructive Setup
                    </button>
                    <?php if ($isFullyInstalled): ?>
                        <a href="<?= e(url('login.php')) ?>" class="btn btn-outline-success">
                            <i class="bi bi-box-arrow-in-right me-1"></i>Go to Sign In
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
