<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
header('Content-Type: application/json; charset=utf-8');

$orderId = (int)($_GET['order_id'] ?? 0);
$orderStmt = $conn->prepare('SELECT id, batch_id, delivery_method, delivery_status, driver_id FROM customer_orders WHERE id=? LIMIT 1');
$orderStmt->bind_param('i', $orderId);
$orderStmt->execute();
$order = $orderStmt->get_result()->fetch_assoc();
if (!$order || $order['delivery_method'] !== 'Delivery') {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Delivery order not found.']);
    exit;
}
if ((int)($order['driver_id'] ?? 0) < 1) {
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
echo json_encode([
    'success' => true,
    'available' => (bool)$location,
    'active' => in_array($order['delivery_status'], ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery'], true),
    'driver_name' => $location['driver_name'] ?? null,
    'latitude' => isset($location['latitude']) ? (float)$location['latitude'] : null,
    'longitude' => isset($location['longitude']) ? (float)$location['longitude'] : null,
    'recorded_at' => $location['recorded_at'] ?? null,
]);
