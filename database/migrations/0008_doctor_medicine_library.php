<?php
declare(strict_types=1);

/**
 * Migration: 0008_doctor_medicine_library.php
 * Module: Prescriptions / Smart Medicine Library
 *
 * Non-destructively creates the per-doctor reusable medicine template library
 * (`doctor_medicine_library`) and adds an optional `strength` snapshot column
 * on `prescription_items`. Never alters or deletes existing prescriptions.
 */
return static function (PDO $pdo, MigrationRunner $runner): void {
    $runner->execSafeSql(
        "CREATE TABLE IF NOT EXISTS `doctor_medicine_library` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `doctor_id` INT UNSIGNED NOT NULL,
            `medicine_name` VARCHAR(150) NOT NULL,
            `strength` VARCHAR(60) NOT NULL DEFAULT '',
            `dosage` VARCHAR(80) NOT NULL,
            `frequency` VARCHAR(80) NOT NULL,
            `duration` VARCHAR(80) NOT NULL,
            `quantity` VARCHAR(40) NULL,
            `food_instruction` VARCHAR(40) NOT NULL DEFAULT 'after_food',
            `special_instructions` VARCHAR(255) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_doctor_med_lib_unique` (`doctor_id`, `medicine_name`, `strength`),
            KEY `idx_doctor_med_lib_search` (`doctor_id`, `medicine_name`),
            CONSTRAINT `fk_doctor_med_lib_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
                ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if ($runner->tableExists('prescription_items')) {
        $runner->addColumnIfMissing('prescription_items', 'strength', 'VARCHAR(60) NULL', 'medication_name');
    }
};
