<?php
require_once __DIR__ . '/../db_conn.php';
$conn->query("DELETE FROM product_variants");
echo "Variants deleted: " . $conn->affected_rows . "\n";
$conn->query("DELETE FROM product");
echo "Products deleted: " . $conn->affected_rows . "\n";
echo "Done!";
