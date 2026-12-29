CREATE TABLE IF NOT EXISTS partner_profit_config (
    config_id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    commission_bulk_percent DECIMAL(5,2) NOT NULL DEFAULT 3.75,
    commission_retail_percent DECIMAL(5,2) NOT NULL DEFAULT 6.50,
    commission_vet_percent DECIMAL(5,2) NOT NULL DEFAULT 6.00,
    commission_tools_percent DECIMAL(5,2) NOT NULL DEFAULT 5.00,
    commission_other_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    fixed_order_fee DECIMAL(12,2) NOT NULL DEFAULT 10.00,
    cost_of_services_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    income_tax_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    payout_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    subscription_basic DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    subscription_pro DECIMAL(12,2) NOT NULL DEFAULT 999.00,
    subscription_enterprise DECIMAL(12,2) NOT NULL DEFAULT 2499.00,
    ad_sponsored_post DECIMAL(12,2) NOT NULL DEFAULT 250.00,
    ad_tiktok_agrishort DECIMAL(12,2) NOT NULL DEFAULT 500.00,
    ad_featured_banner DECIMAL(12,2) NOT NULL DEFAULT 1500.00,
    ad_category_top_billing DECIMAL(12,2) NOT NULL DEFAULT 800.00,
    ad_push_broadcast DECIMAL(12,2) NOT NULL DEFAULT 350.00,
    updated_by INT DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (config_id),
    CONSTRAINT fk_partner_profit_config_admin FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO partner_profit_config (config_id) VALUES (1);

CREATE TABLE IF NOT EXISTS profit_partners (
    partner_id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    user_id INT DEFAULT NULL,
    role ENUM('partner','finance','managing','finance_managing') NOT NULL DEFAULT 'partner',
    share_percent DECIMAL(5,2) NOT NULL DEFAULT 25.00,
    capital_contribution DECIMAL(12,2) NOT NULL DEFAULT 750000.00,
    demo_id VARCHAR(80) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (partner_id),
    UNIQUE KEY uq_profit_partner_user (user_id),
    KEY idx_profit_partner_demo (demo_id),
    CONSTRAINT fk_profit_partner_admin FOREIGN KEY (user_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_expenses (
    expense_id BIGINT NOT NULL AUTO_INCREMENT,
    period_month DATE NOT NULL,
    category VARCHAR(120) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    description VARCHAR(500) DEFAULT NULL,
    demo_id VARCHAR(80) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    updated_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (expense_id),
    KEY idx_profit_expense_period (period_month, demo_id),
    CONSTRAINT fk_profit_expense_creator FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_profit_expense_updater FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_revenue_entries (
    revenue_entry_id BIGINT NOT NULL AUTO_INCREMENT,
    period_month DATE NOT NULL,
    source ENUM('demo_revenue') NOT NULL DEFAULT 'demo_revenue',
    amount DECIMAL(12,2) NOT NULL,
    description VARCHAR(500) NOT NULL,
    demo_id VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (revenue_entry_id),
    UNIQUE KEY uq_profit_demo_revenue (period_month, source, demo_id),
    KEY idx_profit_revenue_period (period_month, demo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE profit_revenue_entries
    MODIFY source ENUM(
        'demo_revenue',
        'feed_sales_commission',
        'delivery_fees',
        'advertising_services',
        'payment_processing_fees'
    ) NOT NULL DEFAULT 'demo_revenue';

CREATE TABLE IF NOT EXISTS profit_subscriptions (
    subscription_id BIGINT NOT NULL AUTO_INCREMENT,
    merchant_id INT NOT NULL,
    tier ENUM('Basic','Pro','Enterprise') NOT NULL,
    billing_month DATE NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    demo_id VARCHAR(80) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscription_id),
    UNIQUE KEY uq_profit_subscription_merchant_month (merchant_id, billing_month),
    KEY idx_profit_subscription_month (billing_month, demo_id),
    CONSTRAINT fk_profit_subscription_merchant FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_subscription_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_advertisements (
    advertisement_id BIGINT NOT NULL AUTO_INCREMENT,
    merchant_id INT NOT NULL,
    service ENUM('Sponsored Post','TikTok AgriShort','Featured Banner','Category Top Billing','Push Broadcast') NOT NULL,
    service_date DATE NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    demo_id VARCHAR(80) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (advertisement_id),
    KEY idx_profit_advertisement_date (service_date, demo_id),
    CONSTRAINT fk_profit_ad_merchant FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_ad_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_periods (
    period_id BIGINT NOT NULL AUTO_INCREMENT,
    period_month DATE NOT NULL,
    data_mode ENUM('real','demo') NOT NULL DEFAULT 'real',
    revenue DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_commission DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_delivery DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_subscription DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_payment_processing DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_advertising DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    revenue_demo DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    cost_of_services DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    gross_profit DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    operating_expenses DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    cost_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    tax_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    income_before_tax DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    income_tax DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    net_income DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    expense_breakdown_json LONGTEXT DEFAULT NULL,
    partner_allocation_json LONGTEXT DEFAULT NULL,
    status ENUM('draft','closed') NOT NULL DEFAULT 'draft',
    demo_id VARCHAR(80) DEFAULT NULL,
    closed_by INT DEFAULT NULL,
    closed_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (period_id),
    UNIQUE KEY uq_profit_period_month_mode (period_month, data_mode),
    KEY idx_profit_period_status (status, period_month),
    KEY idx_profit_period_demo (demo_id),
    CONSTRAINT fk_profit_period_closer FOREIGN KEY (closed_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @profit_payment_processing_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'profit_periods'
      AND COLUMN_NAME = 'revenue_payment_processing'
);
SET @profit_payment_processing_column_sql = IF(
    @profit_payment_processing_column_exists = 0,
    'ALTER TABLE profit_periods ADD COLUMN revenue_payment_processing DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER revenue_subscription',
    'SELECT 1'
);
PREPARE profit_payment_processing_column_stmt FROM @profit_payment_processing_column_sql;
EXECUTE profit_payment_processing_column_stmt;
DEALLOCATE PREPARE profit_payment_processing_column_stmt;

CREATE TABLE IF NOT EXISTS profit_distributions (
    distribution_id BIGINT NOT NULL AUTO_INCREMENT,
    period_id BIGINT NOT NULL,
    proposed_amount DECIMAL(14,2) NOT NULL,
    payout_percent DECIMAL(5,2) NOT NULL,
    note VARCHAR(500) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    proposed_by INT NOT NULL,
    proposed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME DEFAULT NULL,
    PRIMARY KEY (distribution_id),
    KEY idx_profit_distribution_period (period_id, status),
    CONSTRAINT fk_profit_distribution_period FOREIGN KEY (period_id) REFERENCES profit_periods(period_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_distribution_admin FOREIGN KEY (proposed_by) REFERENCES admins(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_distribution_votes (
    distribution_id BIGINT NOT NULL,
    partner_id INT NOT NULL,
    vote ENUM('approved','rejected') NOT NULL,
    voted_by INT NOT NULL,
    voted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (distribution_id, partner_id),
    CONSTRAINT fk_profit_vote_distribution FOREIGN KEY (distribution_id) REFERENCES profit_distributions(distribution_id) ON DELETE CASCADE,
    CONSTRAINT fk_profit_vote_partner FOREIGN KEY (partner_id) REFERENCES profit_partners(partner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_vote_admin FOREIGN KEY (voted_by) REFERENCES admins(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_withdrawals (
    withdrawal_id BIGINT NOT NULL AUTO_INCREMENT,
    partner_id INT NOT NULL,
    distribution_id BIGINT DEFAULT NULL,
    amount DECIMAL(14,2) NOT NULL,
    withdrawal_date DATE NOT NULL,
    note VARCHAR(500) NOT NULL,
    approved_by INT NOT NULL,
    demo_id VARCHAR(80) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (withdrawal_id),
    KEY idx_profit_withdrawal_partner_date (partner_id, withdrawal_date),
    KEY idx_profit_withdrawal_demo (demo_id),
    CONSTRAINT fk_profit_withdrawal_partner FOREIGN KEY (partner_id) REFERENCES profit_partners(partner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_withdrawal_distribution FOREIGN KEY (distribution_id) REFERENCES profit_distributions(distribution_id) ON DELETE RESTRICT,
    CONSTRAINT fk_profit_withdrawal_admin FOREIGN KEY (approved_by) REFERENCES admins(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS profit_audit_log (
    audit_id BIGINT NOT NULL AUTO_INCREMENT,
    admin_id INT DEFAULT NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT DEFAULT NULL,
    details TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_profit_audit_created (created_at),
    KEY idx_profit_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_profit_audit_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
