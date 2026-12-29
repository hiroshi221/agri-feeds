<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $orderId = (int)($_POST['order_id'] ?? 0);
    $orderStmt = $conn->prepare('SELECT id, batch_id, driver_id, delivery_status, status FROM customer_orders WHERE id=? LIMIT 1');
    $orderStmt->bind_param('i', $orderId);
    if (!$orderStmt->execute()) {
        http_response_code(500);
        exit('Unable to load the selected order.');
    }
    $order = $orderStmt->get_result()->fetch_assoc();
    if (!$order) {
        http_response_code(404);
        exit('Order not found.');
    }
    $where = !empty($order['batch_id']) ? 'batch_id=?' : 'id=?';
    $groupId = !empty($order['batch_id']) ? $order['batch_id'] : $orderId;

    $status = $_POST['delivery_status'] ?? '';
    $driverId = (int)($_POST['driver_id'] ?? 0);
    $note = trim((string)($_POST['notes'] ?? ''));
    $allowedStatuses = ['pending', 'assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery', 'delivered', 'failed', 'cancelled'];
    if (!in_array($status, $allowedStatuses, true)) {
        http_response_code(400);
        exit('Invalid delivery status.');
    }
    if ($status !== $order['delivery_status'] && ($note === '' || strlen($note) > 500)) {
        http_response_code(400);
        exit('Enter a reason of up to 500 characters for this admin status change.');
    }
    $deliveryFeeInput = trim((string)($_POST['delivery_fee'] ?? ''));
    $deliveryFee = $deliveryFeeInput === '' ? null : filter_var($deliveryFeeInput, FILTER_VALIDATE_FLOAT);
    if ($deliveryFeeInput !== '' && ($deliveryFee === false || !is_finite((float)$deliveryFee) || (float)$deliveryFee < 0)) {
        http_response_code(400);
        exit('Enter a valid non-negative delivery fee.');
    }
    if (in_array($status, ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery', 'delivered'], true)) {
        $driverCheck = $conn->prepare("SELECT driver_id FROM drivers WHERE driver_id=? AND is_active=1 AND application_status='approved'");
        $driverCheck->bind_param('i', $driverId);
        $driverCheck->execute();
        if (!$driverCheck->get_result()->fetch_assoc()) {
            http_response_code(400);
            exit('Select an active driver for this delivery status.');
        }
    } elseif ($status === 'cancelled') {
        $driverId = 0;
    } else {
        $driverId = $driverId > 0 ? $driverId : 0;
    }

    $conn->begin_transaction();
    $orderStatusByDeliveryStatus = [
        'order_confirmed' => 'Order Confirmed',
        'preparing_order' => 'Preparing Order',
        'ready_for_pickup' => 'Ready for Pickup',
        'picked_up' => 'Picked Up',
        'out_for_delivery' => 'Out for Delivery',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];
    $newOrderStatus = $orderStatusByDeliveryStatus[$status] ?? $order['status'];
    if ($where === 'batch_id=?') {
        if ($status === 'delivered') {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, status=?, delivered_at=COALESCE(delivered_at,NOW()), payment_status=IF(LOWER(REPLACE(payment_mode,' ','')) IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status), updated_at=NOW() WHERE batch_id=?");
            $update->bind_param('isss', $driverId, $status, $newOrderStatus, $groupId);
        } elseif (isset($orderStatusByDeliveryStatus[$status])) {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, status=?, updated_at=NOW() WHERE batch_id=?");
            $update->bind_param('isss', $driverId, $status, $newOrderStatus, $groupId);
        } else {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, updated_at=NOW() WHERE batch_id=?");
            $update->bind_param('iss', $driverId, $status, $groupId);
        }
    } else {
        if ($status === 'delivered') {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, status=?, delivered_at=COALESCE(delivered_at,NOW()), payment_status=IF(LOWER(REPLACE(payment_mode,' ','')) IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status), updated_at=NOW() WHERE id=?");
            $update->bind_param('issi', $driverId, $status, $newOrderStatus, $groupId);
        } elseif (isset($orderStatusByDeliveryStatus[$status])) {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, status=?, updated_at=NOW() WHERE id=?");
            $update->bind_param('issi', $driverId, $status, $newOrderStatus, $groupId);
        } else {
            $update = $conn->prepare("UPDATE customer_orders SET driver_id=NULLIF(?,0), delivery_method='Delivery', delivery_status=?, updated_at=NOW() WHERE id=?");
            $update->bind_param('isi', $driverId, $status, $groupId);
        }
    }
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    $auditNote = 'Admin #' . $adminId . ' changed delivery status from ' . $order['delivery_status'] . ' to ' . $status . '.'
        . ($note !== '' ? ' Reason/note: ' . $note : '');
    if (!$update || !$update->execute()) {
        $conn->rollback();
        error_log('Delivery status update failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to update delivery status.');
    }
    if ($status === 'cancelled') {
        if ($where === 'batch_id=?') {
            $reasonUpdate = $conn->prepare("UPDATE customer_orders SET cancellation_reason=? WHERE batch_id=?");
            $reasonUpdate->bind_param('ss', $note, $groupId);
        } else {
            $reasonUpdate = $conn->prepare("UPDATE customer_orders SET cancellation_reason=? WHERE id=?");
            $reasonUpdate->bind_param('si', $note, $groupId);
        }
        if (!$reasonUpdate || !$reasonUpdate->execute()) {
            $conn->rollback();
            http_response_code(500);
            exit('Unable to save the delivery cancellation reason.');
        }
    }
    if ($deliveryFee !== null) {
        if ($where === 'batch_id=?') {
            $clearFees = $conn->prepare('UPDATE customer_orders SET delivery_fee=0 WHERE batch_id=?');
            $clearFees->bind_param('s', $groupId);
            if (!$clearFees->execute()) {
                $conn->rollback();
                http_response_code(500);
                exit('Unable to update the delivery fee.');
            }
        }
        $feeOrderId = (int)$order['id'];
        $feeUpdate = $conn->prepare('UPDATE customer_orders SET delivery_fee=? WHERE id=?');
        $feeValue = (float)$deliveryFee;
        $feeUpdate->bind_param('di', $feeValue, $feeOrderId);
        if (!$feeUpdate->execute()) {
            $conn->rollback();
            http_response_code(500);
            exit('Unable to update the delivery fee.');
        }
    }
    $audit = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, actor_type, actor_name, status, notes) VALUES (?, NULL, 'admin', ?, 'admin_override', ?)");
    $stageAudit = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, actor_type, actor_name, status, notes) VALUES (?, NULL, 'admin', ?, ?, ?)");
    if (!$audit || !$stageAudit) {
        $conn->rollback();
        http_response_code(500);
        exit('Unable to prepare the delivery audit trail.');
    }
    $auditResult = $conn->query($where === 'batch_id=?'
        ? "SELECT id FROM customer_orders WHERE batch_id='" . $conn->real_escape_string((string)$groupId) . "' ORDER BY id"
        : "SELECT id FROM customer_orders WHERE id=" . (int)$groupId);
    if (!$auditResult) {
        $conn->rollback();
        http_response_code(500);
        exit('Unable to load orders for the delivery audit trail.');
    }
    while ($auditRow = $auditResult->fetch_assoc()) {
        $trackedOrderId = (int)$auditRow['id'];
        $adminName = 'Admin #' . $adminId;
        $audit->bind_param('iss', $trackedOrderId, $adminName, $auditNote);
        if (!$audit->execute()) {
            $conn->rollback();
            http_response_code(500);
            exit('Unable to save the delivery audit trail.');
        }
        $stageNote = 'Admin updated delivery status to ' . $status . '. Reason: ' . $note;
        $stageAudit->bind_param('isss', $trackedOrderId, $adminName, $status, $stageNote);
        if (!$stageAudit->execute()) {
            $conn->rollback();
            http_response_code(500);
            exit('Unable to save the delivery status history.');
        }
    }
    $conn->commit();

    if (in_array($status, ['order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery', 'delivered'], true)) {
        try {
            require_once __DIR__ . '/../notifications_helper.php';
            $custStmt = $conn->prepare("SELECT co.id, co.customer_id, co.product_name, d.full_name AS driver_name FROM customer_orders co LEFT JOIN drivers d ON d.driver_id = co.driver_id WHERE co.id = ? LIMIT 1");
            $custStmt->bind_param('i', $orderId);
            $custStmt->execute();
            $custRow = $custStmt->get_result()->fetch_assoc();
            if ($custRow) {
                $cId = (int)$custRow['customer_id'];
                $pName = $custRow['product_name'];
                $dName = !empty($custRow['driver_name']) ? $custRow['driver_name'] : 'your delivery rider';
                $rateLink = 'customer_orders.php?rate=' . (int)$custRow['id'];
                $statusLabels = [
                    'order_confirmed' => 'Order Confirmed',
                    'preparing_order' => 'Preparing Order',
                    'ready_for_pickup' => 'Ready for Pickup',
                    'picked_up' => 'Picked Up',
                    'out_for_delivery' => 'Out for Delivery',
                    'delivered' => 'Delivered',
                ];
                $statusLabel = $statusLabels[$status];
                createNotification($conn, 'customer', $cId, 'status', 'Order ' . $statusLabel, 'Your order #' . $orderId . ' is now ' . $statusLabel . '.', 'customer_orders.php');

                if ($status === 'delivered') {
                    $chatMsg = "📦 Parcel Delivered!\n\n" .
                        "Your order for {$pName} has been successfully delivered by {$dName}! 🎉\n\n" .
                        "⭐ How was your delivery and product experience?\n" .
                        "Please take a few seconds to rate your delivery rider and review the product:\n" .
                        "👉 Tap to rate: {$rateLink}\n\n" .
                        "— AgriFeeds Delivery Team 🌾";
                    $msgStmt = $conn->prepare("INSERT INTO customer_messages (customer_id, sender, message, sent_at) VALUES (?, 'admin', ?, NOW())");
                    $msgStmt->bind_param('is', $cId, $chatMsg);
                    $msgStmt->execute();
                    createNotification($conn, 'customer', $cId, 'review', '📦 Parcel Delivered! Rate your rider & product', "Your order for {$pName} was delivered by {$dName}. Tap to rate your rider and product!", $rateLink);
                }
            }
        } catch (Throwable $e) {
            error_log('Delivery rate message failed: ' . $e->getMessage());
        }
    }

    header('Location: deliveries.php?updated=1');
    exit;
}

