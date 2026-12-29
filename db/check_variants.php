<?php
require_once __DIR__ . '/../db_conn.php';
$r = $conn->query("DESCRIBE product_variants");
while ($row = $r->fetch_assoc()) {
    echo $row['Field'] . ' | ' . $row['Type'] . ' | ' . $row['Key'] . "\n";
}
