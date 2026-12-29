<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';

$paymentId = (int)($_GET['id'] ?? 0);
if ($paymentId < 1) {
    http_response_code(404);
    exit;
}

$stmt = $conn->prepare('SELECT proof_path FROM bank_transfer_payments WHERE bank_transfer_payment_id = ? LIMIT 1');
if (!$stmt) {
    http_response_code(500);
    exit('Unable to load payment proof.');
}
$stmt->bind_param('i', $paymentId);
if (!$stmt->execute()) {
    http_response_code(500);
    exit('Unable to load payment proof.');
}
$payment = $stmt->get_result()->fetch_assoc();
$relativePath = (string)($payment['proof_path'] ?? '');
if (!preg_match('#^uploads/payment_proofs/[a-f0-9]{32}\.(?:jpg|jpeg|png|pdf)$#i', $relativePath)) {
    http_response_code(404);
    exit;
}

$proofDirectory = realpath(__DIR__ . '/../uploads/payment_proofs');
$proofPath = realpath(__DIR__ . '/../' . $relativePath);
if ($proofDirectory === false || $proofPath === false
    || strpos($proofPath, $proofDirectory . DIRECTORY_SEPARATOR) !== 0
    || !is_file($proofPath)) {
    http_response_code(404);
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($proofPath);
if (!in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($proofPath));
header('Content-Disposition: inline; filename="' . basename($proofPath) . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($proofPath);