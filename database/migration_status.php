<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Direct access forbidden. Run migration status from CLI: php database/migration_status.php');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/MigrationRunner.php';

/**
 * Prints the formatted migration status, pending list, checksum alerts, and batch history.
 */
function print_migration_status_report(MigrationRunner $runner, bool $onlyPending = false, bool $onlyHistory = false): int
{
    $report = $runner->getStatusReport();

    echo "\n======================================================================\n";
    echo " MedCore Practice — Database Migration Status (" . DB_NAME . ")\n";
    echo "======================================================================\n";
    echo " Tracking Table : schema_migrations " . ($report['table_exists'] ? '[PRESENT]' : '[NOT CREATED YET]') . "\n";
    echo " Migrations Dir : " . $runner->getMigrationsDir() . "\n";

    if (!$onlyHistory) {
        $rows = $onlyPending ? $report['pending'] : $report['migrations'];

        echo "\n" . ($onlyPending ? "Pending Migrations:" : "All Discovered Migrations:") . "\n";
        echo str_repeat('-', 70) . "\n";

        if (empty($rows)) {
            echo $onlyPending
                ? "  No pending migrations. Database schema is up to date.\n"
                : "  No migration files found in database/migrations/.\n";
        } else {
            printf("  %-40s %-12s %-7s %-19s\n", 'Migration', 'Status', 'Batch', 'Executed At');
            echo str_repeat('-', 70) . "\n";
            foreach ($rows as $m) {
                $statusLabel = match ($m['status']) {
                    'executed' => 'EXECUTED',
                    'pending'  => 'PENDING',
                    'modified' => 'MODIFIED!',
                    default    => strtoupper((string) $m['status']),
                };
                printf(
                    "  %-40s %-12s %-7s %-19s\n",
                    $m['name'],
                    $statusLabel,
                    $m['batch'] !== null ? (string) $m['batch'] : '-',
                    $m['executed_at'] ?? '-'
                );
            }
        }
    }

    if (!empty($report['modified'])) {
        echo "\n[WARNING] Checksum Mismatch Detected on Executed Migration(s):\n";
        foreach ($report['modified'] as $mod) {
            echo sprintf(
                "  * %s\n    Stored : %s\n    Current: %s\n",
                $mod['name'],
                $mod['stored_checksum'],
                $mod['current_checksum']
            );
        }
    }

    if (!empty($report['missing_files'])) {
        echo "\n[WARNING] Executed Migration Record(s) Whose Files Are Missing:\n";
        foreach ($report['missing_files'] as $mf) {
            echo sprintf("  * %s (Batch %d, executed %s)\n", $mf['name'], $mf['batch'], $mf['executed_at']);
        }
    }

    if (!$onlyPending) {
        echo "\nExecution History:\n";
        echo str_repeat('-', 70) . "\n";
        if (empty($report['history'])) {
            echo "  No migrations have been executed yet.\n";
        } else {
            foreach ($report['history'] as $h) {
                echo sprintf(
                    "  Batch #%-3d | %-38s | %s | sha256:%s...\n",
                    (int) $h['batch'],
                    $h['migration_name'],
                    $h['executed_at'],
                    substr((string) $h['checksum'], 0, 12)
                );
            }
        }
    }

    $executedCount = count($report['migrations']) - count($report['pending']);
    echo "\nSummary: "
        . count($report['migrations']) . " total, "
        . $executedCount . " executed, "
        . count($report['pending']) . " pending, "
        . count($report['modified']) . " modified.\n\n";

    return !empty($report['modified']) ? 2 : 0;
}

// Allow direct CLI invocation: php database/migration_status.php
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    try {
        $pdo    = get_db();
        $runner = new MigrationRunner($pdo);
        $code   = print_migration_status_report($runner);
        exit($code);
    } catch (Throwable $e) {
        fwrite(STDERR, "[ERROR] Could not inspect migration status: " . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
