<?php
declare(strict_types=1);

/**
 * Migration: 0005_consultations_clinical_indexes.php
 * Module: Consultations
 *
 * Ensures clinical consultation columns and adds non-destructive history/follow-up indexes.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if (!$runner->tableExists('consultations')) {
        return;
    }

    $runner->addColumnIfMissing('consultations', 'consultation_number', 'VARCHAR(30) NULL', 'id');
    $runner->addColumnIfMissing('consultations', 'examination_notes', 'TEXT NULL', 'vitals_weight');
    $runner->addColumnIfMissing('consultations', 'treatment_plan', 'TEXT NULL', 'diagnosis');
    $runner->addColumnIfMissing('consultations', 'status', "ENUM('in_progress', 'completed') NOT NULL DEFAULT 'in_progress'", 'follow_up_date');
    $runner->addColumnIfMissing('consultations', 'completed_at', 'DATETIME NULL', 'status');

    $runner->addIndexIfMissing('consultations', 'uk_consultations_number', '`consultation_number`', true);
    $runner->addIndexIfMissing('consultations', 'idx_consultations_status', '`status`');
    $runner->addIndexIfMissing('consultations', 'idx_consultations_doctor_created', '`doctor_id`, `created_at`');
    $runner->addIndexIfMissing('consultations', 'idx_consultations_follow_up', '`follow_up_date`');
};
