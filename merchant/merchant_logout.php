<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../security_headers.php';
require_once __DIR__ . '/../csrf_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}
require_csrf_token();
unset(
    $_SESSION['merchant_id'],
    $_SESSION['merchant_account_id'],
    $_SESSION['merchant_email'],
    $_SESSION['type'],
    $_SESSION['csrf_token']
);
session_regenerate_id(true);
header('Location: merchant_login.php');
exit;
