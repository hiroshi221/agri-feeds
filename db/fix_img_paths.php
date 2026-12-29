<?php
/**
 * Fix product image paths: strip leading '../' from img column.
 * Run once: http://localhost/agrifeeds/db/fix_img_paths.php
 */
require_once __DIR__ . '/../db_conn.php';

$affected = 0;
$conn->query("UPDATE product SET img = SUBSTRING(img, 4) WHERE img LIKE '../%'");
$affected = $conn->affected_rows;

echo "Fixed $affected product image paths (removed leading '../')<br>";
echo "Done!";
