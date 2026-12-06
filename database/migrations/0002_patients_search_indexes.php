<?php
declare(strict_types=1);

/**
 * Migration: 0002_patients_search_indexes.php
 * Module: Patient Management
 *
 * Adds non-destructive lookup indexes for patient email duplicate checks and gender filtering.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if (!$runner->tableExists('patients')) {
        return;
    }

    $runner->addIndexIfMissing('patients', 'idx_patients_email', '`email`');
    $runner->addIndexIfMissing('patients', 'idx_patients_gender', '`gender`');
};
