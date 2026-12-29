-- Normalized AgriFeeds schema
-- This file is intended for the existing agrifeeds database only.
-- It does not create a duplicate database.

CREATE TABLE admins (
    id INT NOT NULL AUTO_INCREMENT,
    username VARCHAR(100) NOT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    email VARCHAR(255) DEFAULT NULL,
    password VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admin_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE customers (
    customer_id INT NOT NULL AUTO_INCREMENT,
    username VARCHAR(40) DEFAULT NULL,
    first_name VARCHAR(100) DEFAULT NULL,
    last_name VARCHAR(100) DEFAULT NULL,
    email VARCHAR(100) DEFAULT NULL,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(20) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_active DATETIME DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    archived_at DATETIME DEFAULT NULL,
    archive_reason VARCHAR(50) DEFAULT NULL,
    PRIMARY KEY (customer_id),
    UNIQUE KEY uq_customer_email (email),
    UNIQUE KEY uq_customer_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE customer_messages (
    id INT NOT NULL AUTO_INCREMENT,
    customer_id INT NOT NULL,
    message TEXT NOT NULL,
    image TEXT DEFAULT NULL,
    sender VARCHAR(32) NOT NULL DEFAULT 'customer',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customer_messages_customer (customer_id),
    CONSTRAINT fk_customer_messages_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE product_categories (
    category_id INT NOT NULL AUTO_INCREMENT,
    category_name VARCHAR(100) NOT NULL,
    PRIMARY KEY (category_id),
    UNIQUE KEY uq_product_category_name (category_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE products (
    product_id INT NOT NULL AUTO_INCREMENT,
    category_id INT DEFAULT NULL,
    product_name VARCHAR(150) NOT NULL,
    description TEXT DEFAULT NULL,
    label VARCHAR(50) DEFAULT '',
    unit VARCHAR(50) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    base_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    img VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    working_days INT NOT NULL DEFAULT 3,
    merchant_id INT DEFAULT NULL,
    PRIMARY KEY (product_id),
    KEY idx_products_category (category_id),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES product_categories(category_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE product_variants (
    variant_id INT NOT NULL AUTO_INCREMENT,
    product_id INT NOT NULL,
    variant_name VARCHAR(100) NOT NULL,
    size VARCHAR(100) DEFAULT '',
    price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    image VARCHAR(255) DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    quantity INT NOT NULL DEFAULT 0,
    PRIMARY KEY (variant_id),
    KEY idx_product_variants_product (product_id),
    CONSTRAINT fk_product_variants_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE partner_stores (
    merchant_id INT NOT NULL AUTO_INCREMENT,
    business_name VARCHAR(150) NOT NULL,
    partner_type ENUM('Agrivet Store','Supplier','Cooperative') NOT NULL DEFAULT 'Agrivet Store',
    business_permit_document VARCHAR(100) DEFAULT NULL,
    licenses_document VARCHAR(100) DEFAULT NULL,
    contact_name VARCHAR(120) DEFAULT NULL,
    email VARCHAR(255) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    latitude DECIMAL(10,7) DEFAULT NULL,
    longitude DECIMAL(10,7) DEFAULT NULL,
    status ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (merchant_id),
    KEY idx_partner_stores_status (status),
    KEY idx_partner_stores_name (business_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE orders (
    order_id INT NOT NULL AUTO_INCREMENT,
    customer_id INT NOT NULL,
    batch_id VARCHAR(36) DEFAULT NULL,
    merchant_id INT DEFAULT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'In Cart',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL,
    payment_status VARCHAR(24) NOT NULL DEFAULT 'unknown',
    delivery_method VARCHAR(30) NOT NULL DEFAULT 'Pickup',
    delivery_status VARCHAR(32) NOT NULL DEFAULT 'pending',
    delivery_address TEXT DEFAULT NULL,
    delivery_latitude DECIMAL(10,7) DEFAULT NULL,
    delivery_longitude DECIMAL(10,7) DEFAULT NULL,
    driver_id INT DEFAULT NULL,
    delivered_at DATETIME DEFAULT NULL,
    PRIMARY KEY (order_id),
    KEY idx_orders_customer (customer_id),
    KEY idx_orders_batch (batch_id),
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
    CONSTRAINT fk_orders_merchant FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE order_items (
    order_item_id INT NOT NULL AUTO_INCREMENT,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    variant_id INT DEFAULT NULL,
    product_name VARCHAR(255) NOT NULL,
    variant_name VARCHAR(100) DEFAULT '',
    size VARCHAR(100) DEFAULT '',
    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    notes TEXT DEFAULT NULL,
    image LONGTEXT DEFAULT NULL,
    PRIMARY KEY (order_item_id),
    KEY idx_order_items_order (order_id),
    KEY idx_order_items_product (product_id),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT,
    CONSTRAINT fk_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(variant_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE order_payments (
    payment_id INT NOT NULL AUTO_INCREMENT,
    order_id INT NOT NULL,
    customer_id INT NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    reference_number VARCHAR(120) DEFAULT NULL,
    proof_path VARCHAR(255) DEFAULT NULL,
    status ENUM('pending','confirmed','rejected','refunded') NOT NULL DEFAULT 'pending',
    verified_by INT DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (payment_id),
    KEY idx_order_payments_order (order_id),
    KEY idx_order_payments_customer (customer_id),
    KEY idx_order_payments_status (status),
    CONSTRAINT fk_order_payments_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_order_payments_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE drivers (
    driver_id INT NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(150) NOT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    email VARCHAR(255) DEFAULT NULL,
    vehicle_type VARCHAR(80) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    license_number VARCHAR(100) DEFAULT NULL,
    vehicle_registration VARCHAR(100) DEFAULT NULL,
    license_document VARCHAR(255) DEFAULT NULL,
    valid_id_document VARCHAR(255) DEFAULT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    application_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_latitude DECIMAL(10,7) DEFAULT NULL,
    last_longitude DECIMAL(10,7) DEFAULT NULL,
    last_location_at DATETIME DEFAULT NULL,
    last_seen_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (driver_id),
    KEY idx_drivers_active (is_active),
    KEY idx_drivers_email (email),
    KEY idx_drivers_application_status (application_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE driver_location_access (
    driver_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME DEFAULT NULL,
    PRIMARY KEY (driver_id),
    CONSTRAINT fk_driver_location_access_driver FOREIGN KEY (driver_id) REFERENCES drivers(driver_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE delivery_tracking (
    tracking_id BIGINT NOT NULL AUTO_INCREMENT,
    order_id INT NOT NULL,
    driver_id INT DEFAULT NULL,
    status VARCHAR(32) NOT NULL,
    latitude DECIMAL(10,7) DEFAULT NULL,
    longitude DECIMAL(10,7) DEFAULT NULL,
    notes VARCHAR(500) DEFAULT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tracking_id),
    KEY idx_delivery_tracking_order_time (order_id, recorded_at),
    KEY idx_delivery_tracking_driver_time (driver_id, recorded_at),
    CONSTRAINT fk_delivery_tracking_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_delivery_tracking_driver FOREIGN KEY (driver_id) REFERENCES drivers(driver_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE product_reviews (
    review_id INT NOT NULL AUTO_INCREMENT,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    customer_id INT NOT NULL,
    rating TINYINT NOT NULL,
    review_text TEXT DEFAULT NULL,
    status ENUM('pending','published','hidden') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (review_id),
    UNIQUE KEY uq_review_order_product_customer (order_id, product_id, customer_id),
    KEY idx_product_reviews_product_status (product_id, status),
    KEY idx_product_reviews_customer (customer_id),
    CONSTRAINT fk_product_reviews_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_product_reviews_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE,
    CONSTRAINT fk_product_reviews_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE inventory_transactions (
    transaction_id BIGINT NOT NULL AUTO_INCREMENT,
    product_id INT NOT NULL,
    variant_id INT DEFAULT NULL,
    quantity_change INT NOT NULL,
    reason VARCHAR(60) NOT NULL,
    reference_id INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (transaction_id),
    KEY idx_inventory_product_time (product_id, created_at),
    KEY idx_inventory_variant_time (variant_id, created_at),
    CONSTRAINT fk_inventory_product FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE,
    CONSTRAINT fk_inventory_variant FOREIGN KEY (variant_id) REFERENCES product_variants(variant_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE seen_tracking (
    id INT NOT NULL AUTO_INCREMENT,
    user_type ENUM('admin','customer') NOT NULL,
    user_id INT NOT NULL DEFAULT 0,
    section VARCHAR(50) NOT NULL,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_section (user_type, user_id, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE notifications (
    id INT NOT NULL AUTO_INCREMENT,
    user_type ENUM('admin','customer') NOT NULL,
    user_id INT NOT NULL DEFAULT 0,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(200) NOT NULL,
    message VARCHAR(500) NOT NULL DEFAULT '',
    link VARCHAR(200) DEFAULT '',
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_user (user_type, user_id, is_read),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE shop_holidays (
    holiday_id INT NOT NULL AUTO_INCREMENT,
    holiday_date DATE NOT NULL,
    holiday_name VARCHAR(120) NOT NULL DEFAULT '',
    PRIMARY KEY (holiday_id),
    UNIQUE KEY uq_shop_holiday_date (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE sms_logs (
    id INT NOT NULL AUTO_INCREMENT,
    from_number VARCHAR(50) NOT NULL,
    to_number VARCHAR(20) NOT NULL,
    message TEXT NOT NULL,
    status ENUM('sent','failed','pending') DEFAULT 'pending',
    message_id VARCHAR(100) DEFAULT NULL,
    error_message TEXT DEFAULT NULL,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sms_to_number (to_number),
    KEY idx_sms_status (status),
    KEY idx_sms_sent_at (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE system_info (
    id INT NOT NULL AUTO_INCREMENT,
    meta_field VARCHAR(100) NOT NULL,
    meta_value TEXT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_system_info_field (meta_field)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Normalization notes:
-- 1) Repeated product metadata moved into product table, not embedded in order rows.
-- 2) Orders and order items are split to avoid storing duplicated product/order snapshots.
-- 3) Customer, product, and variant references are normalized through foreign keys.
-- 4) This keeps one source of truth for stock, pricing, and metadata.
