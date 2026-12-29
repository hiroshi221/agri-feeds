<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';

$merchantId = filter_input(INPUT_GET, 'merchant_id', FILTER_VALIDATE_INT);
$documentColumn = $_GET['document'] ?? '';
$allowedColumns = [
    'business_permit_document' => 'Business permit',
    'licenses_document' => 'Applicable licenses and certifications',
];
if (!$merchantId || !isset($allowedColumns[$documentColumn])) {
    http_response_code(400);
    exit('Select a valid partner document.');
}

$stmt = $conn->prepare('SELECT ' . $documentColumn . ' AS document_name FROM partner_stores WHERE merchant_id=? LIMIT 1');
if (!$stmt) {
    error_log('Partner document query preparation failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load the partner document.');
}
$stmt->bind_param('i', $merchantId);
if (!$stmt->execute()) {
    error_log('Partner document query failed: ' . $stmt->error);
    http_response_code(500);
    exit('Unable to load the partner document.');
}
$document = $stmt->get_result()->fetch_assoc();
$fileName = basename((string)($document['document_name'] ?? ''));
$documentPath = __DIR__ . '/../uploads/partner_documents/' . $fileName;
if (!$fileName || !is_file($documentPath)) {
    http_response_code(404);
    exit('The requested document is unavailable.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($documentPath);
if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit('The requested document has an unsupported file type.');
}

$extension = pathinfo($fileName, PATHINFO_EXTENSION);
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($documentPath));
header('Content-Disposition: inline; filename="' . $allowedColumns[$documentColumn] . '.' . $extension . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header_remove('Content-Security-Policy');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'; object-src 'self'; base-uri 'none'");
readfile($documentPath);
