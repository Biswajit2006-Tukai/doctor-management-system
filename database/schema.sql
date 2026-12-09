-- ============================================================================
-- Doctor Practice Management System - Database Schema
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (XAMPP)
-- Non-destructive: Uses CREATE TABLE IF NOT EXISTS only. Never drops data.
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

-- ----------------------------------------------------------------------------
-- 1. Roles
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
    `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(50) NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_roles_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Users
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `role_id` TINYINT UNSIGNED NOT NULL,
    `full_name` VARCHAR(120) NOT NULL,
    `username` VARCHAR(60) NOT NULL,
    `email` VARCHAR(150) NOT NULL,
    `phone` VARCHAR(30) NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `status` ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
    `last_login_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_users_username` (`username`),
    UNIQUE KEY `uk_users_email` (`email`),
    KEY `idx_users_role_status` (`role_id`, `status`),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Doctors (Extended profile for users with Doctor role)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `doctors` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `specialization` VARCHAR(120) NOT NULL DEFAULT 'General Practice',
    `license_number` VARCHAR(80) NOT NULL,
    `qualification` VARCHAR(150) NULL,
    `experience_years` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `consultation_fee` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `follow_up_fee` DECIMAL(10, 2) NULL DEFAULT NULL,
    `room_number` VARCHAR(30) NULL,
    `bio` TEXT NULL,
    `signature_text` VARCHAR(150) NULL,
    `is_available` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_doctors_user` (`user_id`),
    UNIQUE KEY `uk_doctors_license` (`license_number`),
    CONSTRAINT `fk_doctors_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Doctor Weekly Schedules
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_schedules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `doctor_id` INT UNSIGNED NOT NULL,
    `day_of_week` TINYINT UNSIGNED NOT NULL COMMENT '0=Sunday .. 6=Saturday',
    `start_time` TIME NOT NULL,
    `end_time` TIME NOT NULL,
    `slot_duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_schedules_doctor_day` (`doctor_id`, `day_of_week`),
    CONSTRAINT `fk_schedules_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Patients
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `patients` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `patient_code` VARCHAR(30) NOT NULL,
    `first_name` VARCHAR(80) NOT NULL,
    `last_name` VARCHAR(80) NOT NULL,
    `date_of_birth` DATE NULL,
    `gender` ENUM('male', 'female', 'other') NOT NULL DEFAULT 'other',
    `blood_group` VARCHAR(10) NULL,
    `phone` VARCHAR(30) NOT NULL,
    `email` VARCHAR(150) NULL,
    `address` VARCHAR(255) NULL,
    `emergency_contact_name` VARCHAR(120) NULL,
    `emergency_contact_phone` VARCHAR(30) NULL,
    `allergies` TEXT NULL,
    `medical_history_notes` TEXT NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_patients_code` (`patient_code`),
    KEY `idx_patients_name` (`last_name`, `first_name`),
    KEY `idx_patients_phone` (`phone`),
    KEY `idx_patients_created_by` (`created_by`),
    CONSTRAINT `fk_patients_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Appointments
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `appointments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `appointment_number` VARCHAR(30) NOT NULL,
    `patient_id` INT UNSIGNED NOT NULL,
    `doctor_id` INT UNSIGNED NOT NULL,
    `scheduled_by` INT UNSIGNED NULL,
    `appointment_date` DATE NOT NULL,
    `appointment_time` TIME NOT NULL,
    `slot_lock` VARCHAR(64) NULL,
    `duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    `visit_type` ENUM('new_visit', 'follow_up', 'emergency', 'checkup') NOT NULL DEFAULT 'new_visit',
    `is_walk_in` TINYINT(1) NOT NULL DEFAULT 0,
    `token_number` INT UNSIGNED NULL,
    `token_code` VARCHAR(20) NULL,
    `status` ENUM('scheduled', 'confirmed', 'arrived', 'waiting', 'in_consultation', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show') NOT NULL DEFAULT 'scheduled',
    `reason` VARCHAR(255) NULL,
    `notes` TEXT NULL,
    `arrived_at` DATETIME NULL,
    `consultation_started_at` DATETIME NULL,
    `completed_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_appointments_number` (`appointment_number`),
    UNIQUE KEY `uk_appointments_doctor_slot` (`doctor_id`, `slot_lock`),
    UNIQUE KEY `uk_appointments_doctor_date_token` (`doctor_id`, `appointment_date`, `token_number`),
    KEY `idx_appointments_date_doctor` (`appointment_date`, `doctor_id`, `status`),
    KEY `idx_appointments_date_walkin` (`appointment_date`, `is_walk_in`, `token_number`),
    KEY `idx_appointments_patient` (`patient_id`),
    KEY `idx_appointments_scheduled_by` (`scheduled_by`),
    CONSTRAINT `fk_appointments_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_appointments_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_appointments_scheduled_by` FOREIGN KEY (`scheduled_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. Consultations / Clinical Visits
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `consultations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `consultation_number` VARCHAR(30) NULL,
    `appointment_id` INT UNSIGNED NULL,
    `patient_id` INT UNSIGNED NOT NULL,
    `doctor_id` INT UNSIGNED NOT NULL,
    `chief_complaint` VARCHAR(255) NOT NULL,
    `symptoms` TEXT NULL,
    `vitals_bp` VARCHAR(20) NULL,
    `vitals_temp` VARCHAR(20) NULL,
    `vitals_pulse` VARCHAR(20) NULL,
    `vitals_weight` VARCHAR(20) NULL,
    `examination_notes` TEXT NULL,
    `diagnosis` TEXT NOT NULL,
    `treatment_plan` TEXT NULL,
    `clinical_notes` TEXT NULL,
    `follow_up_date` DATE NULL,
    `status` ENUM('in_progress', 'completed') NOT NULL DEFAULT 'in_progress',
    `completed_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_consultations_number` (`consultation_number`),
    UNIQUE KEY `uk_consultations_appointment` (`appointment_id`),
    KEY `idx_consultations_patient` (`patient_id`),
    KEY `idx_consultations_doctor` (`doctor_id`),
    KEY `idx_consultations_status` (`status`),
    CONSTRAINT `fk_consultations_appointment` FOREIGN KEY (`appointment_id`) REFERENCES `appointments` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_consultations_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_consultations_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. Prescriptions
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `prescriptions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `consultation_id` INT UNSIGNED NULL,
    `patient_id` INT UNSIGNED NOT NULL,
    `doctor_id` INT UNSIGNED NOT NULL,
    `prescription_number` VARCHAR(30) NOT NULL,
    `diagnosis_summary` VARCHAR(255) NULL,
    `follow_up_date` DATE NULL,
    `notes` TEXT NULL,
    `doctor_signature` VARCHAR(150) NULL,
    `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_prescriptions_number` (`prescription_number`),
    KEY `idx_prescriptions_consultation` (`consultation_id`),
    KEY `idx_prescriptions_patient` (`patient_id`),
    KEY `idx_prescriptions_doctor` (`doctor_id`),
    CONSTRAINT `fk_prescriptions_consultation` FOREIGN KEY (`consultation_id`) REFERENCES `consultations` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_prescriptions_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_prescriptions_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Prescription Items
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `prescription_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `prescription_id` INT UNSIGNED NOT NULL,
    `medication_name` VARCHAR(150) NOT NULL,
    `strength` VARCHAR(60) NULL,
    `dosage` VARCHAR(80) NOT NULL,
    `frequency` VARCHAR(80) NOT NULL,
    `duration` VARCHAR(80) NOT NULL,
    `quantity` VARCHAR(40) NULL,
    `food_instruction` VARCHAR(40) NULL DEFAULT 'after_food',
    `instructions` VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_prescription_items_rx` (`prescription_id`),
    CONSTRAINT `fk_prescription_items_rx` FOREIGN KEY (`prescription_id`) REFERENCES `prescriptions` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9b. Doctor Medicine Library (Per-Doctor Reusable Templates)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_medicine_library` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. Invoices / Billing
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoices` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `invoice_number` VARCHAR(30) NOT NULL,
    `patient_id` INT UNSIGNED NOT NULL,
    `appointment_id` INT UNSIGNED NULL,
    `active_appointment_lock` INT UNSIGNED NULL,
    `doctor_id` INT UNSIGNED NULL,
    `consultation_id` INT UNSIGNED NULL,
    `issued_by` INT UNSIGNED NULL,
    `subtotal` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `discount_amount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `tax_amount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `total_amount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `paid_amount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `payment_status` ENUM('unpaid', 'partial', 'paid', 'void') NOT NULL DEFAULT 'unpaid',
    `payment_method` ENUM('cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other') NULL,
    `upi_reference` VARCHAR(100) NULL,
    `paid_at` DATETIME NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_invoices_number` (`invoice_number`),
    UNIQUE KEY `uk_invoices_active_appointment` (`active_appointment_lock`),
    KEY `idx_invoices_patient` (`patient_id`),
    KEY `idx_invoices_appointment` (`appointment_id`),
    KEY `idx_invoices_doctor` (`doctor_id`),
    KEY `idx_invoices_consultation` (`consultation_id`),
    KEY `idx_invoices_status` (`payment_status`),
    KEY `idx_invoices_issued_by` (`issued_by`),
    CONSTRAINT `fk_invoices_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_invoices_appointment` FOREIGN KEY (`appointment_id`) REFERENCES `appointments` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_invoices_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_invoices_consultation` FOREIGN KEY (`consultation_id`) REFERENCES `consultations` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_invoices_issued_by` FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. Invoice Line Items
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoice_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `invoice_id` INT UNSIGNED NOT NULL,
    `item_type` ENUM('consultation', 'follow_up', 'procedure', 'lab', 'medication', 'other') NOT NULL DEFAULT 'other',
    `description` VARCHAR(200) NOT NULL,
    `quantity` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `unit_price` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (`id`),
    KEY `idx_invoice_items_invoice` (`invoice_id`),
    CONSTRAINT `fk_invoice_items_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11b. Invoice Payments (Cash / UPI / Receipt Ledger)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoice_payments` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. Audit Logs
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NULL,
    `action` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(80) NULL,
    `entity_id` INT UNSIGNED NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_user` (`user_id`),
    KEY `idx_audit_action` (`action`),
    KEY `idx_audit_created` (`created_at`),
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. Login Attempts (Brute-force protection)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `identifier` VARCHAR(150) NOT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `attempted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `success` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_login_attempts_lookup` (`identifier`, `ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. Schema Migrations (CLI Migration Tracking)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `migration_name` VARCHAR(190) NOT NULL,
    `batch` INT UNSIGNED NOT NULL DEFAULT 1,
    `checksum` CHAR(64) NOT NULL,
    `executed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_schema_migrations_name` (`migration_name`),
    KEY `idx_schema_migrations_batch` (`batch`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Default Roles Seed (Non-destructive)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `roles` (`slug`, `name`, `description`) VALUES
    ('system_admin', 'System Admin', 'Full system configuration, user & role management, and audit oversight.'),
    ('doctor', 'Doctor', 'Clinical queue, patient consultations, medical records, and prescriptions.'),
    ('receptionist', 'Receptionist', 'Front-desk patient registration, appointment scheduling, check-in, and billing.');
