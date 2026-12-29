<?php

function isCustomerOrderRateable(array $order): bool
{
    if (($order['delivery_method'] ?? '') === 'Delivery') {
        return in_array((string)($order['delivery_status'] ?? ''), ['delivered', 'completed'], true);
    }

    return ($order['status'] ?? '') === 'Completed';
}

function canCustomerConfirmReceipt(array $order): bool
{
    return ($order['delivery_method'] ?? '') === 'Delivery'
        && ($order['status'] ?? '') === 'Delivered'
        && ($order['delivery_status'] ?? '') === 'delivered';
}

function requiresAdminDeliveryCompletionOverride(array $order, string $status): bool
{
    return $status === 'Completed'
        && ($order['delivery_method'] ?? '') === 'Delivery'
        && ($order['delivery_status'] ?? '') !== 'delivered';
}

function isValidAdminDeliveryOverrideReason(string $reason): bool
{
    $reason = trim($reason);
    return $reason !== '' && strlen($reason) <= 350;
}

function buildAdminDeliveryCompletionAuditNote(string $reason): string
{
    return 'Admin marked delivered on behalf of rider: ' . trim($reason);
}

function isDeliveryCashOnDeliveryPaymentMode(string $paymentMode): bool
{
    $normalized = strtolower(preg_replace('/\s+/', '', trim($paymentMode)) ?? '');
    $normalized = str_replace('(cod)', '', $normalized);
    return in_array($normalized, ['cod', 'cashondelivery', 'gcash+cod'], true);
}

function isRiderOwnedOutForDeliveryOrder(array $order, int $driverId): bool
{
    return (int)($order['driver_id'] ?? 0) === $driverId
        && ($order['delivery_method'] ?? '') === 'Delivery'
        && ($order['delivery_status'] ?? '') === 'out_for_delivery'
        && !in_array((string)($order['status'] ?? ''), ['In Cart', 'Cancelled'], true);
}

function validateRiderDeliveryConfirmation(string $confirmation, bool $hasProof): ?string
{
    if ($confirmation !== 'customer_received') {
        return 'Confirm that the customer received the order.';
    }
    if (!$hasProof) {
        return 'Choose a proof-of-delivery photo before confirming delivery.';
    }
    return null;
}

function rollbackRiderDelivery(mysqli $conn, ?string $proofAbsolutePath): void
{
    try {
        if (!$conn->rollback()) {
            error_log('The delivery transaction could not be rolled back.');
        }
    } catch (Throwable $error) {
        error_log('The delivery transaction rollback failed: ' . $error->getMessage());
    }
    if ($proofAbsolutePath !== null && is_file($proofAbsolutePath) && !unlink($proofAbsolutePath)) {
        error_log('Unable to remove a delivery proof after the delivery transaction failed.');
    }
}

