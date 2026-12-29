-- Run once against the existing AgriFeeds database to enable driver accounts.
-- Existing drivers stay approved; new applications are explicitly inserted as pending.
ALTER TABLE drivers
    ADD COLUMN address TEXT DEFAULT NULL AFTER vehicle_type,
    ADD COLUMN license_number VARCHAR(100) DEFAULT NULL AFTER address,
    ADD COLUMN vehicle_registration VARCHAR(100) DEFAULT NULL AFTER license_number,
    ADD COLUMN license_document VARCHAR(255) DEFAULT NULL AFTER vehicle_registration,
    ADD COLUMN valid_id_document VARCHAR(255) DEFAULT NULL AFTER license_document,
    ADD COLUMN password_hash VARCHAR(255) DEFAULT NULL AFTER valid_id_document,
    ADD COLUMN application_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved' AFTER password_hash,
    ADD KEY idx_drivers_email (email),
    ADD KEY idx_drivers_application_status (application_status);
