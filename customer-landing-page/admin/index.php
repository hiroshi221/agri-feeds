<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';
require_once '../includes/header.php';

// Check if the user is logged in, if not redirect to login page
if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: ../public/login.php');
    exit;
}

// Include the admin dashboard
require_once 'dashboard.php';

require_once '../includes/footer.php';
?>