<?php
require_once '../db_conn.php';
$conn->query("ALTER TABLE customer ADD COLUMN last_active DATETIME DEFAULT NULL");
echo "Done: last_active column added\n";
