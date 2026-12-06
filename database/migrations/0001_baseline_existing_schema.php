<?php
declare(strict_types=1);

/**
 * Migration: 0001_baseline_existing_schema.php
 *
 * Non-destructive baseline for existing doctor_practice_db schema.
 * - Never recreates or alters existing populated tables destructively.
 * - Only ensures core baseline tables exist via CREATE TABLE IF NOT EXISTS
 *   if run against an uninitialized schema.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    $coreTables = [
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

    $allExist = true;
    foreach ($coreTables as $tbl) {
        if (!$runner->tableExists($tbl)) {
            $allExist = false;
            break;
        }
    }

    if ($allExist) {
        // Existing database already contains all baseline tables; preserve 100% as-is.
        return;
    }

    $schemaFile = dirname(__DIR__) . '/schema.sql';
    if (!is_file($schemaFile)) {
        throw new RuntimeException('Baseline schema.sql not found.');
    }

    $sql = (string) file_get_contents($schemaFile);
    $runner->execSafeSql($sql);
};
