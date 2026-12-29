<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';
require_once '../includes/header.php';

// Load the landing template
include '../templates/landing.php';

require_once '../includes/footer.php';
?>