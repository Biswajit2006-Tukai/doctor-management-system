<?php
declare(strict_types=1);

/**
 * Migration: 0006_prescriptions_clinical_indexes.php
 * Module: Prescriptions
 *
 * Ensures electronic prescription columns and adds non-destructive lookup indexes.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if ($runner->tableExists('prescriptions')) {
        $runner->addColumnIfMissing('prescriptions', 'diagnosis_summary', 'VARCHAR(255) NULL', 'prescription_number');
        $runner->addColumnIfMissing('prescriptions', 'follow_up_date', 'DATE NULL', 'diagnosis_summary');
        $runner->addColumnIfMissing('prescriptions', 'doctor_signature', 'VARCHAR(150) NULL', 'notes');
        $runner->addColumnIfMissing('prescriptions', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', 'created_at');

        $runner->addIndexIfMissing('prescriptions', 'idx_prescriptions_doctor_issued', '`doctor_id`, `issued_at`');
    }

    if ($runner->tableExists('prescription_items')) {
        $runner->addColumnIfMissing('prescription_items', 'quantity', 'VARCHAR(40) NULL', 'duration');
        $runner->addColumnIfMissing('prescription_items', 'food_instruction', "VARCHAR(40) NULL DEFAULT 'after_food'", 'quantity');

        $runner->addIndexIfMissing('prescription_items', 'idx_prescription_items_med', '`medication_name`');
    }
};
