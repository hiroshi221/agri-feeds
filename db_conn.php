<?php
// db_conn.php - Database connection for AgriFeeds Digital
$sname = getenv('AGRIFEEDS_DB_HOST') ?: 'localhost';
$uname = getenv('AGRIFEEDS_DB_USER') ?: 'root';
$password = getenv('AGRIFEEDS_DB_PASSWORD') ?: '';
$db_name = getenv('AGRIFEEDS_DB_NAME') ?: 'agrifeeds';

$conn = mysqli_connect($sname, $uname, $password, $db_name);

if (!$conn) {
    error_log('AgriFeeds database connection failed: ' . mysqli_connect_error());
    http_response_code(503);
    die('Database connection is temporarily unavailable.');
}

// Set charset to handle special characters
mysqli_set_charset($conn, "utf8mb4");
?>
