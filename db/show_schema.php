<?php
require_once __DIR__ . '/../db_conn.php';
$tables = $conn->query("SHOW TABLES");
while ($t = $tables->fetch_array()) {
    $name = $t[0];
    echo "=== $name ===\n";
    $cols = $conn->query("DESCRIBE `$name`");
    while ($c = $cols->fetch_assoc()) {
        echo "  " . $c['Field'] . " | " . $c['Type'] . " | " . $c['Key'] . " | " . $c['Null'] . " | " . $c['Default'] . " | " . ($c['Extra'] ?? '') . "\n";
    }
    // Show foreign keys
    $fks = $conn->query("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$name' AND REFERENCED_TABLE_NAME IS NOT NULL");
    while ($fk = $fks->fetch_assoc()) {
        echo "  FK: " . $fk['COLUMN_NAME'] . " -> " . $fk['REFERENCED_TABLE_NAME'] . "(" . $fk['REFERENCED_COLUMN_NAME'] . ")\n";
    }
    echo "\n";
}
