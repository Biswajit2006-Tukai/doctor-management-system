<?php
declare(strict_types=1);

/**
 * Migration: 0009_date_filter_performance_indexes.php
 * Module: Global Date Range Filtering & Pagination
 *
 * Adds non-destructive B-tree indexes supporting half-open datetime/date
 * range scans across Audit Logs, Appointments, Consultations, Prescriptions,
 * Billing Invoices, Payments, and Patient registrations.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if ($runner->tableExists('audit_logs')) {
        $runner->addIndexIfMissing('audit_logs', 'idx_audit_action_created', '`action`, `created_at`');
        $runner->addIndexIfMissing('audit_logs', 'idx_audit_user_created', '`user_id`, `created_at`');
    }

    if ($runner->tableExists('appointments')) {
        $runner->addIndexIfMissing('appointments', 'idx_appointments_patient_date', '`patient_id`, `appointment_date`');
    }

    if ($runner->tableExists('consultations')) {
        $runner->addIndexIfMissing('consultations', 'idx_consultations_created_at', '`created_at`');
        $runner->addIndexIfMissing('consultations', 'idx_consultations_patient_created', '`patient_id`, `created_at`');
    }

    if ($runner->tableExists('prescriptions')) {
        $runner->addIndexIfMissing('prescriptions', 'idx_prescriptions_issued_at', '`issued_at`');
        $runner->addIndexIfMissing('prescriptions', 'idx_prescriptions_patient_issued', '`patient_id`, `issued_at`');
    }

    if ($runner->tableExists('invoices')) {
        $runner->addIndexIfMissing('invoices', 'idx_invoices_paid_at', '`paid_at`');
        $runner->addIndexIfMissing('invoices', 'idx_invoices_status_created', '`payment_status`, `created_at`');
    }

    if ($runner->tableExists('invoice_payments')) {
        $runner->addIndexIfMissing('invoice_payments', 'idx_invoice_payments_method_paid', '`payment_method`, `paid_at`');
    }

    if ($runner->tableExists('patients')) {
        $runner->addIndexIfMissing('patients', 'idx_patients_created_at', '`created_at`');
    }
};
