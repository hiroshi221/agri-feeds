<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../security_headers.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/../merchant_portal_service.php';

if (
    !merchantPortalSessionIsValid($_SESSION)
) {
    unset($_SESSION['merchant_id'], $_SESSION['merchant_account_id'], $_SESSION['merchant_email']);
    header('Location: merchant_login.php');
    exit;
}

$merchantAccountId = (int)$_SESSION['merchant_account_id'];
$merchantId = (int)$_SESSION['merchant_id'];
$merchantGuardStmt = $conn->prepare("
    SELECT ma.is_active, ma.must_change_password, ps.status, ps.business_name
    FROM merchant_accounts ma
    INNER JOIN partner_stores ps ON ps.merchant_id = ma.merchant_id
    WHERE ma.account_id = ? AND ma.merchant_id = ?
    LIMIT 1
");
if (!$merchantGuardStmt) {
    error_log('Merchant session check could not be prepared: ' . $conn->error);
    http_response_code(503);
    exit('Merchant portal is temporarily unavailable.');
}
$merchantGuardStmt->bind_param('ii', $merchantAccountId, $merchantId);
if (!$merchantGuardStmt->execute()) {
    error_log('Merchant session check failed: ' . $merchantGuardStmt->error);
    http_response_code(503);
    exit('Merchant portal is temporarily unavailable.');
}
$merchantGuardRow = $merchantGuardStmt->get_result()->fetch_assoc();
if (!$merchantGuardRow || (int)$merchantGuardRow['is_active'] !== 1 || $merchantGuardRow['status'] !== 'active') {
    unset(
        $_SESSION['merchant_id'],
        $_SESSION['merchant_account_id'],
        $_SESSION['merchant_email'],
        $_SESSION['type']
    );
    header('Location: merchant_login.php?disabled=1');
    exit;
}

$merchantStoreName = (string)$merchantGuardRow['business_name'];
if ((int)$merchantGuardRow['must_change_password'] === 1 && basename($_SERVER['PHP_SELF']) !== 'merchant_change_password.php') {
    header('Location: merchant_change_password.php');
    exit;
}
