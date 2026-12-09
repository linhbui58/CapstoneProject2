CREATE TABLE IF NOT EXISTS campaign_ai_plans (
    campaign_id INT NOT NULL PRIMARY KEY,
    target_audience TEXT NOT NULL,
    timeline TEXT NOT NULL,
    milestones TEXT NOT NULL,
    marketing_plan TEXT NOT NULL,
    review_status ENUM('draft', 'pending_review', 'approved', 'changes_requested') NOT NULL DEFAULT 'draft',
    created_by INT NOT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_campaign_ai_plans_review_status (review_status),
    CONSTRAINT fk_campaign_ai_plans_campaign
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_campaign_ai_plans_created_by
        FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT fk_campaign_ai_plans_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
