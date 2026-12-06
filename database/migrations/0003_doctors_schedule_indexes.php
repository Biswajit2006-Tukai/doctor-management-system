<?php
declare(strict_types=1);

/**
 * Migration: 0003_doctors_schedule_indexes.php
 * Module: Doctor Management
 *
 * Adds non-destructive availability & schedule lookup indexes and ensures signature_text column.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    if ($runner->tableExists('doctors')) {
        $runner->addColumnIfMissing('doctors', 'experience_years', 'TINYINT UNSIGNED NOT NULL DEFAULT 0', 'qualification');
        $runner->addColumnIfMissing('doctors', 'follow_up_fee', 'DECIMAL(10, 2) NULL DEFAULT NULL', 'consultation_fee');
        $runner->addColumnIfMissing('doctors', 'signature_text', 'VARCHAR(150) NULL', 'bio');
        $runner->addIndexIfMissing('doctors', 'idx_doctors_available_spec', '`is_available`, `specialization`');
    }

    if ($runner->tableExists('doctor_schedules')) {
        $runner->addIndexIfMissing('doctor_schedules', 'idx_schedules_active', '`doctor_id`, `is_active`, `day_of_week`');
    }
};
