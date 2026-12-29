<?php
require_once __DIR__ . '/../db_conn.php';
$conn->query("DELETE FROM customer_orders");
echo "Orders deleted: " . $conn->affected_rows . "\n";
