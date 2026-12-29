<?php
require_once __DIR__ . '/../db_conn.php';

$tables = ['customer_orders', 'product', 'customer', 'customer_messages'];
foreach ($tables as $t) {
    echo "--- $t ---\n";
    $r = $conn->query("DESCRIBE $t");
    while ($row = $r->fetch_assoc()) {
        echo $row['Field'] . ' | ' . $row['Type'] . ' | ' . $row['Key'] . "\n";
    }
    echo "\n";
}
