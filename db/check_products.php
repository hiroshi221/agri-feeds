<?php
require_once __DIR__ . '/../db_conn.php';
$r = $conn->query("SELECT product_id, product_name, description, img FROM product ORDER BY product_id DESC");
while ($row = $r->fetch_assoc()) {
    echo $row['product_id'] . ' | ' . $row['product_name'] . ' | ' . substr($row['description'] ?? '', 0, 50) . ' | ' . $row['img'] . "\n";
}
