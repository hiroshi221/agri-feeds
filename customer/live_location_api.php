<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once 'check_customer.php';

header('Content-Type: application/json; charset=utf-8');
$orderId = (int)($_GET['order_id'] ?? 0);
if ($orderId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'A valid order is required.']);
    exit;
}

$orderStmt = $conn->prepare('SELECT id, batch_id, delivery_method, delivery_status, driver_id, status FROM customer_orders WHERE id=? AND customer_id=? LIMIT 1');
$orderStmt->bind_param('ii', $orderId, $_SESSION['user_id']);
$orderStmt->execute();
$order = $orderStmt->get_result()->fetch_assoc();
if (!$order) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Order not found.']);
    exit;
}
if ($order['delivery_method'] !== 'Delivery' || (int)($order['driver_id'] ?? 0) < 1) {
    echo json_encode(['success' => true, 'available' => false, 'active' => false]);
    exit;
}

if (!empty($order['batch_id'])) {
    $trackingStmt = $conn->prepare("SELECT dt.latitude, dt.longitude, dt.recorded_at, dt.status, d.full_name AS driver_name FROM delivery_tracking dt INNER JOIN customer_orders tracked_order ON tracked_order.id=dt.order_id LEFT JOIN drivers d ON d.driver_id=dt.driver_id WHERE tracked_order.batch_id=? AND dt.driver_id=? AND dt.latitude IS NOT NULL AND dt.longitude IS NOT NULL ORDER BY dt.recorded_at DESC, dt.tracking_id DESC LIMIT 1");
    $trackingStmt->bind_param('si', $order['batch_id'], $order['driver_id']);
} else {
    $trackingStmt = $conn->prepare('SELECT dt.latitude, dt.longitude, dt.recorded_at, dt.status, d.full_name AS driver_name FROM delivery_tracking dt LEFT JOIN drivers d ON d.driver_id=dt.driver_id WHERE dt.order_id=? AND dt.driver_id=? AND dt.latitude IS NOT NULL AND dt.longitude IS NOT NULL ORDER BY dt.recorded_at DESC, dt.tracking_id DESC LIMIT 1');
    $trackingStmt->bind_param('ii', $orderId, $order['driver_id']);
}
$trackingStmt->execute();
$location = $trackingStmt->get_result()->fetch_assoc();
$locationSource = 'delivery_tracking';
if (!$location) {
    $driverLocationStmt = $conn->prepare('SELECT last_latitude AS latitude, last_longitude AS longitude, last_location_at AS recorded_at, full_name AS driver_name FROM drivers WHERE driver_id=? AND last_latitude IS NOT NULL AND last_longitude IS NOT NULL LIMIT 1');
    $driverLocationStmt->bind_param('i', $order['driver_id']);
    $driverLocationStmt->execute();
    $location = $driverLocationStmt->get_result()->fetch_assoc();
    $locationSource = 'driver_last_known';
}
echo json_encode([
    'success' => true,
    'available' => (bool)$location,
    'active' => $order['status'] !== 'Cancelled' && !in_array($order['delivery_status'], ['delivered', 'cancelled', 'failed'], true),
    'driver_name' => $location['driver_name'] ?? null,
    'latitude' => isset($location['latitude']) ? (float)$location['latitude'] : null,
    'longitude' => isset($location['longitude']) ? (float)$location['longitude'] : null,
    'recorded_at' => $location['recorded_at'] ?? null,
    'status' => $location['status'] ?? $order['delivery_status'],
    'location_source' => $location ? $locationSource : null,
]);
