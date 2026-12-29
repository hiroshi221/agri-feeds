<?php
require_once '../db_conn.php';
$conn->query("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS batch_id VARCHAR(36) DEFAULT NULL");
$conn->query("ALTER TABLE customer_orders ADD INDEX IF NOT EXISTS idx_batch_id (batch_id)");
echo $conn->errno ? 'Error: '.$conn->error : 'batch_id column and index added successfully';
