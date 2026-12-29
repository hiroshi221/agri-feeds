-- Add the partner category used by the admin partner application form.
-- Run once against existing agrifeeds databases.
ALTER TABLE `partner_stores`
  ADD COLUMN `partner_type` enum('Agrivet Store','Supplier','Cooperative')
    NOT NULL DEFAULT 'Agrivet Store' AFTER `business_name`;
