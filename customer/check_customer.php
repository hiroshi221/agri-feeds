<?php
// check_customer.php - Customer authentication guard
require_once __DIR__ . '/../security_headers.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['type'] ?? '') !== 'customer') {
    header('Location: ../index.php');
    exit;
}
// Update last_active timestamp
if (isset($conn) && isset($_SESSION['user_id'])) {
    $conn->query("UPDATE customer SET last_active = NOW() WHERE customer_id = " . (int)$_SESSION['user_id']);
}
?>
