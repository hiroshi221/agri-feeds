-- Add database support for the partner marketplace and service workflow in
-- the AgriFeeds Digital project document.
-- Run against the agrifeeds database after taking a backup.

CREATE TABLE IF NOT EXISTS `partner_stores` (
  `merchant_id` int(11) NOT NULL AUTO_INCREMENT,
  `business_name` varchar(150) NOT NULL,
  `partner_type` enum('Agrivet Store','Supplier','Cooperative') NOT NULL DEFAULT 'Agrivet Store',
  `business_permit_document` varchar(100) DEFAULT NULL,
  `licenses_document` varchar(100) DEFAULT NULL,
  `contact_name` varchar(120) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `status` enum('pending','active','suspended') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`merchant_id`),
  KEY `idx_partner_stores_status` (`status`),
  KEY `idx_partner_stores_name` (`business_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `drivers` (
  `driver_id` int(11) NOT NULL AUTO_INCREMENT,
  `full_name` varchar(150) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `vehicle_type` varchar(80) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_latitude` decimal(10,7) DEFAULT NULL,
  `last_longitude` decimal(10,7) DEFAULT NULL,
  `last_location_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`driver_id`),
  KEY `idx_drivers_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `product`
  ADD COLUMN IF NOT EXISTS `merchant_id` int(11) DEFAULT NULL;

ALTER TABLE `customer_orders`
  ADD COLUMN IF NOT EXISTS `merchant_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `delivery_method` varchar(30) NOT NULL DEFAULT 'Pickup',
  ADD COLUMN IF NOT EXISTS `delivery_status` varchar(32) NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS `delivery_address` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `delivery_latitude` decimal(10,7) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `delivery_longitude` decimal(10,7) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `driver_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `payment_status` varchar(24) NOT NULL DEFAULT 'unknown',
  ADD COLUMN IF NOT EXISTS `delivered_at` datetime DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `order_payments` (
  `payment_id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `payment_method` varchar(40) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `reference_number` varchar(120) DEFAULT NULL,
  `proof_path` varchar(255) DEFAULT NULL,
  `status` enum('pending','confirmed','rejected','refunded') NOT NULL DEFAULT 'pending',
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`payment_id`),
  KEY `idx_order_payments_order` (`order_id`),
  KEY `idx_order_payments_customer` (`customer_id`),
  KEY `idx_order_payments_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `delivery_tracking` (
  `tracking_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `driver_id` int(11) DEFAULT NULL,
  `status` varchar(32) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `recorded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`tracking_id`),
  KEY `idx_delivery_tracking_order_time` (`order_id`,`recorded_at`),
  KEY `idx_delivery_tracking_driver_time` (`driver_id`,`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `product_reviews` (
  `review_id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `rating` tinyint(1) NOT NULL,
  `review_text` text DEFAULT NULL,
  `status` enum('pending','published','hidden') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`review_id`),
  UNIQUE KEY `uq_review_order_product_customer` (`order_id`,`product_id`,`customer_id`),
  KEY `idx_product_reviews_product_status` (`product_id`,`status`),
  KEY `idx_product_reviews_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `inventory_transactions` (
  `transaction_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `variant_id` int(11) DEFAULT NULL,
  `quantity_change` int(11) NOT NULL,
  `reason` varchar(60) NOT NULL,
  `reference_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`transaction_id`),
  KEY `idx_inventory_product_time` (`product_id`,`created_at`),
  KEY `idx_inventory_variant_time` (`variant_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
