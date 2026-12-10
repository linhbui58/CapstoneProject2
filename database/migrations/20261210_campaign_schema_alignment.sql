-- Align campaign map columns and statuses with full_setup.sql.
-- Review any deployment-specific status values before applying this migration.
ALTER TABLE campaigns
    ADD COLUMN IF NOT EXISTS location_name VARCHAR(200) NULL,
    ADD COLUMN IF NOT EXISTS latitude DECIMAL(10,7) NULL,
    ADD COLUMN IF NOT EXISTS longitude DECIMAL(10,7) NULL,
    MODIFY COLUMN status ENUM('draft', 'active', 'completed', 'closed') DEFAULT 'draft';
