<?php
declare(strict_types=1);

/**
 * Migration: 0007_billing_reporting_indexes.php
 * Module: Billing & Revenue Reports
 *
 * Adds non-destructive reporting and patient-billing lookup indexes on invoices.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if (!$runner->tableExists('invoices')) {
        return;
    }

    $runner->addIndexIfMissing('invoices', 'idx_invoices_created_at', '`created_at`');
    $runner->addIndexIfMissing('invoices', 'idx_invoices_patient_status', '`patient_id`, `payment_status`');
};
