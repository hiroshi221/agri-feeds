CREATE TABLE IF NOT EXISTS merchant_accounts (
    account_id INT NOT NULL AUTO_INCREMENT,
    merchant_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME DEFAULT NULL,
    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id),
    UNIQUE KEY uq_merchant_accounts_merchant (merchant_id),
    UNIQUE KEY uq_merchant_accounts_email (email),
    CONSTRAINT fk_merchant_accounts_store
        FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS merchant_account_audit (
    audit_id BIGINT NOT NULL AUTO_INCREMENT,
    merchant_id INT NOT NULL,
    admin_id INT DEFAULT NULL,
    action VARCHAR(40) NOT NULL,
    details_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_merchant_account_audit_store (merchant_id, created_at),
    CONSTRAINT fk_merchant_account_audit_store
        FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_merchant_account_audit_admin
        FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS merchant_portal_config (
    config_id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    wallet_fee_charged_to_merchant TINYINT(1) NOT NULL DEFAULT 0,
    wallet_fee_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 1.50,
    wallet_fee_base_rule VARCHAR(255) NOT NULL DEFAULT 'Product subtotal multiplied by wallet-paid share of the order total; excludes delivery fee from the fee base.',
    settlement_schedule VARCHAR(40) NOT NULL DEFAULT 'monthly',
    updated_by INT DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (config_id),
    CONSTRAINT fk_merchant_portal_config_admin
        FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO merchant_portal_config (config_id) VALUES (1);

CREATE TABLE IF NOT EXISTS merchant_statements (
    statement_id BIGINT NOT NULL AUTO_INCREMENT,
    merchant_id INT NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    status ENUM('Draft','Issued','Paid') NOT NULL DEFAULT 'Draft',
    product_subtotal_cents BIGINT NOT NULL DEFAULT 0,
    commission_cents BIGINT NOT NULL DEFAULT 0,
    payment_fee_cents BIGINT NOT NULL DEFAULT 0,
    wallet_fee_cents BIGINT NOT NULL DEFAULT 0,
    advertising_fees_cents BIGINT NOT NULL DEFAULT 0,
    delivery_fees_info_cents BIGINT NOT NULL DEFAULT 0,
    wallet_fee_enabled_snapshot TINYINT(1) NOT NULL DEFAULT 0,
    wallet_fee_rate_percent_snapshot DECIMAL(5,2) NOT NULL DEFAULT 1.50,
    wallet_fee_base_rule_snapshot VARCHAR(255) NOT NULL DEFAULT 'Product subtotal multiplied by wallet-paid share of the order total; excludes delivery fee from the fee base.',
    total_deductions_cents BIGINT NOT NULL DEFAULT 0,
    net_earnings_cents BIGINT NOT NULL DEFAULT 0,
    settlement_schedule_snapshot VARCHAR(40) NOT NULL DEFAULT 'monthly',
    remittance_reference VARCHAR(120) DEFAULT NULL,
    created_by INT DEFAULT NULL,
    issued_at DATETIME DEFAULT NULL,
    paid_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (statement_id),
    UNIQUE KEY uq_merchant_statement_period (merchant_id, period_start, period_end),
    KEY idx_merchant_statement_status_period (status, period_start),
    CONSTRAINT fk_merchant_statement_store
        FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_merchant_statement_admin
        FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS merchant_statement_lines (
    line_id BIGINT NOT NULL AUTO_INCREMENT,
    statement_id BIGINT NOT NULL,
    line_number INT UNSIGNED NOT NULL,
    line_type ENUM('order','advertising') NOT NULL,
    order_id INT DEFAULT NULL,
    description VARCHAR(255) NOT NULL,
    service_date DATE DEFAULT NULL,
    product_subtotal_cents BIGINT NOT NULL DEFAULT 0,
    commission_rate_percent DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
    commission_cents BIGINT NOT NULL DEFAULT 0,
    payment_fee_cents BIGINT NOT NULL DEFAULT 0,
    wallet_fee_cents BIGINT NOT NULL DEFAULT 0,
    delivery_fee_info_cents BIGINT NOT NULL DEFAULT 0,
    amount_cents BIGINT NOT NULL DEFAULT 0,
    details_json LONGTEXT DEFAULT NULL,
    PRIMARY KEY (line_id),
    UNIQUE KEY uq_merchant_statement_line (statement_id, line_number),
    KEY idx_merchant_statement_line_order (order_id),
    CONSTRAINT fk_merchant_statement_line_statement
        FOREIGN KEY (statement_id) REFERENCES merchant_statements(statement_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS merchant_statement_audit (
    audit_id BIGINT NOT NULL AUTO_INCREMENT,
    merchant_id INT DEFAULT NULL,
    statement_id BIGINT DEFAULT NULL,
    admin_id INT DEFAULT NULL,
    action VARCHAR(40) NOT NULL,
    details_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_merchant_statement_audit_store (merchant_id, created_at),
    KEY idx_merchant_statement_audit_statement (statement_id, created_at),
    CONSTRAINT fk_merchant_statement_audit_store
        FOREIGN KEY (merchant_id) REFERENCES partner_stores(merchant_id) ON DELETE SET NULL,
    CONSTRAINT fk_merchant_statement_audit_statement
        FOREIGN KEY (statement_id) REFERENCES merchant_statements(statement_id) ON DELETE SET NULL,
    CONSTRAINT fk_merchant_statement_audit_admin
        FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
