<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/db_conn.php';

$orderId = (int)($_GET['order_id'] ?? 0);
if ($orderId < 1) {
    http_response_code(404);
    exit;
}

$stmt = $conn->prepare('SELECT customer_id, driver_id, delivery_proof_image FROM customer_orders WHERE id=? LIMIT 1');
if (!$stmt) {
    error_log('Delivery proof lookup could not be prepared for order ' . $orderId . ': ' . $conn->error);
    http_response_code(500);
    exit;
}
$stmt->bind_param('i', $orderId);
if (!$stmt->execute()) {
    error_log('Delivery proof lookup failed for order ' . $orderId . ': ' . $stmt->error);
    http_response_code(500);
    exit;
}
$order = $stmt->get_result()->fetch_assoc();
if (!$order || empty($order['delivery_proof_image'])) {
    http_response_code(404);
    exit;
}

$isCustomer = ($_SESSION['type'] ?? '') === 'customer'
    && (int)($_SESSION['user_id'] ?? 0) === (int)$order['customer_id'];
$isDriver = false;
$sessionDriverId = (int)($_SESSION['driver_id'] ?? 0);
if ($sessionDriverId > 0 && $sessionDriverId === (int)$order['driver_id']) {
    if (!empty($_SESSION['driver_account_auth'])) {
        $driverStmt = $conn->prepare("SELECT driver_id FROM drivers WHERE driver_id=?
            AND is_active=1 AND application_status='approved' LIMIT 1");
        if ($driverStmt) {
            $driverStmt->bind_param('i', $sessionDriverId);
            $isDriver = $driverStmt->execute() && (bool)$driverStmt->get_result()->fetch_assoc();
        }
    } else {
        $tokenHash = (string)($_SESSION['driver_location_token_hash'] ?? '');
        if ($tokenHash !== '') {
            $driverStmt = $conn->prepare("SELECT d.driver_id FROM drivers d
                INNER JOIN driver_location_access a ON a.driver_id=d.driver_id
                WHERE d.driver_id=? AND d.is_active=1 AND d.application_status='approved'
                  AND a.token_hash=? AND a.revoked_at IS NULL LIMIT 1");
            if ($driverStmt) {
                $driverStmt->bind_param('is', $sessionDriverId, $tokenHash);
                $isDriver = $driverStmt->execute() && (bool)$driverStmt->get_result()->fetch_assoc();
            }
        }
    }
}
$isAdmin = ($_SESSION['type'] ?? '') === 'admin'
    && (int)($_SESSION['admin_id'] ?? 0) > 0;
if (!$isCustomer && !$isDriver && !$isAdmin) {
    http_response_code(403);
    exit;
}

$relativePath = (string)$order['delivery_proof_image'];
if (!preg_match('#^uploads/delivery_proofs/[a-f0-9]{32}\.(jpg|png|gif|webp|avif|bmp|ico)$#i', $relativePath)) {
    error_log('Delivery proof path has an invalid format for order ' . $orderId . '.');
    http_response_code(404);
    exit;
}
$proofDirectory = realpath(__DIR__ . '/uploads/delivery_proofs');
$proofPath = realpath(__DIR__ . '/' . $relativePath);
if ($proofDirectory === false || $proofPath === false
    || !str_starts_with($proofPath, $proofDirectory . DIRECTORY_SEPARATOR)
    || !is_file($proofPath) || !is_readable($proofPath)) {
    http_response_code(404);
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($proofPath);
$allowedMimes = [
    'image/jpeg',
    'image/png',
    'image/gif',
    'image/webp',
    'image/avif',
    'image/bmp',
    'image/vnd.microsoft.icon',
    'image/x-icon',
];
if (!in_array($mime, $allowedMimes, true)) {
    http_response_code(415);
    exit;
}

$responseBody = null;
$responseMime = $mime;
$responseFilename = 'delivery-proof.' . strtolower(pathinfo($proofPath, PATHINFO_EXTENSION));
if (($_GET['thumbnail'] ?? '') === '1' && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
    $dimensions = getimagesize($proofPath);
    if ($dimensions && $dimensions[0] > 400 && $dimensions[1] > 0) {
        $sourceBytes = file_get_contents($proofPath);
        $sourceImage = $sourceBytes === false ? false : imagecreatefromstring($sourceBytes);
        if ($sourceImage !== false) {
            $thumbWidth = 400;
            $thumbHeight = max(1, (int)round($dimensions[1] * $thumbWidth / $dimensions[0]));
            $thumbnail = imagecreatetruecolor($thumbWidth, $thumbHeight);
            $white = imagecolorallocate($thumbnail, 255, 255, 255);
            imagefill($thumbnail, 0, 0, $white);
            if (imagecopyresampled($thumbnail, $sourceImage, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $dimensions[0], $dimensions[1])) {
                ob_start();
                $encoded = imagejpeg($thumbnail, null, 82);
                $thumbnailBytes = ob_get_clean();
                if ($encoded && $thumbnailBytes !== false) {
                    $responseBody = $thumbnailBytes;
                    $responseMime = 'image/jpeg';
                    $responseFilename = 'delivery-proof-thumbnail.jpg';
                }
            }
            imagedestroy($thumbnail);
            imagedestroy($sourceImage);
        }
    }
}

header('Content-Type: ' . $responseMime);
header('Content-Length: ' . ($responseBody === null ? filesize($proofPath) : strlen($responseBody)));
header('Content-Disposition: inline; filename="' . $responseFilename . '"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if ($responseBody === null) {
    readfile($proofPath);
} else {
    echo $responseBody;
}
