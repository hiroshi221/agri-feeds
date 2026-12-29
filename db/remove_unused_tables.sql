-- Remove tables with no runtime PHP references in the active AgriFeeds Digital system.
-- Database: agrifeeds. Back up the database before running this migration.
-- The application uses customer_orders and notifications, not the legacy order
-- and singular notification tables removed below.

DROP TABLE IF EXISTS `reward_redemption`;
DROP TABLE IF EXISTS `loyalty_transaction`;
DROP TABLE IF EXISTS `loyalty_account`;
DROP TABLE IF EXISTS `job_stage_log`;
DROP TABLE IF EXISTS `production_job`;
DROP TABLE IF EXISTS `product_category_map`;
DROP TABLE IF EXISTS `product_sample`;
DROP TABLE IF EXISTS `costing`;
DROP TABLE IF EXISTS `pricing`;
DROP TABLE IF EXISTS `machine`;
DROP TABLE IF EXISTS `reward`;
DROP TABLE IF EXISTS `production_stage`;
DROP TABLE IF EXISTS `customers`;
DROP TABLE IF EXISTS `support_ticket`;
DROP TABLE IF EXISTS `payment`;
DROP TABLE IF EXISTS `order_item`;
DROP TABLE IF EXISTS `order`;
DROP TABLE IF EXISTS `notification`;
