<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Checks whether a column exists on a table in the active schema.
 */
function schema_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return ((int) $stmt->fetchColumn()) > 0;
}

/**
 * Checks whether an index exists on a table in the active schema.
 */
function schema_index_exists(PDO $pdo, string $table, string $indexName): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $stmt->execute([$table, $indexName]);
    return ((int) $stmt->fetchColumn()) > 0;
}

/**
 * Non-destructively ensures Phase 2 columns and unique constraints exist.
 *
 * @return array<int, string> List of applied alterations.
 */
function ensure_phase2_schema(PDO $pdo): array
{
    $applied = [];

    // 1. doctors.experience_years
    if (!schema_column_exists($pdo, 'doctors', 'experience_years')) {
        $pdo->exec(
            'ALTER TABLE `doctors`
             ADD COLUMN `experience_years` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `qualification`'
        );
        $applied[] = 'Added doctors.experience_years';
    }

    // 2. appointments Phase 2 columns
    if (!schema_column_exists($pdo, 'appointments', 'slot_lock')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `slot_lock` VARCHAR(64) NULL AFTER `appointment_time`'
        );
        $applied[] = 'Added appointments.slot_lock';
    }

    if (!schema_column_exists($pdo, 'appointments', 'is_walk_in')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `is_walk_in` TINYINT(1) NOT NULL DEFAULT 0 AFTER `visit_type`'
        );
        $applied[] = 'Added appointments.is_walk_in';
    }

    if (!schema_column_exists($pdo, 'appointments', 'token_number')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `token_number` INT UNSIGNED NULL AFTER `is_walk_in`'
        );
        $applied[] = 'Added appointments.token_number';
    }

    if (!schema_column_exists($pdo, 'appointments', 'token_code')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `token_code` VARCHAR(20) NULL AFTER `token_number`'
        );
        $applied[] = 'Added appointments.token_code';
    }

    if (!schema_column_exists($pdo, 'appointments', 'arrived_at')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `arrived_at` DATETIME NULL AFTER `notes`'
        );
        $applied[] = 'Added appointments.arrived_at';
    }

    if (!schema_column_exists($pdo, 'appointments', 'consultation_started_at')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `consultation_started_at` DATETIME NULL AFTER `arrived_at`'
        );
        $applied[] = 'Added appointments.consultation_started_at';
    }

    if (!schema_column_exists($pdo, 'appointments', 'completed_at')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD COLUMN `completed_at` DATETIME NULL AFTER `consultation_started_at`'
        );
        $applied[] = 'Added appointments.completed_at';
    }

    // 3. Expand appointments.status ENUM non-destructively to support Phase 2 statuses
    $colStmt = $pdo->prepare(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'status'"
    );
    $colStmt->execute();
    $colType = (string) $colStmt->fetchColumn();
    if ($colType !== '' && (!str_contains($colType, "'confirmed'") || !str_contains($colType, "'waiting'") || !str_contains($colType, "'in_consultation'"))) {
        $pdo->exec(
            "ALTER TABLE `appointments`
             MODIFY COLUMN `status` ENUM('scheduled','confirmed','arrived','waiting','in_consultation','checked_in','in_progress','completed','cancelled','no_show') NOT NULL DEFAULT 'scheduled'"
        );
        $applied[] = 'Expanded appointments.status ENUM';
    }

    // 4. Backfill slot_lock for any existing non-walk-in active appointments that lack one
    $pdo->exec(
        "UPDATE `appointments`
         SET `slot_lock` = CONCAT(`appointment_date`, '_', TIME_FORMAT(`appointment_time`, '%H:%i:%s'))
         WHERE `is_walk_in` = 0
           AND `slot_lock` IS NULL
           AND `status` NOT IN ('cancelled', 'no_show')"
    );

    // 5. Unique constraints & indexes
    if (!schema_index_exists($pdo, 'appointments', 'uk_appointments_doctor_slot')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD UNIQUE KEY `uk_appointments_doctor_slot` (`doctor_id`, `slot_lock`)'
        );
        $applied[] = 'Added unique index uk_appointments_doctor_slot';
    }

    if (!schema_index_exists($pdo, 'appointments', 'uk_appointments_doctor_date_token')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD UNIQUE KEY `uk_appointments_doctor_date_token` (`doctor_id`, `appointment_date`, `token_number`)'
        );
        $applied[] = 'Added unique index uk_appointments_doctor_date_token';
    }

    if (!schema_index_exists($pdo, 'appointments', 'idx_appointments_date_walkin')) {
        $pdo->exec(
            'ALTER TABLE `appointments`
             ADD KEY `idx_appointments_date_walkin` (`appointment_date`, `is_walk_in`, `token_number`)'
        );
        $applied[] = 'Added index idx_appointments_date_walkin';
    }

    // 6. Billing & Reports non-destructive upgrades
    if (!schema_column_exists($pdo, 'doctors', 'follow_up_fee')) {
        $pdo->exec(
            'ALTER TABLE `doctors`
             ADD COLUMN `follow_up_fee` DECIMAL(10, 2) NULL DEFAULT NULL AFTER `consultation_fee`'
        );
        $applied[] = 'Added doctors.follow_up_fee';
    }

    if (!schema_column_exists($pdo, 'invoices', 'active_appointment_lock')) {
        $pdo->exec(
            'ALTER TABLE `invoices`
             ADD COLUMN `active_appointment_lock` INT UNSIGNED NULL AFTER `appointment_id`'
        );
        $applied[] = 'Added invoices.active_appointment_lock';
    }

    if (!schema_column_exists($pdo, 'invoices', 'doctor_id')) {
        $pdo->exec(
            'ALTER TABLE `invoices`
             ADD COLUMN `doctor_id` INT UNSIGNED NULL AFTER `active_appointment_lock`,
             ADD KEY `idx_invoices_doctor` (`doctor_id`),
             ADD CONSTRAINT `fk_invoices_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`) ON UPDATE CASCADE ON DELETE SET NULL'
        );
        $applied[] = 'Added invoices.doctor_id';
    }

    if (!schema_column_exists($pdo, 'invoices', 'consultation_id')) {
        $pdo->exec(
            'ALTER TABLE `invoices`
             ADD COLUMN `consultation_id` INT UNSIGNED NULL AFTER `doctor_id`,
             ADD KEY `idx_invoices_consultation` (`consultation_id`),
             ADD CONSTRAINT `fk_invoices_consultation` FOREIGN KEY (`consultation_id`) REFERENCES `consultations` (`id`) ON UPDATE CASCADE ON DELETE SET NULL'
        );
        $applied[] = 'Added invoices.consultation_id';
    }

    if (!schema_column_exists($pdo, 'invoices', 'upi_reference')) {
        $pdo->exec(
            'ALTER TABLE `invoices`
             ADD COLUMN `upi_reference` VARCHAR(100) NULL AFTER `payment_method`'
        );
        $applied[] = 'Added invoices.upi_reference';
    }

    $pmStmt = $pdo->prepare(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'payment_method'"
    );
    $pmStmt->execute();
    $pmType = (string) $pmStmt->fetchColumn();
    if ($pmType !== '' && !str_contains($pmType, "'upi'")) {
        $pdo->exec(
            "ALTER TABLE `invoices`
             MODIFY COLUMN `payment_method` ENUM('cash','upi','card','bank_transfer','insurance','other') NULL"
        );
        $applied[] = 'Expanded invoices.payment_method ENUM with upi';
    }

    if (!schema_index_exists($pdo, 'invoices', 'uk_invoices_active_appointment')) {
        $pdo->exec(
            'ALTER TABLE `invoices`
             ADD UNIQUE KEY `uk_invoices_active_appointment` (`active_appointment_lock`)'
        );
        $applied[] = 'Added unique index uk_invoices_active_appointment';
    }

    if (!schema_column_exists($pdo, 'invoice_items', 'item_type')) {
        $pdo->exec(
            "ALTER TABLE `invoice_items`
             ADD COLUMN `item_type` ENUM('consultation','follow_up','procedure','lab','medication','other') NOT NULL DEFAULT 'other' AFTER `invoice_id`"
        );
        $applied[] = 'Added invoice_items.item_type';
    }

    $tblStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_payments'"
    );
    $tblStmt->execute();
    if ((int) $tblStmt->fetchColumn() === 0) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `invoice_payments` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `invoice_id` INT UNSIGNED NOT NULL,
                `receipt_number` VARCHAR(32) NOT NULL,
                `amount` DECIMAL(10, 2) NOT NULL,
                `payment_method` ENUM('cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other') NOT NULL DEFAULT 'cash',
                `upi_reference` VARCHAR(100) NULL,
                `idempotency_key` VARCHAR(64) NULL,
                `notes` VARCHAR(255) NULL,
                `received_by` INT UNSIGNED NULL,
                `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_invoice_payments_receipt` (`receipt_number`),
                UNIQUE KEY `uk_invoice_payments_upi_ref` (`upi_reference`),
                UNIQUE KEY `uk_invoice_payments_idempotency` (`idempotency_key`),
                KEY `idx_invoice_payments_invoice` (`invoice_id`),
                KEY `idx_invoice_payments_paid_at` (`paid_at`),
                KEY `idx_invoice_payments_received_by` (`received_by`),
                CONSTRAINT `fk_invoice_payments_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
                    ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT `fk_invoice_payments_user` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`)
                    ON UPDATE CASCADE ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'Created invoice_payments table';
    }

    foreach (ensure_phase3_schema($pdo) as $item) {
        $applied[] = $item;
    }

    return $applied;
}

