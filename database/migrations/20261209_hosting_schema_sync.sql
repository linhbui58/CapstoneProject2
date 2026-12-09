-- Apply once to the selected hosting database after taking a database backup.
-- Adds only schema present in the local dump but missing from the hosting dump.
-- Does not insert, update, or delete application records.

ALTER TABLE `campaigns`
    ADD COLUMN `location_name` VARCHAR(200) NULL,
    ADD COLUMN `latitude` DECIMAL(10,7) NULL,
    ADD COLUMN `longitude` DECIMAL(10,7) NULL;

ALTER TABLE `donor_profiles`
    ADD COLUMN `public_profile_visible` TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN `public_display_name` VARCHAR(100) NULL;

CREATE TABLE IF NOT EXISTS `campaign_ai_plans` (
    `campaign_id` INT NOT NULL PRIMARY KEY,
    `target_audience` TEXT NOT NULL,
    `timeline` TEXT NOT NULL,
    `milestones` TEXT NOT NULL,
    `marketing_plan` TEXT NOT NULL,
    `review_status` ENUM('draft', 'pending_review', 'approved', 'changes_requested') NOT NULL DEFAULT 'draft',
    `created_by` INT NOT NULL,
    `reviewed_by` INT NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_campaign_ai_plans_review_status` (`review_status`),
    CONSTRAINT `fk_campaign_ai_plans_campaign`
        FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_campaign_ai_plans_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_campaign_ai_plans_reviewed_by`
        FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `donor_id` INT NULL,
    `transaction_id` INT NULL,
    `recipient_email` VARCHAR(150) NOT NULL,
    `email_type` VARCHAR(30) NOT NULL DEFAULT 'thank_you',
    `status` ENUM('sent', 'failed') NOT NULL,
    `error_message` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_email_logs_status` (`status`),
    INDEX `idx_email_logs_donor` (`donor_id`),
    CONSTRAINT `fk_email_logs_donor`
        FOREIGN KEY (`donor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_email_logs_transaction`
        FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fund_audit_documents` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `campaign_id` INT NOT NULL,
    `fund_allocation_id` INT NULL,
    `disbursement_request_id` INT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `ocr_status` ENUM('completed', 'unavailable', 'failed', 'manual') NOT NULL DEFAULT 'manual',
    `ocr_raw_text` MEDIUMTEXT NULL,
    `extracted_amount` DECIMAL(15,2) NULL,
    `extracted_date` DATE NULL,
    `extracted_vendor` VARCHAR(200) NULL,
    `extracted_description` TEXT NULL,
    `amount_mismatch_flag` TINYINT(1) NOT NULL DEFAULT 0,
    `over_budget_flag` TINYINT(1) NOT NULL DEFAULT 0,
    `audit_notes` TEXT NULL,
    `verification_status` ENUM('pending_review', 'confirmed', 'flagged', 'rejected') NOT NULL DEFAULT 'pending_review',
    `uploaded_by` INT NOT NULL,
    `reviewed_by` INT NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_fad_campaign` (`campaign_id`),
    INDEX `idx_fad_allocation` (`fund_allocation_id`),
    INDEX `idx_fad_disbursement` (`disbursement_request_id`),
    INDEX `idx_fad_status` (`verification_status`),
    CONSTRAINT `fk_fad_campaign`
        FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fad_allocation`
        FOREIGN KEY (`fund_allocation_id`) REFERENCES `fund_allocations` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_fad_disbursement`
        FOREIGN KEY (`disbursement_request_id`) REFERENCES `disbursement_requests` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_fad_uploaded_by`
        FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_fad_reviewed_by`
        FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