$drivers = [];
$driverResult = $conn->query("SELECT driver_id, full_name, phone FROM drivers WHERE is_active=1 AND application_status='approved' ORDER BY full_name");
if (!$driverResult) {
    http_response_code(500);
    exit('Unable to load active drivers.');
}
while ($row = $driverResult->fetch_assoc()) $drivers[] = $row;

$orders = [];
$result = $conn->query("SELECT co.id, co.batch_id, co.customer_id, co.product_name, co.quantity, co.price, co.delivery_fee, co.status AS order_status, co.delivery_status, co.delivery_method, co.delivery_address, co.delivery_latitude, co.delivery_longitude, co.driver_id, co.created_at, c.username AS customer_name, d.full_name AS driver_name FROM customer_orders co LEFT JOIN customer c ON c.customer_id=co.customer_id LEFT JOIN drivers d ON d.driver_id=co.driver_id WHERE co.delivery_method='Delivery' AND co.status NOT IN ('In Cart','Cancelled') ORDER BY co.created_at DESC LIMIT 500");
if (!$result) {
    error_log('Delivery order listing failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load orders for delivery.');
}
$seenGroups = [];
while ($row = $result->fetch_assoc()) {
    $key = $row['batch_id'] ?: 'order_' . $row['id'];
    if (!isset($seenGroups[$key])) {
        $row['group_key'] = $key;
        $seenGroups[$key] = $row;
        $seenGroups[$key]['delivery_fee_total'] = (float)$row['delivery_fee'];
    } else {
        $seenGroups[$key]['quantity'] += (int)$row['quantity'];
        $seenGroups[$key]['delivery_fee_total'] += (float)$row['delivery_fee'];
    }
}
$orders = array_values($seenGroups);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Deliveries - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <h1 class="mb-2 text-2xl font-bold text-gray-900">Delivery Dispatch & Tracking</h1>
    <p class="mb-6 text-sm text-gray-500">New delivery orders are offered to approved riders. The first rider to accept gets the delivery; you can also assign a rider below and follow GPS updates from the dispatch map.</p>
    <?php if (isset($_GET['updated']) || isset($_GET['location'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Delivery information updated.</p><?php endif; ?>
    <?php if (!$orders): ?><p class="rounded-xl bg-white p-5 text-sm text-gray-500">No submitted orders are ready for dispatch.</p><?php endif; ?>
    <div class="space-y-4">
    <?php foreach ($orders as $order): ?>
        <article class="rounded-xl border border-gray-200 bg-white p-5">
            <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-gray-900">Order #<?= (int)$order['id'] ?> · <?= htmlspecialchars($order['product_name']) ?></h2>
                    <p class="mt-1 text-sm text-gray-500"><?= htmlspecialchars($order['customer_name'] ?? 'Customer') ?> · <?= (int)$order['quantity'] ?> item(s) · <?= htmlspecialchars($order['delivery_method'] ?? 'Delivery') ?></p>
                    <p class="mt-1 text-sm font-medium <?= !empty($order['driver_name']) ? 'text-green-700' : 'text-amber-700' ?>"><?= !empty($order['driver_name']) ? 'Assigned rider: ' . htmlspecialchars($order['driver_name']) : 'No active rider available; assign one here when available.' ?></p>
                    <?php if (!empty($order['delivery_address'])): ?><p class="mt-1 text-sm text-gray-600"><?= htmlspecialchars($order['delivery_address']) ?></p><?php endif; ?>
                    <?php if ($order['delivery_latitude'] === null || $order['delivery_longitude'] === null): ?><p class="mt-1 text-xs text-amber-700">Customer GPS unavailable. Confirm the delivery fee from the registered address before dispatch.</p><?php endif; ?>
                </div>
                <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold"><?= htmlspecialchars(str_replace('_', ' ', ucfirst($order['delivery_status'] ?? 'pending'))) ?></span>
            </div>
            <form method="post" class="grid gap-3 md:grid-cols-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                <label class="text-xs font-semibold text-gray-600">Driver
                    <select name="driver_id" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm">
                        <option value="0">Unassigned</option>
                        <?php foreach ($drivers as $driver): ?><option value="<?= (int)$driver['driver_id'] ?>" <?= (int)$order['driver_id'] === (int)$driver['driver_id'] ? 'selected' : '' ?>><?= htmlspecialchars($driver['full_name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="text-xs font-semibold text-gray-600">Delivery status
                    <select name="delivery_status" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm">
                        <?php foreach (['pending','assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery','delivered','failed','cancelled'] as $status): ?><option value="<?= $status ?>" <?= ($order['delivery_status'] ?? 'pending') === $status ? 'selected' : '' ?>><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="text-xs font-semibold text-gray-600">Delivery fee (₱)
                    <input type="number" name="delivery_fee" min="0" step="0.01" required value="<?= number_format((float)$order['delivery_fee_total'], 2, '.', '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm">
                </label>
                <label class="text-xs font-semibold text-gray-600">Update note
                    <input name="notes" maxlength="500" placeholder="Reason required when changing status" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm">
                </label>
                <div class="flex items-end"><button class="w-full rounded-lg px-4 py-2.5 text-sm font-semibold text-white" style="background:#ff6b35">Save Dispatch</button></div>
            </form>
            <?php if ((int)$order['driver_id'] > 0 && in_array($order['delivery_status'], ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery'], true)): ?>
            <a class="mt-3 inline-block rounded-lg bg-green-50 px-4 py-2 text-sm font-semibold text-green-800" href="delivery_map.php?order_id=<?= (int)$order['id'] ?>">Open live rider map</a>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
</main>
</body>
</html>