/**
 * Non-destructively ensures Phase 3 Consultations & Prescriptions columns and constraints exist.
 *
 * @return array<int, string> List of applied alterations.
 */
function ensure_phase3_schema(PDO $pdo): array
{
    $applied = [];

    // 1. doctors.signature_text
    if (!schema_column_exists($pdo, 'doctors', 'signature_text')) {
        $pdo->exec(
            'ALTER TABLE `doctors`
             ADD COLUMN `signature_text` VARCHAR(150) NULL AFTER `bio`'
        );
        $applied[] = 'Added doctors.signature_text';
    }

    // 2. consultations columns
    if (!schema_column_exists($pdo, 'consultations', 'consultation_number')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD COLUMN `consultation_number` VARCHAR(30) NULL AFTER `id`'
        );
        $applied[] = 'Added consultations.consultation_number';
    }

    if (!schema_column_exists($pdo, 'consultations', 'examination_notes')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD COLUMN `examination_notes` TEXT NULL AFTER `vitals_weight`'
        );
        $applied[] = 'Added consultations.examination_notes';
    }

    if (!schema_column_exists($pdo, 'consultations', 'treatment_plan')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD COLUMN `treatment_plan` TEXT NULL AFTER `diagnosis`'
        );
        $applied[] = 'Added consultations.treatment_plan';
    }

    if (!schema_column_exists($pdo, 'consultations', 'status')) {
        $pdo->exec(
            "ALTER TABLE `consultations`
             ADD COLUMN `status` ENUM('in_progress', 'completed') NOT NULL DEFAULT 'in_progress' AFTER `follow_up_date`"
        );
        $applied[] = 'Added consultations.status';
    }

    if (!schema_column_exists($pdo, 'consultations', 'completed_at')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD COLUMN `completed_at` DATETIME NULL AFTER `status`'
        );
        $applied[] = 'Added consultations.completed_at';
    }

    // Backfill consultation_number for any existing rows lacking one
    $pdo->exec(
        "UPDATE `consultations`
         SET `consultation_number` = CONCAT('CON-', DATE_FORMAT(`created_at`, '%Y%m%d'), '-', LPAD(`id`, 4, '0'))
         WHERE `consultation_number` IS NULL OR `consultation_number` = ''"
    );

    if (!schema_index_exists($pdo, 'consultations', 'uk_consultations_number')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD UNIQUE KEY `uk_consultations_number` (`consultation_number`)'
        );
        $applied[] = 'Added unique index uk_consultations_number';
    }

    if (!schema_index_exists($pdo, 'consultations', 'idx_consultations_status')) {
        $pdo->exec(
            'ALTER TABLE `consultations`
             ADD KEY `idx_consultations_status` (`status`)'
        );
        $applied[] = 'Added index idx_consultations_status';
    }

    // 3. prescriptions: make consultation_id nullable & add clinical metadata
    $rxConsStmt = $pdo->prepare(
        "SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'consultation_id'"
    );
    $rxConsStmt->execute();
    if (strtoupper((string) $rxConsStmt->fetchColumn()) === 'NO') {
        $pdo->exec(
            'ALTER TABLE `prescriptions`
             MODIFY COLUMN `consultation_id` INT UNSIGNED NULL'
        );
        $applied[] = 'Made prescriptions.consultation_id nullable';
    }

    if (!schema_column_exists($pdo, 'prescriptions', 'diagnosis_summary')) {
        $pdo->exec(
            'ALTER TABLE `prescriptions`
             ADD COLUMN `diagnosis_summary` VARCHAR(255) NULL AFTER `prescription_number`'
        );
        $applied[] = 'Added prescriptions.diagnosis_summary';
    }

    if (!schema_column_exists($pdo, 'prescriptions', 'follow_up_date')) {
        $pdo->exec(
            'ALTER TABLE `prescriptions`
             ADD COLUMN `follow_up_date` DATE NULL AFTER `diagnosis_summary`'
        );
        $applied[] = 'Added prescriptions.follow_up_date';
    }

    if (!schema_column_exists($pdo, 'prescriptions', 'doctor_signature')) {
        $pdo->exec(
            'ALTER TABLE `prescriptions`
             ADD COLUMN `doctor_signature` VARCHAR(150) NULL AFTER `notes`'
        );
        $applied[] = 'Added prescriptions.doctor_signature';
    }

    if (!schema_column_exists($pdo, 'prescriptions', 'updated_at')) {
        $pdo->exec(
            'ALTER TABLE `prescriptions`
             ADD COLUMN `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`'
        );
        $applied[] = 'Added prescriptions.updated_at';
    }

    // 4. prescription_items: strength, quantity & food_instruction
    if (!schema_column_exists($pdo, 'prescription_items', 'strength')) {
        $pdo->exec(
            'ALTER TABLE `prescription_items`
             ADD COLUMN `strength` VARCHAR(60) NULL AFTER `medication_name`'
        );
        $applied[] = 'Added prescription_items.strength';
    }

    if (!schema_column_exists($pdo, 'prescription_items', 'quantity')) {
        $pdo->exec(
            'ALTER TABLE `prescription_items`
             ADD COLUMN `quantity` VARCHAR(40) NULL AFTER `duration`'
        );
        $applied[] = 'Added prescription_items.quantity';
    }

    if (!schema_column_exists($pdo, 'prescription_items', 'food_instruction')) {
        $pdo->exec(
            "ALTER TABLE `prescription_items`
             ADD COLUMN `food_instruction` VARCHAR(40) NULL DEFAULT 'after_food' AFTER `quantity`"
        );
        $applied[] = 'Added prescription_items.food_instruction';
    }

    // 5. doctor_medicine_library table
    $medLibStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'doctor_medicine_library'"
    );
    $medLibStmt->execute();
    if ((int) $medLibStmt->fetchColumn() === 0) {
        $pdo->exec(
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
        $applied[] = 'Created doctor_medicine_library table';
    }

    return $applied;
}