function recordRiderDeliveryCompletion(
    mysqli $conn,
    array $orderIds,
    int $driverId,
    int $customerId,
    int $orderId,
    string $proofRelativePath
): void {
    if (!$orderIds) {
        throw new RuntimeException('The delivery is no longer active.');
    }

    $idList = implode(',', array_map('intval', $orderIds));
    $update = $conn->prepare("UPDATE customer_orders
        SET delivery_status='delivered', status='Completed', delivered_at=NOW(),
            delivery_proof_image=?, payment_status=IF(
                REPLACE(LOWER(REPLACE(payment_mode,' ','')),'(cod)','')
                IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status
            ), updated_at=NOW()
        WHERE id IN ($idList) AND driver_id=? AND delivery_status='out_for_delivery'
          AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled')");
    if (!$update) {
        throw new RuntimeException('Could not prepare the delivery completion update.');
    }
    $update->bind_param('si', $proofRelativePath, $driverId);
    if (!$update->execute() || $update->affected_rows !== count($orderIds)) {
        throw new RuntimeException('The delivery changed before this update could be saved.');
    }

    $position = $conn->prepare('SELECT last_latitude, last_longitude FROM drivers WHERE driver_id=? LIMIT 1');
    if (!$position) {
        throw new RuntimeException('Could not prepare the rider location lookup.');
    }
    $position->bind_param('i', $driverId);
    if (!$position->execute()) {
        throw new RuntimeException('Could not read the rider location.');
    }
    $location = $position->get_result()->fetch_assoc() ?: [];
    $latitude = $location['last_latitude'] ?? null;
    $longitude = $location['last_longitude'] ?? null;

    $tracking = $conn->prepare("INSERT INTO delivery_tracking
        (order_id, driver_id, actor_type, actor_name, status, latitude, longitude, notes)
        VALUES (?, ?, 'driver', NULL, 'delivered', ?, ?, 'Rider confirmed delivery and uploaded proof.')");
    if (!$tracking) {
        throw new RuntimeException('Could not prepare the delivery history update.');
    }
    foreach ($orderIds as $trackedOrderId) {
        $trackedOrderId = (int)$trackedOrderId;
        $tracking->bind_param('iidd', $trackedOrderId, $driverId, $latitude, $longitude);
        if (!$tracking->execute()) {
            throw new RuntimeException('Could not save the delivery status history.');
        }
    }

    require_once __DIR__ . '/notifications_helper.php';
    if (!createNotification(
        $conn,
        'customer',
        $customerId,
        'status',
        'Order Delivered',
        'Your order #' . $orderId . ' was delivered. Thank you for confirming receipt.',
        'customer_orders.php'
    ) || !createNotification(
        $conn,
        'customer',
        $customerId,
        'review',
        'Rate your delivery',
        'Your order was delivered. Share your experience with your rider and product.',
        'customer_orders.php?rate=' . $orderId
    )) {
        throw new RuntimeException('Could not create the delivery notifications.');
    }
}

function shouldHideRiderContact(array $order): bool
{
    return in_array((string)($order['status'] ?? ''), ['Delivered', 'Completed', 'Cancelled'], true)
        || in_array((string)($order['delivery_status'] ?? ''), ['delivered', 'cancelled'], true);
}

function getDeliveryTimelineStatus(string $step): ?string
{
    return [
        'Order Placed' => 'order_placed',
        'Driver Assigned' => 'accepted',
        'Order Confirmed' => 'order_confirmed',
        'Preparing Order' => 'preparing_order',
        'Ready for Pickup' => 'ready_for_pickup',
        'Picked Up' => 'picked_up',
        'Out for Delivery' => 'out_for_delivery',
        'Delivered' => 'delivered',
        'Completed' => 'customer_confirmed',
    ][$step] ?? null;
}

function deliveryProofUploadErrorMessage(int $uploadError): ?string
{
    return match ($uploadError) {
        UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE => null,
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Proof photo exceeds the upload limit. Please choose a smaller image.',
        UPLOAD_ERR_PARTIAL => 'Proof photo upload was incomplete. Please try again.',
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not save the proof photo. Please try again.',
        UPLOAD_ERR_EXTENSION => 'The server stopped the proof photo upload. Please try again.',
        default => 'Proof photo upload failed. Please try again.',
    };
}

function getDeliveryTrackingActorSelect(mysqli $conn): string
{
    $result = $conn->query('SHOW COLUMNS FROM delivery_tracking');
    if (!$result) {
        throw new RuntimeException('Unable to inspect delivery tracking columns: ' . $conn->error);
    }

    $columns = [];
    while ($column = $result->fetch_assoc()) {
        $columns[$column['Field']] = true;
    }

    if (isset($columns['actor_type'], $columns['actor_name'])) {
        return 'actor_type, actor_name';
    }

    error_log('Delivery tracking actor columns are missing. Apply db/add_delivery_confirmation_and_audit.sql.');
    return "CASE WHEN status='admin_override' THEN 'admin' WHEN driver_id IS NOT NULL THEN 'driver' ELSE 'system' END AS actor_type, NULL AS actor_name";
}

function isDeliveredAutoCompleteDue(?string $deliveredAt, int $days, ?string $now = null): bool
{
    if ($deliveredAt === null || $deliveredAt === '' || $days < 0) {
        return false;
    }

    $deliveredTimestamp = strtotime($deliveredAt);
    $nowTimestamp = strtotime($now ?? 'now');
    return $deliveredTimestamp !== false
        && $nowTimestamp !== false
        && $deliveredTimestamp <= $nowTimestamp - ($days * 86400);
}

function autoCompleteDeliveredOrders(mysqli $conn, int $days): int
{
    $days = max(0, min(365, $days));
    $conn->begin_transaction();

    $select = $conn->prepare("
        SELECT id, batch_id, driver_id
        FROM customer_orders
        WHERE delivery_method='Delivery'
          AND delivery_status='delivered'
          AND status='Delivered'
          AND delivered_at <= DATE_SUB(NOW(), INTERVAL {$days} DAY)
        ORDER BY id
        FOR UPDATE
    ");
    if (!$select || !$select->execute()) {
        $conn->rollback();
        throw new RuntimeException('Unable to find delivered orders to auto-complete.');
    }

    $dueOrders = [];
    $rows = $select->get_result();
    while ($row = $rows->fetch_assoc()) {
        $dueOrders[] = $row;
    }
    if (!$dueOrders) {
        $conn->commit();
        return 0;
    }

    $update = $conn->prepare("UPDATE customer_orders SET status='Completed', updated_at=NOW() WHERE id=? AND status='Delivered' AND delivery_status='delivered'");
    $actorColumns = getDeliveryTrackingActorSelect($conn) === 'actor_type, actor_name';
    $tracking = $actorColumns
        ? $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, status, notes, actor_type, actor_name) VALUES (?, ?, 'auto_completed', 'Automatically completed after the customer confirmation period.', 'system', 'AgriFeeds system')")
        : $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, status, notes) VALUES (?, ?, 'auto_completed', 'Automatically completed after the customer confirmation period.')");
    if (!$update || !$tracking) {
        $conn->rollback();
        throw new RuntimeException('Unable to prepare delivered order auto-completion.');
    }

    $completed = 0;
    foreach ($dueOrders as $order) {
        $orderId = (int)$order['id'];
        $driverId = $order['driver_id'] !== null ? (int)$order['driver_id'] : null;
        $update->bind_param('i', $orderId);
        if (!$update->execute()) {
            $conn->rollback();
            throw new RuntimeException('Unable to auto-complete a delivered order.');
        }
        if ($update->affected_rows === 1) {
            $tracking->bind_param('ii', $orderId, $driverId);
            if (!$tracking->execute()) {
                $conn->rollback();
                throw new RuntimeException('Unable to record automatic order completion.');
            }
            $completed++;
        }
    }

    $conn->commit();
    return $completed;
}
