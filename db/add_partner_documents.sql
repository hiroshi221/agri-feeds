-- Add protected document references for partner applications.
-- Run once after db/add_partner_type.sql on existing databases.
ALTER TABLE `partner_stores`
  ADD COLUMN `business_permit_document` varchar(100) DEFAULT NULL AFTER `partner_type`,
  ADD COLUMN `licenses_document` varchar(100) DEFAULT NULL AFTER `business_permit_document`;
