<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Direct access forbidden. Database migrations must be run from CLI: php database/migrate.php');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once __DIR__ . '/MigrationRunner.php';
require_once __DIR__ . '/migration_status.php';

function print_usage(): void
{
    echo <<<TEXT

MedCore Practice — Safe Database Migration CLI
==============================================
Usage:
  php migrate.php <command> [options]   (inside database/)
  php database/migrate.php <command>    (from project root)

Commands:
  status             Show all migrations, status, checksums, and history
  migrate            Run all pending migrations sequentially (non-destructive)
  pending            List only pending migrations
  history            Show executed migration batch history
  make <name>        Create a new safe PHP migration skeleton in migrations/
  help               Show this help message

Options for 'migrate':
  --dry-run          Preview pending migrations without modifying the database
  --force-checksum   Continue even if an executed migration checksum changed (use with caution)

Safety Rules:
  * Always back up doctor_practice_db with mysqldump before running migrations.
  * Never DROP, TRUNCATE, DELETE, or reset existing database tables/records.

TEXT;
}

function create_migration_scaffold(MigrationRunner $runner, string $rawName): int
{
    $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $rawName), '_'));
    if ($slug === '') {
        fwrite(STDERR, "[ERROR] Provide a valid migration name, e.g.: php migrate.php make add_patient_notes_index\n");
        return 1;
    }

    $dir = $runner->getMigrationsDir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        fwrite(STDERR, "[ERROR] Unable to create migrations directory: $dir\n");
        return 1;
    }

    $existing = $runner->discoverMigrationFiles();
    $maxSeq   = 0;
    foreach ($existing as $file) {
        if (preg_match('/^(\d{4})_/', $file['name'], $m)) {
            $maxSeq = max($maxSeq, (int) $m[1]);
        }
    }

    $nextSeq  = sprintf('%04d', $maxSeq + 1);
    $fileName = $nextSeq . '_' . $slug . '.php';
    $filePath = $dir . DIRECTORY_SEPARATOR . $fileName;

    $template = <<<'PHP'
<?php
declare(strict_types=1);

/**
 * Migration: %s
 *
 * Guidelines:
 * - Only perform additive, non-destructive schema updates.
 * - Never DROP tables, TRUNCATE data, or DELETE existing records.
 * - Use $runner->addColumnIfMissing() / addIndexIfMissing() / tableExists() for safety.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    // Example:
    // $runner->addColumnIfMissing('patients', 'preferred_language', 'VARCHAR(40) NULL', 'address');
    // $runner->addIndexIfMissing('patients', 'idx_patients_preferred_language', '`preferred_language`');
};

PHP;

    if (file_put_contents($filePath, sprintf($template, $fileName), LOCK_EX) === false) {
        fwrite(STDERR, "[ERROR] Could not write migration file: $filePath\n");
        return 1;
    }

    echo "[OK] Created migration template: database/migrations/$fileName\n";
    return 0;
}

$args    = $_SERVER['argv'] ?? [];
$command = strtolower((string) ($args[1] ?? 'status'));
$flags   = array_slice($args, 2);

if ($command === 'help' || $command === '--help' || $command === '-h') {
    print_usage();
    exit(0);
}

try {
    $pdo    = get_db();
    $runner = new MigrationRunner($pdo);

    switch ($command) {
        case 'status':
            exit(print_migration_status_report($runner));

        case 'pending':
            exit(print_migration_status_report($runner, true, false));

        case 'history':
            exit(print_migration_status_report($runner, false, true));

        case 'make':
            $name = (string) ($flags[0] ?? '');
            exit(create_migration_scaffold($runner, $name));

        case 'migrate':
            $dryRun        = in_array('--dry-run', $flags, true);
            $forceChecksum = in_array('--force-checksum', $flags, true);

            echo "\n----------------------------------------------------------------------\n";
            echo " BACKUP REMINDER: Before executing migrations on production/live data,\n";
            echo " take a non-destructive snapshot of '" . DB_NAME . "' using mysqldump:\n";
            echo "   C:\\xampp2\\mysql\\bin\\mysqldump.exe -h 127.0.0.1 -u root -p --single-transaction " . DB_NAME . " > backup.sql\n";
            echo "----------------------------------------------------------------------\n";

            if ($dryRun) {
                echo "[DRY-RUN] Previewing pending migrations (no changes will be applied).\n";
            }

            $res = $runner->migrate($dryRun, $forceChecksum);

            if (!$res['ok']) {
                fwrite(STDERR, "\n[FAILED] " . ($res['error'] ?? 'Migration failed.') . "\n");
                if (!empty($res['executed'])) {
                    fwrite(STDERR, "Migrations completed prior to failure:\n");
                    foreach ($res['executed'] as $ex) {
                        fwrite(STDERR, "  - " . $ex['name'] . " (Batch " . $ex['batch'] . ")\n");
                    }
                }
                exit(1);
            }

            if (empty($res['executed'])) {
                echo "\n[OK] Nothing to migrate. All " . $res['skipped'] . " migration(s) are already up to date.\n\n";
                exit(0);
            }

            echo "\n[OK] " . ($dryRun ? 'Would execute ' : 'Executed ') . count($res['executed']) . " migration(s) in Batch #" . $res['batch'] . ":\n";
            foreach ($res['executed'] as $ex) {
                echo sprintf("  + %-42s (sha256:%s...)\n", $ex['name'], substr((string) $ex['checksum'], 0, 12));
            }
            echo "\n";
            exit(0);

        default:
            fwrite(STDERR, "[ERROR] Unknown command: '$command'\n");
            print_usage();
            exit(1);
    }
} catch (Throwable $e) {
    if (function_exists('app_log_error')) {
        app_log_error('MIGRATE_CLI', $e);
    }
    fwrite(STDERR, "[ERROR] " . $e->getMessage() . PHP_EOL);
    exit(1);
}
