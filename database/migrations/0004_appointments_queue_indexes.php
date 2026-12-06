<?php
declare(strict_types=1);

/**
 * Migration: 0004_appointments_queue_indexes.php
 * Module: Appointments & Reception Queue
 *
 * Adds non-destructive queue/status lookup indexes for fast reception and doctor queue filtering.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if (!$runner->tableExists('appointments')) {
        return;
    }

    $runner->addIndexIfMissing('appointments', 'idx_appointments_status_date', '`status`, `appointment_date`');
    $runner->addIndexIfMissing('appointments', 'idx_appointments_token_code', '`token_code`');
};
