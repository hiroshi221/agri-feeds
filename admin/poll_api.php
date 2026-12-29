<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once 'check_admin.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($action === 'delivery_history') {
    $orderId = (int)($_GET['order_id'] ?? 0);
    if ($orderId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Choose a valid order.']);
        exit;
    }
    $orderStmt = $conn->prepare("SELECT batch_id, delivery_method FROM customer_orders WHERE id=? LIMIT 1");
    $orderStmt->bind_param('i', $orderId);
    if (!$orderStmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load this order history.']);
        exit;
    }
    $order = $orderStmt->get_result()->fetch_assoc();
    if (!$order || $order['delivery_method'] !== 'Delivery') {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Delivery history is unavailable for this order.']);
        exit;
    }
    if (!empty($order['batch_id'])) {
        $historyStmt = $conn->prepare("SELECT dt.order_id, dt.status, dt.notes, dt.recorded_at FROM delivery_tracking dt INNER JOIN customer_orders co ON co.id=dt.order_id WHERE co.batch_id=? AND dt.status IN ('accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery','delivered','admin_override') ORDER BY dt.recorded_at DESC, dt.tracking_id DESC LIMIT 100");
        if (!$historyStmt) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to prepare delivery history.']);
            exit;
        }
        $historyStmt->bind_param('s', $order['batch_id']);
    } else {
        $historyStmt = $conn->prepare("SELECT order_id, status, notes, recorded_at FROM delivery_tracking WHERE order_id=? AND status IN ('accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery','delivered','admin_override') ORDER BY recorded_at DESC, tracking_id DESC LIMIT 100");
        if (!$historyStmt) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to prepare delivery history.']);
            exit;
        }
        $historyStmt->bind_param('i', $orderId);
    }
    if (!$historyStmt || !$historyStmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load delivery history.']);
        exit;
    }
    $history = [];
    $historyResult = $historyStmt->get_result();
    while ($event = $historyResult->fetch_assoc()) $history[] = $event;
    echo json_encode(['success' => true, 'history' => $history], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    exit;
}

// ── Sidebar badge counts ──
if ($action === 'sidebar_badges') {
    require_once __DIR__ . '/../seen_helper.php';
    $adminId = $_SESSION['admin_id'] ?? 0;
    $badges = getAdminBadgeCounts($conn, $adminId);
    echo json_encode($badges);
    exit;
}

// Customer online statuses
if ($action === 'customer_statuses') {
    $res = $conn->query("SELECT customer_id, last_active FROM customer");
    $statuses = [];
    while ($r = $res->fetch_assoc()) {
        $statuses[] = [
            'customer_id' => (int)$r['customer_id'],
            'last_active' => $r['last_active']
        ];
    }
    echo json_encode(['customers' => $statuses]);
    exit;
}

// ── Orders: return full order list as JSON ──
if ($action === 'orders') {
    $res = $conn->query("SELECT co.*, p.img AS product_image, c.username as customer_name, c.email as customer_email, c.phone as customer_phone, c.address as customer_address FROM customer_orders co LEFT JOIN product p ON co.product_id = p.product_id LEFT JOIN customer c ON co.customer_id = c.customer_id ORDER BY co.created_at DESC");
    $orders = [];
    while ($r = $res->fetch_assoc()) $orders[] = $r;
    foreach ($orders as &$order) {
        if ($order['delivery_method'] === 'Delivery'
            && $order['delivery_status'] === 'delivered'
            && !in_array($order['status'], ['Completed', 'Cancelled'], true)) {
            $order['status'] = 'Completed';
        }
    }
    unset($order);

    // Provide batch-level payment totals so a multi-item down payment is not
    // mistaken for full payment when the live table is rebuilt.
    $batchTotals = [];
    foreach ($orders as $order) {
        $key = !empty($order['batch_id']) ? $order['batch_id'] : 'solo_' . $order['id'];
        if (!isset($batchTotals[$key])) {
            $batchTotals[$key] = ['total' => 0, 'paid' => 0, 'delivery_fee' => 0];
        }
        $batchTotals[$key]['total'] += (float)$order['price'] * (int)$order['quantity'];
        $batchTotals[$key]['delivery_fee'] += (float)$order['delivery_fee'];
        $batchTotals[$key]['paid'] += (float)$order['down_payment_amount'];
    }
    foreach ($orders as &$order) {
        $key = !empty($order['batch_id']) ? $order['batch_id'] : 'solo_' . $order['id'];
        $order['batch_total_price'] = $batchTotals[$key]['total'] + $batchTotals[$key]['delivery_fee'];
        $order['batch_delivery_fee'] = $batchTotals[$key]['delivery_fee'];
        $order['batch_payment_amount'] = min($batchTotals[$key]['paid'], $batchTotals[$key]['total']);
    }
    unset($order);

    echo json_encode(['orders' => $orders, 'count' => count($orders)]);
    exit;
}

// ── Dashboard stats ──
if ($action === 'dashboard_stats') {
    $pending = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE status IN ('In Cart','Processing')")->fetch_assoc()['c'];
    $processing = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE status='Processing'")->fetch_assoc()['c'];
    $completed = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE status='Completed'")->fetch_assoc()['c'];
    $weekStart = date('Y-m-d', strtotime('monday this week'));
    $completedWeek = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE status='Completed' AND created_at >= '$weekStart'")->fetch_assoc()['c'];
    $products = $conn->query("SELECT COUNT(*) as c FROM product")->fetch_assoc()['c'];

    // Recent orders
    $recentRes = $conn->query("SELECT co.id, co.product_name, co.price, co.status, co.created_at, c.username as customer_name FROM customer_orders co LEFT JOIN customer c ON co.customer_id = c.customer_id ORDER BY co.created_at DESC LIMIT 5");
    $recent = [];
    while ($r = $recentRes->fetch_assoc()) $recent[] = $r;

    echo json_encode([
        'pending' => (int)$pending,
        'processing' => (int)$processing,
        'completed' => (int)$completed,
        'completedWeek' => (int)$completedWeek,
        'products' => (int)$products,
        'recentOrders' => $recent
    ]);
    exit;
}

// ── Products: return product count ──
if ($action === 'products') {
    $res = $conn->query("SELECT p.*, (SELECT CASE WHEN COUNT(NULLIF(pv.image, '')) > 0 THEN COUNT(DISTINCT NULLIF(pv.image, '')) ELSE COUNT(*) END FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1) as variant_count FROM product p ORDER BY p.product_id DESC");
    $products = [];
    while ($r = $res->fetch_assoc()) $products[] = $r;
    echo json_encode(['products' => $products, 'count' => count($products)]);
    exit;
}

echo json_encode(['error' => 'Unknown action']);
