<?php
/**
 * Migration: Add seen_tracking table + created_at/updated_at columns
 * Run once: http://localhost/agrifeeds/db/add_seen_tracking.php
 */
require_once __DIR__ . '/../db_conn.php';

echo "<h3>Running seen_tracking migration...</h3>";

// 1. Create seen_tracking table
$conn->query("
    CREATE TABLE IF NOT EXISTS seen_tracking (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_type ENUM('admin','customer') NOT NULL,
        user_id INT NOT NULL DEFAULT 0,
        section VARCHAR(50) NOT NULL,
        last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_user_section (user_type, user_id, section)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
echo "✅ seen_tracking table created<br>";

// 2. Add created_at to product table (if not exists)
$colCheck = $conn->query("SHOW COLUMNS FROM product LIKE 'created_at'");
if ($colCheck->num_rows === 0) {
    $conn->query("ALTER TABLE product ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP");
    // Set existing products to a past date so they don't show as "new"
    $conn->query("UPDATE product SET created_at = '2025-01-01 00:00:00' WHERE created_at IS NULL");
    echo "✅ product.created_at column added<br>";
} else {
    echo "⏭️ product.created_at already exists<br>";
}

// 3. Add updated_at to customer_orders table (if not exists)
$colCheck2 = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'updated_at'");
if ($colCheck2->num_rows === 0) {
    $conn->query("ALTER TABLE customer_orders ADD COLUMN updated_at DATETIME DEFAULT NULL");
    // Set existing orders' updated_at to their created_at
    $conn->query("UPDATE customer_orders SET updated_at = created_at WHERE updated_at IS NULL");
    echo "✅ customer_orders.updated_at column added<br>";
} else {
    echo "⏭️ customer_orders.updated_at already exists<br>";
}

echo "<br><strong>✅ Migration complete!</strong>";
