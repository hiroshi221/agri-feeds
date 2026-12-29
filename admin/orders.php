<?php
require_once __DIR__ . '/../session_bootstrap.php';
ini_set('display_errors', '0');
require_once __DIR__ . '/../security_headers.php';
require_once '../db_conn.php';
require_once '../checkout_pricing_helper.php';
require_once '../bank_transfer_payment_helper.php';
require_once 'check_admin.php';
require_once '../csrf_helper.php';
require_once '../schedule_helper.php';

expireUnpaidBankTransfers($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review_bank_transfer') {
    require_csrf_token();
    header('Content-Type: application/json');
    $paymentId = (int)($_POST['bank_transfer_payment_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($paymentId < 1 || !in_array($decision, ['approved', 'rejected'], true)) {
        echo json_encode(['success' => false, 'message' => 'Choose a valid bank transfer review action.']);
        exit;
    }
    if ($decision === 'rejected' && ($reason === '' || strlen($reason) > 500)) {
        echo json_encode(['success' => false, 'message' => 'Enter a rejection reason of up to 500 characters.']);
        exit;
    }
    if (!$conn->begin_transaction()) {
        echo json_encode(['success' => false, 'message' => 'Unable to start the payment review.']);
        exit;
    }
    $paymentLookup = $conn->prepare("SELECT order_id, batch_id, customer_id FROM bank_transfer_payments WHERE bank_transfer_payment_id = ? AND status = 'pending' AND deadline_at > NOW() FOR UPDATE");
    if (!$paymentLookup) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to load the bank transfer for review.']);
        exit;
    }
    $paymentLookup->bind_param('i', $paymentId);
    if (!$paymentLookup->execute()) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to load the bank transfer for review.']);
        exit;
    }
    $bankPayment = $paymentLookup->get_result()->fetch_assoc();
    if (!$bankPayment) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'This bank transfer is no longer awaiting review.']);
        exit;
    }
    $reviewedBy = (int)$_SESSION['admin_id'];
    $paymentUpdate = $conn->prepare("UPDATE bank_transfer_payments SET status = ?, rejection_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE bank_transfer_payment_id = ? AND status = 'pending' AND deadline_at > NOW()");
    if (!$paymentUpdate) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to update the bank transfer review.']);
        exit;
    }
    $paymentUpdate->bind_param('ssii', $decision, $reason, $reviewedBy, $paymentId);
    if (!$paymentUpdate->execute() || $paymentUpdate->affected_rows !== 1) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to update the bank transfer review.']);
        exit;
    }
    $orderStatus = $decision === 'approved' ? 'Order Placed' : 'Payment rejected';
    $paymentStatus = $decision === 'approved' ? 'paid' : 'rejected';
    if (!empty($bankPayment['batch_id'])) {
        $orderUpdate = $conn->prepare('UPDATE customer_orders SET status = ?, payment_status = ?, updated_at = NOW() WHERE batch_id = ? AND customer_id = ? AND payment_mode = ?');
        $bankMode = CHECKOUT_BANK_TRANSFER_MODE;
    } else {
        $orderUpdate = $conn->prepare('UPDATE customer_orders SET status = ?, payment_status = ?, updated_at = NOW() WHERE id = ? AND customer_id = ? AND payment_mode = ?');
        $bankMode = CHECKOUT_BANK_TRANSFER_MODE;
    }
    if (!$orderUpdate) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to update the related bank transfer order.']);
        exit;
    }
    if (!empty($bankPayment['batch_id'])) {
        $orderUpdate->bind_param('sssis', $orderStatus, $paymentStatus, $bankPayment['batch_id'], $bankPayment['customer_id'], $bankMode);
    } else {
        $orderUpdate->bind_param('ssiis', $orderStatus, $paymentStatus, $bankPayment['order_id'], $bankPayment['customer_id'], $bankMode);
    }
    if (!$orderUpdate->execute() || $orderUpdate->affected_rows < 1) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to update the related bank transfer order.']);
        exit;
    }
    if (!$conn->commit()) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to finish the bank transfer review.']);
        exit;
    }

    try {
        require_once '../notifications_helper.php';
        $notificationTitle = $decision === 'approved' ? 'Bank transfer approved' : 'Bank transfer rejected';
        $notificationMessage = $decision === 'approved'
            ? 'Your bank transfer has been verified and your order is now placed.'
            : 'Your bank transfer was rejected: ' . $reason;
        createNotification($conn, 'customer', (int)$bankPayment['customer_id'], 'payment', $notificationTitle, $notificationMessage, 'customer_orders.php');
    } catch (Throwable $notificationError) {
        error_log('Bank transfer review notification failed: ' . $notificationError->getMessage());
    }
    echo json_encode(['success' => true]);
    exit;
}

function normalizeOrderStatus(string $status): string
{
    return [
        'Processing' => 'Order Confirmed',
        'Production' => 'Preparing Order',
    ][$status] ?? $status;
}

function getOrderStatusProgressIndex(string $status): int
{
    $flow = ['In Cart', 'Order Placed', 'Driver Assigned', 'Order Confirmed', 'Preparing Order', 'Ready for Pickup', 'Picked Up', 'Out for Delivery', 'Delivered', 'Completed'];
    return array_search(normalizeOrderStatus($status), $flow, true) ?: 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_estimate') {
    require_csrf_token();
    header('Content-Type: application/json');
    $orderId = (int)($_POST['order_id'] ?? 0);
    $workingDaysInput = trim((string)($_POST['working_days'] ?? ''));
    $completionDate = trim((string)($_POST['completion_date'] ?? ''));
    $order = $conn->query("SELECT customer_id, batch_id, created_at FROM customer_orders WHERE id = " . $orderId)->fetch_assoc();

    if (!$order) {
        echo json_encode(['success' => false, 'message' => 'Order not found.']);
        exit;
    }
    if ($completionDate !== '' && !DateTime::createFromFormat('Y-m-d', $completionDate)) {
        echo json_encode(['success' => false, 'message' => 'Enter a valid completion date.']);
        exit;
    }
    $workingDays = $workingDaysInput === '' ? null : max(1, min(365, (int)$workingDaysInput));
    if ($workingDays === null && $completionDate === '') {
        echo json_encode(['success' => false, 'message' => 'Set working days or a completion date.']);
        exit;
    }
    if ($workingDays !== null) {
        $completionDate = calculateEstimatedFinishDate($conn, date('Y-m-d', strtotime($order['created_at'])), $workingDays);
    }

    $where = !empty($order['batch_id']) ? 'batch_id = ?' : 'id = ?';
    $stmt = $conn->prepare("UPDATE customer_orders SET estimated_working_days = ?, estimated_finish_date = ?, updated_at = NOW() WHERE $where");
    if (!empty($order['batch_id'])) {
        $stmt->bind_param('iss', $workingDays, $completionDate, $order['batch_id']);
    } else {
        $stmt->bind_param('isi', $workingDays, $completionDate, $orderId);
    }
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Unable to update the order estimate.']);
        exit;
    }
    echo json_encode(['success' => true, 'estimated_finish_date' => $completionDate, 'working_days' => $workingDays]);
    exit;
}

// Handle status update via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    require_csrf_token();
    header('Content-Type: application/json');
    $id = (int)$_POST['order_id'];
    $status = $_POST['status'];
    $isAdminOverride = ($_POST['admin_override'] ?? '') === '1';
    $overrideReason = trim((string)($_POST['override_reason'] ?? ''));
    $cancellationReason = trim((string)($_POST['cancellation_reason'] ?? ''));
    $allowed = ['In Cart','Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Processing','Production','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed','Cancelled'];
    if (!in_array($status, $allowed)) {
        echo json_encode(['success' => false, 'message' => 'Invalid status']);
        exit;
    }
    if ($id < 1) {
        echo json_encode(['success' => false, 'message' => 'Select a valid order.']);
        exit;
    }
    if ($isAdminOverride && !isValidAdminDeliveryOverrideReason($overrideReason)) {
        echo json_encode(['success' => false, 'message' => 'Enter an override reason of up to 350 characters.']);
        exit;
    }
    $conn->begin_transaction();
    // Get order info + batch_id
    $orderInfoResult = $conn->query("SELECT customer_id, product_name, variant_name, batch_id, delivery_method, delivery_status, driver_id, status, payment_mode FROM customer_orders WHERE id = $id FOR UPDATE");
    $orderInfo = $orderInfoResult ? $orderInfoResult->fetch_assoc() : null;
    if (!$orderInfo) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Order not found.']);
        exit;
    }
    $requiresCompletionOverride = requiresAdminDeliveryCompletionOverride($orderInfo, $status);
    if ($requiresCompletionOverride) {
        if (!isValidAdminDeliveryOverrideReason($overrideReason)) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Enter an override reason of up to 350 characters.']);
            exit;
        }
        $isAdminOverride = true;
    }
    if ($status === 'Cancelled' && $orderInfo['delivery_method'] === 'Delivery'
        && ($cancellationReason === '' || strlen($cancellationReason) > 500)) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Enter a cancellation reason of up to 500 characters.']);
        exit;
    }
    if ($status === 'Completed' && $orderInfo['delivery_method'] === 'Delivery'
        && $orderInfo['status'] !== 'Completed' && !$isAdminOverride) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'The customer must confirm receipt before this delivery can be completed.']);
        exit;
    }
    if ($orderInfo['payment_mode'] === CHECKOUT_BANK_TRANSFER_MODE
        && in_array($orderInfo['status'], ['Awaiting payment verification', 'Payment rejected'], true)) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Review the bank transfer using the verification queue before changing this order status.']);
        exit;
    }
    $statusChanged = $orderInfo['status'] !== $status;
    if (in_array($orderInfo['status'], ['Completed', 'Cancelled'], true) && !$isAdminOverride) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Completed orders cannot be changed']);
        exit;
    }
    if (!$isAdminOverride && getOrderStatusProgressIndex($status) < getOrderStatusProgressIndex($orderInfo['status'])) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Order status cannot move backwards']);
        exit;
    }
    $batchId = $orderInfo['batch_id'] ?? null;

    $scheduledRelease = !empty($_POST['scheduled_release']) ? $_POST['scheduled_release'] : null;
    if ($batchId) {
        if ($status === 'Completed' && ($_POST['payment_completed'] ?? '') === '1') {
            $stmt = $conn->prepare("UPDATE customer_orders SET down_payment_amount = price * quantity, payment_status = 'paid', status = ?, updated_at = NOW() WHERE batch_id = ?");
            $stmt->bind_param('ss', $status, $batchId);
        } elseif ($scheduledRelease) {
            $stmt = $conn->prepare("UPDATE customer_orders SET status = ?, scheduled_release = ?, updated_at = NOW() WHERE batch_id = ?");
            $stmt->bind_param('sss', $status, $scheduledRelease, $batchId);
        } else {
            $stmt = $conn->prepare("UPDATE customer_orders SET status = ?, updated_at = NOW() WHERE batch_id = ?");
            $stmt->bind_param('ss', $status, $batchId);
        }
    } else {
        if ($status === 'Completed' && ($_POST['payment_completed'] ?? '') === '1') {
            $stmt = $conn->prepare("UPDATE customer_orders SET down_payment_amount = price * quantity, payment_status = 'paid', status = ?, updated_at = NOW() WHERE id = ?");
            $stmt->bind_param('si', $status, $id);
        } elseif ($scheduledRelease) {
            $stmt = $conn->prepare("UPDATE customer_orders SET status = ?, scheduled_release = ?, updated_at = NOW() WHERE id = ?");
            $stmt->bind_param('ssi', $status, $scheduledRelease, $id);
        } else {
            $stmt = $conn->prepare("UPDATE customer_orders SET status = ?, updated_at = NOW() WHERE id = ?");
            $stmt->bind_param('si', $status, $id);
        }
    }
    if (!$stmt || !$stmt->execute()) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Unable to update order status.']);
        exit;
    }

    if ($orderInfo['delivery_method'] === 'Delivery' && ($statusChanged || $requiresCompletionOverride)) {
        $deliveryStatusByOrderStatus = [
            'Order Placed' => 'pending',
            'Driver Assigned' => 'assigned',
            'Order Confirmed' => 'order_confirmed',
            'Processing' => 'order_confirmed',
            'Preparing Order' => 'preparing_order',
            'Production' => 'preparing_order',
            'Ready for Pickup' => 'ready_for_pickup',
            'Picked Up' => 'picked_up',
            'Out for Delivery' => 'out_for_delivery',
            'Delivered' => 'delivered',
            'Completed' => 'delivered',
            'Cancelled' => 'cancelled',
        ];
        $previousDeliveryStatus = (string)$orderInfo['delivery_status'];
        $nextDeliveryStatus = $deliveryStatusByOrderStatus[$status] ?? $previousDeliveryStatus;
        if ($status === 'Cancelled') {
            if (!empty($batchId)) {
                $releaseStmt = $conn->prepare("UPDATE customer_orders SET driver_id=NULL, delivery_status='cancelled', cancellation_reason=?, updated_at=NOW() WHERE batch_id=?");
                $releaseStmt->bind_param('ss', $cancellationReason, $batchId);
            } else {
                $releaseStmt = $conn->prepare("UPDATE customer_orders SET driver_id=NULL, delivery_status='cancelled', cancellation_reason=?, updated_at=NOW() WHERE id=?");
                $releaseStmt->bind_param('si', $cancellationReason, $id);
            }
            if (!$releaseStmt || !$releaseStmt->execute()) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Unable to cancel the delivery and release the rider.']);
                exit;
            }
            $nextDeliveryStatus = 'cancelled';
        }
        if ((int)($orderInfo['driver_id'] ?? 0) < 1
            && in_array($nextDeliveryStatus, ['assigned', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery'], true)) {
            $nextDeliveryStatus = $previousDeliveryStatus;
        }
        if ($nextDeliveryStatus !== $previousDeliveryStatus) {
            if (!empty($batchId)) {
                $deliveryUpdate = $conn->prepare("UPDATE customer_orders SET driver_id=IF(?='pending',NULL,driver_id), delivered_at=IF(?='delivered',COALESCE(delivered_at,NOW()),IF(delivery_status='delivered',NULL,delivered_at)), delivery_status=?, payment_status=IF(?='delivered' AND REPLACE(LOWER(REPLACE(payment_mode,' ','')),'(cod)','') IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status), updated_at=NOW() WHERE batch_id=?");
                if (!$deliveryUpdate) {
                    $conn->rollback();
                    echo json_encode(['success' => false, 'message' => 'Unable to prepare the delivery status synchronization.']);
                    exit;
                }
                $deliveryUpdate->bind_param('sssss', $nextDeliveryStatus, $nextDeliveryStatus, $nextDeliveryStatus, $nextDeliveryStatus, $batchId);
            } else {
                $deliveryUpdate = $conn->prepare("UPDATE customer_orders SET driver_id=IF(?='pending',NULL,driver_id), delivered_at=IF(?='delivered',COALESCE(delivered_at,NOW()),IF(delivery_status='delivered',NULL,delivered_at)), delivery_status=?, payment_status=IF(?='delivered' AND REPLACE(LOWER(REPLACE(payment_mode,' ','')),'(cod)','') IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status), updated_at=NOW() WHERE id=?");
                if (!$deliveryUpdate) {
                    $conn->rollback();
                    echo json_encode(['success' => false, 'message' => 'Unable to prepare the delivery status synchronization.']);
                    exit;
                }
                $deliveryUpdate->bind_param('ssssi', $nextDeliveryStatus, $nextDeliveryStatus, $nextDeliveryStatus, $nextDeliveryStatus, $id);
            }
            if (!$deliveryUpdate || !$deliveryUpdate->execute()) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Unable to synchronize delivery status.']);
                exit;
            }
        }
        $auditStatus = $isAdminOverride ? 'admin_override' : $nextDeliveryStatus;
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $adminName = 'Admin #' . $adminId;
        $auditNote = $requiresCompletionOverride
            ? buildAdminDeliveryCompletionAuditNote($overrideReason)
            : 'Admin #' . $adminId . ' changed order status from ' . $orderInfo['status'] . ' to ' . $status
                . '; delivery status ' . $previousDeliveryStatus . ' -> ' . $nextDeliveryStatus . '.'
                . ($isAdminOverride ? ' Override reason: ' . $overrideReason : '')
                . ($status === 'Cancelled' ? ' Cancellation reason: ' . $cancellationReason : '');
        $recordWhere = !empty($batchId) ? 'batch_id=?' : 'id=?';
        $recordType = !empty($batchId) ? 's' : 'i';
        $recordId = !empty($batchId) ? $batchId : $id;
        $logAuditFailure = static function (string $stage, ?mysqli_stmt $statement = null, ?Throwable $exception = null) use ($conn, $id): void {
            error_log(sprintf(
                'Delivery audit %s failed for order %d: connection MySQL %d: %s; statement MySQL %d: %s%s',
                $stage,
                $id,
                $conn->errno,
                $conn->error,
                $statement ? $statement->errno : 0,
                $statement ? $statement->error : '',
                $exception ? '; exception: ' . $exception->getMessage() : ''
            ));
        };
        $auditSql = "INSERT INTO delivery_tracking (order_id, driver_id, actor_type, actor_name, status, notes) "
            . "SELECT id, NULL, 'admin', ?, ?, ? FROM customer_orders WHERE $recordWhere";
        try {
            $auditStmt = $conn->prepare($auditSql);
        } catch (mysqli_sql_exception $exception) {
            $logAuditFailure('prepare', null, $exception);
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Could not prepare the delivery audit. Nothing was changed.']);
            exit;
        }
        if (!$auditStmt) {
            $logAuditFailure('prepare');
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Could not prepare the delivery audit. Nothing was changed.']);
            exit;
        }
        if ($recordType === 's') {
            $auditStmt->bind_param('ssss', $adminName, $auditStatus, $auditNote, $recordId);
        } else {
            $auditStmt->bind_param('sssi', $adminName, $auditStatus, $auditNote, $recordId);
        }
        try {
            $auditExecuted = $auditStmt->execute();
        } catch (mysqli_sql_exception $exception) {
            $logAuditFailure('insert', $auditStmt, $exception);
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Could not save the audit entry. Nothing was changed.']);
            exit;
        }
        if (!$auditExecuted || $auditStmt->affected_rows < 1) {
            $logAuditFailure('insert', $auditStmt);
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Could not save the audit entry. Nothing was changed.']);
            exit;
        }
        $stageNote = 'Admin override set delivery status to ' . $nextDeliveryStatus . '. Reason: ' . $overrideReason;
        if ($isAdminOverride) {
            $stageSql = "INSERT INTO delivery_tracking (order_id, driver_id, actor_type, actor_name, status, notes) "
                . "SELECT id, NULL, 'admin', ?, ?, ? FROM customer_orders WHERE $recordWhere";
            try {
                $overrideStageStmt = $conn->prepare($stageSql);
            } catch (mysqli_sql_exception $exception) {
                $logAuditFailure('history prepare', null, $exception);
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Could not prepare the overridden delivery history. Nothing was changed.']);
                exit;
            }
            if (!$overrideStageStmt) {
                $logAuditFailure('history prepare');
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Could not prepare the overridden delivery history. Nothing was changed.']);
                exit;
            }
            if ($recordType === 's') {
                $overrideStageStmt->bind_param('ssss', $adminName, $nextDeliveryStatus, $stageNote, $recordId);
            } else {
                $overrideStageStmt->bind_param('sssi', $adminName, $nextDeliveryStatus, $stageNote, $recordId);
            }
            try {
                $stageExecuted = $overrideStageStmt->execute();
            } catch (mysqli_sql_exception $exception) {
                $logAuditFailure('history insert', $overrideStageStmt, $exception);
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Could not save the overridden delivery history. Nothing was changed.']);
                exit;
            }
            if (!$stageExecuted || $overrideStageStmt->affected_rows < 1) {
                $logAuditFailure('history insert', $overrideStageStmt);
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Could not save the overridden delivery history. Nothing was changed.']);
                exit;
            }
        }
    }
    $conn->commit();
    
    // Notifications and SMS should not prevent the status change from succeeding.
    try {
    if ($orderInfo) {
        require_once '../notifications_helper.php';
        $varLabel = !empty($orderInfo['variant_name']) ? ' (' . $orderInfo['variant_name'] . ')' : '';
        createNotification($conn, 'customer', $orderInfo['customer_id'], 'status', 'Order ' . $status, 'Your order for ' . $orderInfo['product_name'] . $varLabel . ' is now ' . $status, 'customer_orders.php');

        // If Completed → send celebration message to customer chat
        if ($status === 'Completed') {
            $custId = (int)$orderInfo['customer_id'];
            $pName = $orderInfo['product_name'];
            $rateLink = 'customer_orders.php?rate=' . (int)$id;
            $celebMsg = "🎉🎊 Congratulations! Your order for {$pName} is now COMPLETED!\n\n" .
                "Thank you so much for choosing AgriFeeds Digital! We truly appreciate your trust in us. 🧡\n\n" .
                "⭐ How was your experience?\n" .
                "Please take a few moments to rate your product and delivery service:\n" .
                "👉 Tap to rate: {$rateLink}\n\n" .
                "We hope you love your order! If you need anything else, don't hesitate to reach out. 🙌\n\n" .
                "— AgriFeeds Digital Team ✨";
            $celebStmt = $conn->prepare("INSERT INTO customer_messages (customer_id, sender, message, sent_at) VALUES (?, 'admin', ?, NOW())");
            $celebStmt->bind_param('is', $custId, $celebMsg);
            $celebStmt->execute();

            createNotification($conn, 'customer', $custId, 'review', '🎉 Order Completed! Rate your product & service', 'Your AgriFeeds order for ' . $pName . ' is complete. Tap here to rate your product and service!', $rateLink);
        }

        // Send SMS notification if configured
        require_once '../classes/HttpSmsGateway.php';
        $smsGateway = new HttpSmsGateway($conn);
        $customer = $conn->query("SELECT username, phone FROM customer WHERE customer_id = " . (int)$orderInfo['customer_id'])->fetch_assoc();
        $smsConf = $smsGateway->getConfiguration();
        
        if ($customer && !empty($customer['phone']) && !empty($smsConf['gateway_type'])) {
            $custPhone = $customer['phone'];
            $custName = $customer['username'];
            $prodName = $orderInfo['product_name'] . $varLabel;
            
            if ($status === 'Ready for Pickup') {
                $remaining = 0;
                if (!empty($orderInfo['batch_id'])) {
                    $smsFinStmt = $conn->prepare('SELECT SUM(price * quantity) AS full_price, SUM(down_payment_amount) AS down_paid FROM customer_orders WHERE customer_id = ? AND batch_id = ?');
                    $smsFinStmt->bind_param('is', $orderInfo['customer_id'], $orderInfo['batch_id']);
                } else {
                    $smsFinStmt = $conn->prepare('SELECT SUM(price * quantity) AS full_price, SUM(down_payment_amount) AS down_paid FROM customer_orders WHERE customer_id = ? AND id = ?');
                    $smsFinStmt->bind_param('ii', $orderInfo['customer_id'], $id);
                }
                $smsFinStmt->execute();
                $smsFinRow = $smsFinStmt->get_result()->fetch_assoc();
                if ($smsFinRow && (float)$smsFinRow['down_paid'] > 0) {
                    $remaining = max(0, (float)$smsFinRow['full_price'] - (float)$smsFinRow['down_paid']);
                }
                if ($remaining > 0) {
                    $smsMsg = "Hello {$custName}! Your order for {$prodName} is ready for pickup. Remaining balance: ₱" . number_format($remaining, 2) . ". - AgriFeeds Digital";
                } else {
                    $smsMsg = "Hello {$custName}! Your order for {$prodName} is ready for pickup. - AgriFeeds Digital";
                }
            } else if ($status === 'Completed') {
                $smsMsg = "Hello {$custName}! Your order for {$prodName} is completed. Thank you for choosing AgriFeeds Digital! 🧡";
            } else {
                $smsMsg = "Hello {$custName}! Your order for {$prodName} is now {$status}. - AgriFeeds Digital";
            }
            
            $smsGateway->sendSMS($custPhone, $smsMsg);
        }
    }
    } catch (Throwable $notificationError) {
        error_log('Order status notification failed: ' . $notificationError->getMessage());
    }
    
    echo json_encode(['success' => true]);
    exit;
}

// Fetch all orders grouped by batch_id
$ordersRes = $conn->query("SELECT co.*, p.img AS product_image, c.username as customer_name, c.email as customer_email, c.phone as customer_phone, c.address as customer_address, d.full_name AS driver_name FROM customer_orders co LEFT JOIN product p ON co.product_id = p.product_id LEFT JOIN customer c ON co.customer_id = c.customer_id LEFT JOIN drivers d ON d.driver_id = co.driver_id ORDER BY co.created_at DESC");
$bankTransferOrders = [];
$bankTransferResult = $conn->query("
    SELECT bt.bank_transfer_payment_id, bt.order_id, bt.amount, bt.reference_number, bt.proof_path, bt.deadline_at,
           co.product_name, c.username AS customer_name
    FROM bank_transfer_payments bt
    INNER JOIN customer_orders co ON co.id = bt.order_id
    LEFT JOIN customer c ON c.customer_id = bt.customer_id
    WHERE bt.status = 'pending' AND bt.deadline_at > NOW()
    ORDER BY bt.created_at ASC
");
if (!$bankTransferResult) {
    throw new RuntimeException('Unable to load bank transfer verification queue.');
}
while ($bankTransferRow = $bankTransferResult->fetch_assoc()) {
    $bankTransferOrders[] = $bankTransferRow;
}
$rawOrders = [];
while ($row = $ordersRes->fetch_assoc()) {
    if ($row['delivery_method'] === 'Delivery'
        && $row['delivery_status'] === 'delivered'
        && !in_array($row['status'], ['Completed', 'Cancelled'], true)) {
        $row['status'] = 'Delivered';
    }
    $rawOrders[] = $row;
}

// Group into batches
$batchMap = [];
foreach ($rawOrders as $o) {
    $key = !empty($o['batch_id']) ? $o['batch_id'] : 'solo_' . $o['id'];
    if (!isset($batchMap[$key])) {
        $batchMap[$key] = [
            'first_id'            => $o['id'],
            'batch_id'            => $o['batch_id'] ?? null,
            'estimated_working_days' => $o['estimated_working_days'] ?? null,
            'customer_name'       => $o['customer_name'],
            'customer_email'      => $o['customer_email'],
            'customer_phone'      => $o['customer_phone'],
            'customer_address'    => $o['customer_address'],
            'product_name'        => $o['product_name'],
            'product_image'       => $o['product_image'] ?? '',
            'payment_mode'        => $o['payment_mode'],
            'gcash_reference'     => $o['gcash_reference'],
            'down_payment_amount' => 0.00,
            'delivery_fee'        => 0.00,
            'order_notes'         => $o['order_notes'],
            'status'              => $o['status'],
            'delivery_method'     => $o['delivery_method'] ?? 'Pickup',
            'delivery_status'     => $o['delivery_status'] ?? 'pending',
            'delivery_proof_image' => !empty($o['delivery_proof_image']),
            'proof_order_id'      => !empty($o['delivery_proof_image']) ? (int)$o['id'] : null,
            'delivered_at'        => $o['delivered_at'] ?? null,
            'driver_name'         => $o['driver_name'] ?? null,
            'created_at'          => $o['created_at'],
            'updated_at'          => $o['updated_at'],
            'scheduled_release'   => $o['scheduled_release'],
            'estimated_finish_date' => $o['estimated_finish_date'] ?? null,
            'items'               => [],
        ];
    }
    $batchMap[$key]['delivery_fee'] += (float)($o['delivery_fee'] ?? 0);
    if (!empty($o['updated_at']) && $o['updated_at'] > ($batchMap[$key]['updated_at'] ?? '')) {
        $batchMap[$key]['updated_at'] = $o['updated_at'];
    }
    $batchMap[$key]['down_payment_amount'] += (float)($o['down_payment_amount'] ?? 0);
    $batchMap[$key]['delivery_proof_image'] = $batchMap[$key]['delivery_proof_image']
        || !empty($o['delivery_proof_image']);
    if (!empty($o['delivery_proof_image'])) {
        $batchMap[$key]['proof_order_id'] = (int)$o['id'];
        $batchMap[$key]['delivered_at'] = $o['delivered_at'] ?? $batchMap[$key]['delivered_at'];
        $batchMap[$key]['driver_name'] = $o['driver_name'] ?? $batchMap[$key]['driver_name'];
    }
    $batchMap[$key]['items'][] = [
        'variant_name' => $o['variant_name'] ?? '',
        'size'         => $o['size'] ?? '',
        'quantity'     => $o['quantity'],
        'price'        => $o['price'],
        'payment_amount' => $o['down_payment_amount'],
    ];
}
$orders = array_values($batchMap);
foreach ($orders as &$order) {
    $allItemsFullyPaid = !empty($order['items']);
    $paymentTotal = 0;
    foreach ($order['items'] as $item) {
        $itemTotal = (float)$item['price'] * (int)$item['quantity'];
        $itemPaid = (float)$item['payment_amount'];
        $paymentTotal += $itemPaid;
        if ($itemTotal <= 0 || $itemPaid < $itemTotal) $allItemsFullyPaid = false;
    }
    $groupTotal = 0;
    foreach ($order['items'] as $item) {
        $groupTotal += (float)$item['price'] * (int)$item['quantity'];
    }
    $order['order_total'] = $groupTotal + (float)($order['delivery_fee'] ?? 0);
    $order['payment_total'] = $order['order_total'] > 0 ? min($paymentTotal, $order['order_total']) : $paymentTotal;
}
unset($order);

function getStatusBadge($status) {
    $status = normalizeOrderStatus((string)$status);
    $map = [
        'In Cart'          => 'badge-incart',
        'Order Placed'     => 'badge-incart',
        'Driver Assigned'  => 'badge-ready',
        'Order Confirmed'  => 'badge-processing',
        'Preparing Order'  => 'badge-production',
        'Ready for Pickup' => 'badge-ready',
        'Picked Up'        => 'badge-ready',
        'Out for Delivery' => 'badge-ready',
        'Delivered'        => 'badge-completed',
        'Completed'        => 'badge-completed',
        'Cancelled'        => 'badge-cancelled',
    ];
    return $map[$status] ?? 'badge-pending';
}

function isStatusBefore($status, $currentStatus) {
    return getOrderStatusProgressIndex((string)$status) < getOrderStatusProgressIndex((string)$currentStatus);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders - AgriFeeds Digital Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
    body { font-family: 'Inter', sans-serif; }
    .orders-table-wrap { background: #fff; border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06), 0 4px 16px rgba(0,0,0,0.04); overflow: hidden; border: 1px solid #f0f0f0; }
    .orders-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .orders-table thead th { background: #f8fafc; padding: 12px 16px; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; border-bottom: 2px solid #e2e8f0; text-align: left; white-space: nowrap; }
    .orders-table tbody tr { transition: all 0.15s ease; }
    .orders-table tbody tr.completed-row,
    .orders-table tbody tr.completed-row:hover { background: #f1f5f9; filter: grayscale(0.7); }
    .orders-table tbody tr.completed-row > td { color: #94a3b8; opacity: 0.78; }
    .orders-table tbody tr.completed-row .order-id-chip,
    .orders-table tbody tr.completed-row .customer-info .name,
    .orders-table tbody tr.completed-row .product-cell .prod-name,
    .orders-table tbody tr.completed-row .num-cell,
    .orders-table tbody tr.completed-row .price-cell,
    .orders-table tbody tr.completed-row .release-cell,
    .orders-table tbody tr.completed-row .date-cell { color: #94a3b8; }
    .orders-table tbody tr.completed-row .product-cell .variant-line,
    .orders-table tbody tr.completed-row .pmt-cell .pmt-amount { color: #a8b2bd; }
    .orders-table tbody tr.completed-row .pmt-cell .pmt-type,
    .orders-table tbody tr.completed-row .pmt-cell .pmt-ref,
    .orders-table tbody tr.completed-row .status-pill,
    .orders-table tbody tr.completed-row .action-select { opacity: 0.65; filter: grayscale(1); }
    .orders-table tbody tr.completed-row .action-select { background: #e2e8f0; color: #64748b; }
    .orders-table tbody tr.completed-row .details-button { color: #2563eb; opacity: 1; }
    .orders-table tbody tr:hover { background: #fafbff; }
    .orders-table tbody td { padding: 14px 16px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; font-size: 0.85rem; }
    .orders-table tbody tr:last-child td { border-bottom: none; }

    .order-id-chip { font-weight: 700; color: #1e293b; font-size: 0.82rem; }
    .order-id-chip .multi-badge { display: inline-block; background: #fff3ed; color: #ea580c; font-size: 0.6rem; font-weight: 700; padding: 1px 6px; border-radius: 8px; margin-left: 4px; vertical-align: middle; }
    .customer-info .name { font-weight: 600; color: #1e293b; font-size: 0.82rem; }
    .customer-info .email { color: #94a3b8; font-size: 0.72rem; }
    .product-cell .prod-name { font-weight: 600; color: #1e293b; }
    .product-variants-scroll { max-height: 116px; overflow-y: auto; padding-right: 5px; scrollbar-width: thin; scrollbar-color: #cbd5e1 transparent; }
    .product-variants-scroll::-webkit-scrollbar { width: 5px; }
    .product-variants-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 5px; }
    .product-cell .variant-line { font-size: 0.72rem; color: #ea580c; margin-top: 2px; }
    .product-cell .variant-line .meta { color: #94a3b8; }

    .num-cell { font-weight: 600; color: #334155; text-align: center; }
    .price-cell { font-weight: 700; color: #1e293b; white-space: nowrap; }
    .pmt-cell .pmt-amount { font-weight: 700; color: #16a34a; font-size: 0.78rem; }
    .pmt-cell .pmt-ref { font-size: 0.65rem; color: #94a3b8; }
    .pmt-cell .pmt-type { font-size: 0.62rem; font-weight: 700; color: #64748b; margin-bottom: 2px; }
    .release-cell { font-size: 0.78rem; color: #64748b; }
    .date-cell { font-size: 0.78rem; color: #94a3b8; }
    .notes-chip { display: inline-flex; align-items: center; gap: 3px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 2px 8px; font-size: 0.65rem; color: #64748b; cursor: help; max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-top: 4px; }

    /* Status badges */
    .status-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 12px; border-radius: 20px; font-size: 0.72rem; font-weight: 700; white-space: nowrap; }
    .status-pill .status-dot { width: 7px; height: 7px; border-radius: 50%; }
    .status-pill.s-incart { background: #f1f5f9; color: #64748b; }
    .status-pill.s-incart .status-dot { background: #94a3b8; }
    .status-pill.s-processing { background: #eff6ff; color: #2563eb; }
    .status-pill.s-processing .status-dot { background: #3b82f6; }
    .status-pill.s-production { background: #fffbeb; color: #d97706; }
    .status-pill.s-production .status-dot { background: #f59e0b; }
    .status-pill.s-ready { background: #f5f3ff; color: #7c3aed; }
    .status-pill.s-ready .status-dot { background: #8b5cf6; }
    .status-pill.s-completed { background: #f0fdf4; color: #16a34a; }
    .status-pill.s-completed .status-dot { background: #22c55e; }
    .status-pill.s-cancelled { background: #fef2f2; color: #dc2626; }
    .status-pill.s-cancelled .status-dot { background: #ef4444; }

    .action-select { font-size: 0.75rem; border: 1.5px solid #e2e8f0; border-radius: 10px; padding: 5px 10px; background: #fff; cursor: pointer; transition: all 0.15s; font-weight: 500; color: #334155; font-family: inherit; }
    .action-select:focus { outline: none; border-color: #ff6b35; box-shadow: 0 0 0 3px rgba(255,107,53,0.12); }
    .action-select:hover { border-color: #cbd5e1; }
    .action-select:disabled { background: #f1f5f9; border-color: #e2e8f0; color: #94a3b8; cursor: not-allowed; opacity: 0.75; }
    .action-select option:disabled { color: #94a3b8; background: #f1f5f9; }

    .orders-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px; }
    .orders-header h1 { font-size: 1.5rem; font-weight: 800; color: #0f172a; }
    .orders-header .subtitle { color: #94a3b8; font-size: 0.85rem; margin-top: 2px; }
    .orders-count { background: #f8fafc; border: 1px solid #e2e8f0; padding: 6px 14px; border-radius: 10px; font-size: 0.8rem; font-weight: 600; color: #64748b; }
    .orders-view-controls { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; }
    .orders-status-filter { border: 1px solid #e2e8f0; border-radius: 10px; padding: 7px 32px 7px 12px; background: #fff; color: #475569; font-size: 0.78rem; font-weight: 600; font-family: inherit; cursor: pointer; }
    .orders-status-filter:focus { outline: none; border-color: #ff6b35; box-shadow: 0 0 0 3px rgba(255,107,53,0.12); }
    .orders-pagination { display:flex; align-items:center; justify-content:flex-end; gap:8px; flex-wrap:wrap; background:#fff; border-top:1px solid #e2e8f0; padding:14px 16px; }
    .orders-pagination button { border:1px solid #e2e8f0; background:#fff; color:#475569; border-radius:8px; min-width:34px; height:34px; padding:0 10px; font-size:0.75rem; font-weight:700; cursor:pointer; transition:all 0.15s ease; }
    .orders-pagination button:hover:not(:disabled) { border-color:#cbd5e1; background:#f8fafc; }
    .orders-pagination button:disabled { opacity:0.45; cursor:not-allowed; }
    .orders-pagination button.is-active { background:#ff6b35; border-color:#ff6b35; color:#fff; box-shadow:0 8px 18px rgba(255,107,53,0.18); }
    .orders-pagination .page-info { color:#64748b; font-size:0.75rem; font-weight:600; margin-right:8px; }
    .status-breakdown { margin:0 0 18px; padding:14px 16px; background:#fff; border:1px solid #e2e8f0; border-radius:14px; }
    .status-breakdown-title { font-size:0.82rem; font-weight:800; color:#0f172a; margin-bottom:10px; }
    .status-breakdown-grid { display:grid; grid-template-columns:repeat(5,1fr); gap:8px; }
    .status-breakdown-item { padding:9px 10px; border-radius:10px; background:#f8fafc; }
    .status-breakdown-name { font-size:0.68rem; font-weight:800; color:#1e293b; }
    .status-breakdown-text { font-size:0.64rem; line-height:1.35; color:#64748b; margin-top:3px; }
    @media (max-width: 900px) { .status-breakdown-grid { grid-template-columns:repeat(2,1fr); } }
    .details-button { font-size: 0.72rem; color: #2563eb; font-weight: 600; background: transparent; border: 0; padding: 2px 0; cursor: pointer; text-align: left; }
    .details-button:hover { color: #1d4ed8; text-decoration: underline; }
    .details-modal { display: none; position: fixed; inset: 0; z-index: 9999; align-items: center; justify-content: center; padding: 1rem; background: rgba(15,23,42,0.55); backdrop-filter: blur(4px); }
    .details-panel { width: 100%; max-width: 620px; max-height: 90vh; overflow-y: auto; background: #fff; border-radius: 18px; box-shadow: 0 24px 70px rgba(15,23,42,0.25); }
    .details-header { display: flex; align-items: center; justify-content: space-between; padding: 1.25rem 1.4rem; border-bottom: 1px solid #e2e8f0; }
    .details-title { font-size: 1.05rem; font-weight: 800; color: #0f172a; }
    .details-close { border: 0; background: #f1f5f9; color: #64748b; width: 30px; height: 30px; border-radius: 50%; cursor: pointer; font-size: 1.1rem; }
    .details-body { padding: 1.25rem 1.4rem 1.4rem; }
    .details-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.8rem; margin-bottom: 1.1rem; }
    .details-item { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 0.7rem 0.8rem; }
    .details-label { color: #94a3b8; font-size: 0.62rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 0.2rem; }
    .details-value { color: #1e293b; font-size: 0.8rem; font-weight: 600; word-break: break-word; }
    .details-section-title { color: #64748b; font-size: 0.68rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; margin: 1rem 0 0.45rem; }
    .details-items { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; }
    .details-order-item { display: flex; justify-content: space-between; gap: 1rem; padding: 0.65rem 0.8rem; border-bottom: 1px solid #f1f5f9; font-size: 0.78rem; color: #334155; }
    .details-order-item:last-child { border-bottom: 0; }
    .details-payment { color: #16a34a; font-weight: 700; }
    .details-proof-thumb { display:block; width:min(160px, 100%); max-height:160px; object-fit:cover; border:1px solid #cbd5e1; border-radius:10px; cursor:zoom-in; }
    .details-proof-hint { color:#64748b; font-size:.72rem; margin-top:5px; }
    .proof-lightbox { position:fixed; inset:0; z-index:11000; display:flex; align-items:center; justify-content:center; padding:5vh 5vw; background:rgba(8,12,16,.92); }
    .proof-lightbox img { max-width:90vw; max-height:90vh; object-fit:contain; border-radius:8px; }
    .proof-lightbox-close { position:absolute; top:16px; right:18px; width:44px; height:44px; border:1px solid rgba(255,255,255,.55); border-radius:50%; color:#fff; background:#ff6b35; font-size:1.6rem; cursor:pointer; }
    @media (max-width: 540px) { .details-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="bg-gray-50 admin-page">

<?php include 'sidebar.php'; ?>

<main class="ml-64 p-8 min-h-screen">
    <div class="orders-header">
        <div>
            <h1>Orders</h1>
            <p class="subtitle">Manage all customer orders</p>
        </div>
        <div class="orders-view-controls">
            <div class="orders-count"><?= count($orders) ?> total orders</div>
            <label>
                <span class="sr-only">Filter orders by status</span>
                <select id="orderStatusFilter" class="orders-status-filter" onchange="filterOrdersByStatus(this.value)">
                    <option value="all">All Orders</option>
                    <option value="In Cart">In Cart</option>
                    <option value="Order Placed">Order Placed</option>
                    <option value="Driver Assigned">Driver Assigned</option>
                    <option value="Order Confirmed">Order Confirmed</option>
                    <option value="Preparing Order">Preparing Order</option>
                    <option value="Ready for Pickup">Ready for Pickup</option>
                    <option value="Picked Up">Picked Up</option>
                    <option value="Out for Delivery">Out for Delivery</option>
                    <option value="Delivered">Delivered</option>
                    <option value="Completed">Completed</option>
                    <option value="Cancelled">Cancelled</option>
                </select>
            </label>
        </div>
    </div>

    <section class="orders-table-wrap" aria-labelledby="bankTransferQueueTitle" style="margin-bottom:1.25rem;">
        <div style="padding:1rem 1.25rem;font-weight:800;" id="bankTransferQueueTitle">Bank transfers awaiting verification</div>
        <table class="orders-table">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Customer / Product</th>
                    <th>Amount</th>
                    <th>Reference</th>
                    <th>Proof</th>
                    <th>Pay before</th>
                    <th>Review</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$bankTransferOrders): ?>
                    <tr><td colspan="7" class="text-center text-gray-400 py-6">No bank transfers awaiting verification.</td></tr>
                <?php else: ?>
                    <?php foreach ($bankTransferOrders as $bankTransfer): ?>
                        <tr>
                            <td><span class="order-id-chip">ORD-<?= str_pad((int)$bankTransfer['order_id'], 3, '0', STR_PAD_LEFT) ?></span></td>
                            <td><?= htmlspecialchars($bankTransfer['customer_name'] ?: 'Customer', ENT_QUOTES, 'UTF-8') ?><br><small><?= htmlspecialchars($bankTransfer['product_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></small></td>
                            <td>₱<?= number_format((float)$bankTransfer['amount'], 2) ?></td>
                            <td><?= htmlspecialchars($bankTransfer['reference_number'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if (!empty($bankTransfer['proof_path'])): ?>
                                    <?php $proofExtension = strtolower(pathinfo($bankTransfer['proof_path'], PATHINFO_EXTENSION)); ?>
                                    <a target="_blank" rel="noopener" href="payment_proof.php?id=<?= (int)$bankTransfer['bank_transfer_payment_id'] ?>">
                                        <?php if (in_array($proofExtension, ['jpg', 'jpeg', 'png'], true)): ?>
                                            <img src="payment_proof.php?id=<?= (int)$bankTransfer['bank_transfer_payment_id'] ?>" alt="Bank transfer proof" style="width:64px;height:64px;object-fit:cover;border-radius:6px;">
                                        <?php else: ?>
                                            <span class="details-button">View PDF proof</span>
                                        <?php endif; ?>
                                    </a>
                                <?php else: ?>
                                    <span>Not provided</span>
                                <?php endif; ?>
                            </td>
                            <td><?= date('M d, Y h:i A', strtotime($bankTransfer['deadline_at'])) ?></td>
                            <td>
                                <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
                                    <button type="button" class="details-button" onclick="reviewBankTransfer(<?= (int)$bankTransfer['bank_transfer_payment_id'] ?>,'approved')">Approve</button>
                                    <button type="button" class="details-button" onclick="reviewBankTransfer(<?= (int)$bankTransfer['bank_transfer_payment_id'] ?>,'rejected')">Reject</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </section>

    <div class="orders-table-wrap">
        <table class="orders-table admin-table">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Customer</th>
                    <th>Product / Variants</th>
                    <th style="text-align:center;">Qty</th>
                    <th>Total Price</th>
                    <th>Payment</th>
                    <th>Release</th>
                    <th>Status</th>
                    <th>Date</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr><td colspan="10" class="text-center text-gray-400 py-8">No orders found</td></tr>
                <?php else: ?>
                    <?php foreach ($orders as $o):
                        $totalQty   = array_sum(array_column($o['items'], 'quantity'));
                        $productSubtotal = array_sum(array_map(fn($it) => (float)$it['price'] * (int)$it['quantity'], $o['items']));
                        $deliveryFee = (float)($o['delivery_fee'] ?? 0);
                        $totalPrice = $productSubtotal + $deliveryFee;
                        $isMulti    = count($o['items']) > 1;
                        $paymentAmount = (float)($o['payment_total'] ?? $o['down_payment_amount'] ?? 0);
                        $isCashOnDelivery = isCashOnDeliveryPayment((string)$o['payment_mode']);
                        $isCashOnDeliverySplit = isCashOnDeliverySplitPayment((string)$o['payment_mode']);
                        $cashOnDeliverySettled = strtolower((string)($o['payment_status'] ?? '')) === 'paid'
                            || ($o['delivery_status'] ?? '') === 'delivered';
                        $paymentType = $isCashOnDelivery
                            ? ($cashOnDeliverySettled ? 'Paid at delivery' : 'Cash on Delivery')
                            : ($isCashOnDeliverySplit && $paymentAmount > 0
                                ? 'GCash Down Payment'
                                : ($paymentAmount <= 0
                                    ? 'No Payment'
                                    : ($totalPrice > 0 && $paymentAmount >= $totalPrice ? 'Full Payment' : 'Down Payment')));
                        $paymentMethodLabel = trim((string)($o['payment_mode'] ?? '')) ?: 'Not recorded';
                        $displayStatus = normalizeOrderStatus((string)$o['status']);
                    ?>
                    <tr class="<?= $o['status'] === 'Completed' ? 'completed-row' : '' ?>" data-order-status="<?= htmlspecialchars($displayStatus, ENT_QUOTES) ?>">
                        <td>
                            <span class="order-id-chip">ORD-<?= str_pad($o['first_id'], 3, '0', STR_PAD_LEFT) ?></span>
                            <?php if ($isMulti): ?><span class="order-id-chip"><span class="multi-badge"><?= count($o['items']) ?> items</span></span><?php endif; ?>
                        </td>
                        <td>
                            <div class="customer-info">
                                <div class="name"><?= htmlspecialchars($o['customer_name'] ?: 'Unknown') ?></div>
                                <div class="email"><?= htmlspecialchars($o['customer_email'] ?? '') ?></div>
                            </div>
                        </td>
                        <td>
                            <div class="product-cell">
                                <div class="prod-name"><?= htmlspecialchars($o['product_name']) ?></div>
                                <div class="product-variants-scroll">
                                    <?php foreach ($o['items'] as $it): ?>
                                        <div class="variant-line">
                                            <?= htmlspecialchars($it['variant_name'] ?: 'Default option') ?>
                                            <?php if (!empty($it['size'])): ?><span class="meta"> — <?= htmlspecialchars($it['size']) ?></span><?php endif; ?>
                                            <span class="meta"> ×<?= (int)$it['quantity'] ?></span>
                                            <?php if ($it['price'] > 0): ?><span class="meta"> @ ₱<?= number_format($it['price'],2) ?></span><?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </td>
                        <td class="num-cell"><?= $totalQty ?></td>
                        <td class="price-cell"><?= $totalPrice > 0 ? '₱'.number_format($totalPrice,2) : '<span style="color:#cbd5e1;">—</span>' ?><?php if ($deliveryFee > 0): ?><small style="display:block;color:#64748b;">Includes ₱<?= number_format($deliveryFee, 2) ?> delivery</small><?php endif; ?></td>
                        <td>
                            <div class="pmt-cell">
                            <div class="pmt-type"><?= htmlspecialchars($paymentMethodLabel, ENT_QUOTES, 'UTF-8') ?></div>
                            <?php if ($paymentAmount > 0): ?>
                                <div class="pmt-ref"><?= htmlspecialchars($paymentType, ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="pmt-amount">₱<?= number_format($paymentAmount,2) ?></div>
                                <?php if (!empty($o['gcash_reference'])): ?>
                                    <div class="pmt-ref">Ref: <?= htmlspecialchars($o['gcash_reference']) ?></div>
                                <?php endif; ?>
                                <?php if ($isCashOnDeliverySplit): ?>
                                    <div class="pmt-ref">Cash due on delivery: ₱<?= number_format(max(0, $totalPrice - $paymentAmount), 2) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <div class="pmt-ref"><?= htmlspecialchars($paymentType, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php if ($isCashOnDelivery && !$cashOnDeliverySettled): ?>
                                    <div class="pmt-ref">Cash due on delivery: ₱<?= number_format(max(0, $totalPrice - $paymentAmount), 2) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                            </div>
                        </td>
                        <td class="release-cell">
                            <?php if (!empty($o['estimated_finish_date'])): ?>
                                <div><?= date('M d, Y', strtotime($o['estimated_finish_date'])) ?></div>
                                <?php if (!empty($o['scheduled_release'])): ?><small>Release: <?= date('M d, Y', strtotime($o['scheduled_release'])) ?></small><?php endif; ?>
                            <?php elseif (!empty($o['scheduled_release'])): ?>
                                <?= date('M d, Y', strtotime($o['scheduled_release'])) ?>
                            <?php else: ?>
                                <span style="color:#cbd5e1;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                            $pillMap = ['In Cart'=>'s-incart','Awaiting payment verification'=>'s-processing','Payment rejected'=>'s-cancelled','Order Placed'=>'s-incart','Driver Assigned'=>'s-ready','Order Confirmed'=>'s-processing','Preparing Order'=>'s-production','Ready for Pickup'=>'s-ready','Picked Up'=>'s-ready','Out for Delivery'=>'s-ready','Delivered'=>'s-completed','Completed'=>'s-completed','Cancelled'=>'s-cancelled'];
                            $pillCls = $pillMap[$displayStatus] ?? 's-incart';
                            ?>
                            <span class="status-pill <?= $pillCls ?>"><span class="status-dot"></span><?= htmlspecialchars($displayStatus) ?></span>
                        </td>
                        <td class="date-cell"><?= date('M d, Y', strtotime($o['created_at'])) ?></td>
                        <td>
                            <div style="display:flex;flex-direction:column;gap:4px;">
                            <?php
                            $detailsData = [
                                'orderId' => 'ORD-' . str_pad($o['first_id'], 3, '0', STR_PAD_LEFT),
                                'orderDbId' => (int)$o['first_id'],
                                'batchId' => $o['batch_id'] ?? null,
                                'deliveryMethod' => $o['delivery_method'] ?? 'Pickup',
                                'deliveryStatus' => $o['delivery_status'] ?? 'pending',
                                'proofAvailable' => !empty($o['delivery_proof_image']),
                                'proofOrderId' => (int)($o['proof_order_id'] ?? $o['first_id']),
                                'deliveredAt' => $o['delivered_at'] ?? null,
                                'driverName' => $o['driver_name'] ?? null,
                                'updatedAt' => $o['updated_at'] ?? null,
                                'workingDays' => $o['estimated_working_days'] ?? null,
                                'status' => $o['status'],
                                'productName' => $o['product_name'],
                                'productImage' => $o['product_image'] ?? '',
                                'estimatedFinishDate' => $o['estimated_finish_date'] ?? null,
                                'scheduledRelease' => $o['scheduled_release'] ?? null,
                                'customerName' => $o['customer_name'] ?: 'Unknown',
                                'customerEmail' => $o['customer_email'] ?? '',
                                'customerPhone' => $o['customer_phone'] ?? '',
                                'customerAddress' => $o['customer_address'] ?? '',
                                'paymentMode' => $isCashOnDeliverySplit ? 'GCash deposit + Cash on delivery' : $paymentMethodLabel,
                                'paymentType' => $paymentType,
                                'paymentStatus' => (string)($o['payment_status'] ?? 'pending'),
                                'paymentAmount' => $paymentAmount,
                                'totalPrice' => $totalPrice,
                                'deliveryFee' => $deliveryFee,
                                'cashDueAmount' => ($isCashOnDelivery || $isCashOnDeliverySplit) && !$cashOnDeliverySettled
                                    ? max(0, $totalPrice - $paymentAmount)
                                    : 0,
                                'items' => $o['items'],
                            ];
                            ?>
                            <button type="button" class="details-button" onclick='openOrderDetails(<?= htmlspecialchars(json_encode($detailsData), ENT_QUOTES) ?>)'>View Details</button>
                                <select class="action-select status-select"
                                    data-order-id="<?= $o['first_id'] ?>"
                                    data-delivery-method="<?= htmlspecialchars($o['delivery_method'] ?? 'Pickup', ENT_QUOTES) ?>"
                                    data-delivery-status="<?= htmlspecialchars($o['delivery_status'] ?? 'pending', ENT_QUOTES) ?>"
                                    data-original="<?= htmlspecialchars($displayStatus) ?>"
                                    data-payment-amount="<?= $paymentAmount ?>"
                                    data-total-price="<?= $totalPrice ?>"
                                    data-payment-mode="<?= htmlspecialchars(strtolower($o['payment_mode'] ?? ''), ENT_QUOTES) ?>"
                                        <?= ($o['payment_mode'] ?? '') === CHECKOUT_BANK_TRANSFER_MODE && in_array($o['status'], ['Awaiting payment verification', 'Payment rejected'], true) ? 'disabled' : '' ?>
                                        onchange="updateStatus(this)">
                                <?php foreach (['Awaiting payment verification','Payment rejected','Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed'] as $flowStatus): ?>
                                    <option value="<?= $flowStatus ?>" <?= $displayStatus === $flowStatus ? 'selected' : '' ?> <?= isStatusBefore($flowStatus, $displayStatus) ? 'disabled' : '' ?>><?= $flowStatus ?></option>
                                <?php endforeach; ?>
                                <option value="Cancelled" <?= $displayStatus === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
                            </select>
                            <?php if (($o['delivery_method'] ?? '') === 'Delivery'): ?>
                                <button type="button" class="details-button admin-override-toggle" onclick="toggleDeliveryOverride(this)">Enable delivery override</button>
                            <?php endif; ?>
                            <?php if (!empty($o['order_notes'])): ?>
                                <span title="<?= htmlspecialchars($o['order_notes']) ?>" class="notes-chip">📝 <?= htmlspecialchars(mb_substr($o['order_notes'],0,20)) ?>...</span>
                            <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <div id="ordersPagination" class="orders-pagination" aria-live="polite"></div>
    </div>
</main>

<div id="orderDetailsModal" class="details-modal" onclick="if(event.target===this)closeOrderDetails()">
    <div class="details-panel">
        <div class="details-header">
            <div class="details-title">Order Details</div>
            <button type="button" class="details-close" onclick="closeOrderDetails()" title="Close">&times;</button>
        </div>
        <div id="orderDetailsBody" class="details-body"></div>
    </div>
</div>

<script>
const csrfToken = <?= json_encode(csrf_token()) ?>;

function reviewBankTransfer(paymentId, decision) {
    let reason = '';
    if (decision === 'rejected') {
        reason = (window.prompt('Enter the reason for rejecting this bank transfer:') || '').trim();
        if (!reason) {
            showToast('Reason required', 'Enter a rejection reason for the customer.', 'error');
            return;
        }
        if (reason.length > 500) {
            showToast('Reason too long', 'Keep the rejection reason within 500 characters.', 'error');
            return;
        }
    } else if (!window.confirm('Approve this bank transfer and release the order for processing?')) {
        return;
    }

    const formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('action', 'review_bank_transfer');
    formData.append('bank_transfer_payment_id', String(paymentId));
    formData.append('decision', decision);
    formData.append('reason', reason);
    fetch('orders.php', { method: 'POST', body: formData })
        .then(response => response.json())
        .then(data => {
            if (!data.success) {
                showToast('Payment review failed', data.message || 'Unable to review this bank transfer.', 'error');
                return;
            }
            showToast('Bank transfer updated', decision === 'approved' ? 'Payment approved.' : 'Payment rejected.', 'success');
            window.location.reload();
        })
        .catch(() => showToast('Payment review failed', 'Unable to review this bank transfer. Try again.', 'error'));
}

function openOrderDetails(order) {
    window._estimateOrder = order;
    const money = value => '\u20b1' + Number(value || 0).toLocaleString('en-PH', {minimumFractionDigits: 2});
    const valueOrNA = value => escHtml(value || 'N/A');
    const formatDate = value => value ? new Date(value + 'T00:00:00').toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}) : 'Not set';
    const formatDateTime = value => value ? new Date(String(value).replace(' ', 'T')).toLocaleString('en-US', {month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'}) : 'Delivery time not recorded';
    const items = Array.isArray(order.items) ? order.items : [];
    const imagePath = path => '../' + escHtml(String(path).replace(/^\.\.\//, ''));
    const productImageHtml = order.productImage
        ? `<img src="${imagePath(order.productImage)}" alt="${valueOrNA(order.productName)}" style="width:180px;height:180px;object-fit:contain;border-radius:12px;border:1px solid #e2e8f0;background:#f8fafc;">`
        : '<div class="details-empty-image">No product image</div>';
    const proofUrl = '../delivery_proof.php?order_id=' + encodeURIComponent(Number(order.proofOrderId || order.orderDbId));
    const isDelivered = order.deliveryMethod === 'Delivery'
        && (order.deliveryStatus === 'delivered' || ['Delivered', 'Completed'].includes(order.status));
    const proofHtml = isDelivered
        ? `<div class="details-section-title">Proof of delivery</div><div class="details-item">${
            order.proofAvailable
                ? `<button type="button" class="admin-proof-open" data-proof-src="${escHtml(proofUrl)}" aria-label="Tap to enlarge proof of delivery"><img class="details-proof-thumb" src="${escHtml(proofUrl + '&thumbnail=1')}" alt="Proof of delivery" loading="lazy"></button><div class="details-proof-hint">Tap to enlarge</div>`
                : '<div class="details-value">No proof of delivery on file</div>'
        }<div class="details-value" style="margin-top:8px;">Delivered on ${escHtml(formatDateTime(order.deliveredAt))}</div><div class="details-value" style="margin-top:4px;">Rider: ${escHtml(order.driverName || 'Not recorded')}</div></div>`
        : '';
    const itemsHtml = items.length ? items.map(item => `
        <div class="details-order-item">
            <span>${escHtml(item.variant_name || 'Product')}${item.size ? ` &mdash; Size: ${escHtml(item.size)}` : ''}<div style="margin-top:2px;font-size:.72rem;">Quantity: ${Number(item.quantity || 0)}</div></span>
            <strong>${Number(item.price || 0) > 0 ? money(Number(item.price) * Number(item.quantity || 0)) : 'Price TBD'}</strong>
        </div>`).join('') : '<div class="details-order-item">No item details available</div>';
    const paymentAmount = Number(order.paymentAmount || 0);
    const paymentMethod = String(order.paymentMode || 'Not recorded');
    const paymentText = paymentAmount > 0
        ? `${escHtml(order.paymentType || 'Payment received')} · ${money(paymentAmount)}`
        : (Number(order.cashDueAmount || 0) > 0
            ? `${escHtml(order.paymentType || 'Payment due')} · ${money(order.cashDueAmount)} due`
            : escHtml(order.paymentType || 'No payment recorded'));
    const cashDueHtml = Number(order.cashDueAmount || 0) > 0
        ? `<div class="details-item"><div class="details-label">Cash due on delivery</div><div class="details-value">${money(order.cashDueAmount)}</div></div>`
        : '';
    const deliveryFeeHtml = Number(order.deliveryFee || 0) > 0
        ? `<div class="details-item"><div class="details-label">Delivery fee</div><div class="details-value">${money(order.deliveryFee)}</div></div>`
        : '';
    const deliveryHistorySection = order.deliveryMethod === 'Delivery'
        ? `<div class="details-section-title">Delivery Status History</div><div id="adminDeliveryHistory" class="details-items">Loading delivery history…</div>`
        : '';
    const currentDeliveryState = order.deliveryMethod === 'Delivery'
        ? `<div class="details-item"><div class="details-label">Delivery status</div><div class="details-value">${valueOrNA(order.deliveryStatus || 'pending')} · ${valueOrNA(order.updatedAt || 'No update time')}</div></div>`
        : '';

    document.getElementById('orderDetailsBody').innerHTML = `
        <div class="details-grid">
            <div class="details-item"><div class="details-label">Order ID</div><div class="details-value">${valueOrNA(order.orderId)}</div></div>
            <div class="details-item"><div class="details-label">Status</div><div class="details-value">${valueOrNA(order.status)}</div></div>
            ${currentDeliveryState}
            <div class="details-item"><div class="details-label">Product</div><div class="details-value">${valueOrNA(order.productName)}</div></div>
            <div class="details-item"><div class="details-label">Expected Finish</div><div class="details-value">${formatDate(order.estimatedFinishDate)}</div></div>
            <div class="details-item"><div class="details-label">Scheduled Release</div><div class="details-value">${formatDate(order.scheduledRelease)}</div></div>
            <div class="details-item"><div class="details-label">Order Total</div><div class="details-value">${money(order.totalPrice)}</div></div>
            ${deliveryFeeHtml}
            <div class="details-item"><div class="details-label">Payment method</div><div class="details-value details-payment">${escHtml(paymentMethod)}</div></div>
            <div class="details-item"><div class="details-label">Payment details</div><div class="details-value details-payment">${paymentText}</div></div>
            <div class="details-item"><div class="details-label">Payment status</div><div class="details-value">${escHtml(order.paymentStatus || 'pending')}</div></div>
            ${cashDueHtml}
        </div>
        <div class="details-section-title">Product Image</div>
        <div style="display:flex;gap:12px;align-items:center;margin-bottom:16px;">${productImageHtml}</div>
        ${proofHtml}
        <div class="details-section-title">Order Items</div>
        <div class="details-items">${itemsHtml}</div>
        <div class="details-section-title">Registered Customer Details</div>
        <div class="details-grid">
            <div class="details-item"><div class="details-label">Name</div><div class="details-value">${valueOrNA(order.customerName)}</div></div>
            <div class="details-item"><div class="details-label">Email</div><div class="details-value">${valueOrNA(order.customerEmail)}</div></div>
            <div class="details-item"><div class="details-label">Phone</div><div class="details-value">${valueOrNA(order.customerPhone)}</div></div>
            <div class="details-item"><div class="details-label">Address</div><div class="details-value">${valueOrNA(order.customerAddress)}</div></div>
        </div>
        ${deliveryHistorySection}
        <div style="display:flex;justify-content:flex-end;margin-top:18px;">
            <button type="button" class="details-button" onclick="openEstimateEditor(window._estimateOrder)">Edit Completion Estimate</button>
        </div>`;
    document.getElementById('orderDetailsModal').style.display = 'flex';
    const proofOpenButton = document.querySelector('#orderDetailsBody .admin-proof-open');
    if (proofOpenButton) {
        proofOpenButton.addEventListener('click', () => openAdminProofLightbox(proofOpenButton.dataset.proofSrc));
    }
    if (order.deliveryMethod === 'Delivery') loadAdminDeliveryHistory(Number(order.orderDbId));
}

function openAdminProofLightbox(imageUrl) {
    const previousFocus = document.activeElement;
    const previousOverflow = document.body.style.overflow;
    const overlay = document.createElement('div');
    overlay.className = 'proof-lightbox';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Proof of delivery image');

    const closeButton = document.createElement('button');
    closeButton.type = 'button';
    closeButton.className = 'proof-lightbox-close';
    closeButton.setAttribute('aria-label', 'Close proof image');
    closeButton.textContent = '×';
    const image = document.createElement('img');
    image.src = imageUrl;
    image.alt = 'Full-size proof of delivery';
    overlay.append(closeButton, image);

    const close = () => {
        document.removeEventListener('keydown', onKeyDown);
        overlay.remove();
        document.body.style.overflow = previousOverflow;
        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    };
    const onKeyDown = event => {
        if (event.key === 'Escape') close();
    };
    closeButton.addEventListener('click', close);
    overlay.addEventListener('click', event => {
        if (event.target === overlay) close();
    });
    document.addEventListener('keydown', onKeyDown);
    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';
    closeButton.focus();
}

async function loadAdminDeliveryHistory(orderId) {
    const container = document.getElementById('adminDeliveryHistory');
    if (!container || !orderId) return;
    try {
        const response = await fetch('poll_api.php?action=delivery_history&order_id=' + encodeURIComponent(orderId), {credentials: 'same-origin', cache: 'no-store'});
        const data = await response.json();
        if (!response.ok || !data.success || !Array.isArray(data.history)) throw new Error(data.error || 'Unable to load delivery history.');
        if (!data.history.length) {
            container.textContent = 'No delivery milestones have been recorded yet.';
            return;
        }
        const labels = {
            accepted: 'Accepted',
            order_confirmed: 'Order Confirmed',
            preparing_order: 'Preparing Order',
            ready_for_pickup: 'Ready for Pickup',
            picked_up: 'Picked Up',
            out_for_delivery: 'Out for Delivery',
            delivered: 'Delivered',
            admin_override: 'Admin Override'
        };
        container.innerHTML = data.history.map(event => `
            <div class="details-order-item">
                <span><strong>${escHtml(labels[event.status] || event.status)}</strong><div style="margin-top:3px;color:#64748b;font-size:.75rem;">${escHtml(event.recorded_at || '')}${event.order_id ? ' · Order #' + Number(event.order_id) : ''}</div>${event.notes ? `<div style="margin-top:3px;color:#475569;font-size:.75rem;">${escHtml(event.notes)}</div>` : ''}</span>
            </div>`).join('');
    } catch (error) {
        container.textContent = error.message || 'Unable to load delivery history.';
    }
}

function openEstimateEditor(order) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:10000;display:flex;align-items:center;justify-content:center;padding:1rem;';
    overlay.innerHTML = `
        <div style="background:#fff;border-radius:16px;padding:24px;width:400px;max-width:100%;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <h3 style="font-size:1.1rem;font-weight:700;color:#111827;margin:0 0 6px;">Edit Completion Estimate</h3>
            <p style="font-size:.8rem;color:#6b7280;margin:0 0 18px;">Set working days or enter a specific completion date. Working days skip weekends and configured holidays.</p>
            <label style="display:block;font-size:.8rem;font-weight:600;color:#374151;margin-bottom:5px;">Working days</label>
            <input type="number" id="estimateWorkingDays" min="1" max="365" value="${order.workingDays || ''}" placeholder="Example: 5" style="width:100%;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;margin-bottom:14px;box-sizing:border-box;">
            <div style="text-align:center;color:#9ca3af;font-size:.75rem;margin:-4px 0 12px;">or</div>
            <label style="display:block;font-size:.8rem;font-weight:600;color:#374151;margin-bottom:5px;">Completion date</label>
            <input type="date" id="estimateCompletionDate" value="${order.estimatedFinishDate || ''}" style="width:100%;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;margin-bottom:20px;box-sizing:border-box;">
            <div style="display:flex;gap:10px;">
                <button type="button" onclick="this.closest('div[style*=fixed]').remove()" style="flex:1;padding:10px;border:1px solid #e5e7eb;border-radius:8px;background:#f9fafb;color:#374151;font-weight:600;cursor:pointer;">Cancel</button>
                <button type="button" onclick="saveEstimate(${Number(order.orderDbId || 0)}, this)" style="flex:1.5;padding:10px;border:0;border-radius:8px;background:#ff6b35;color:#fff;font-weight:700;cursor:pointer;">Save Estimate</button>
            </div>
        </div>`;
    document.body.appendChild(overlay);
}

function saveEstimate(orderId, button) {
    const overlay = button.closest('div[style*=fixed]');
    const workingDays = overlay.querySelector('#estimateWorkingDays').value.trim();
    const completionDate = overlay.querySelector('#estimateCompletionDate').value;
    if (!workingDays && !completionDate) {
        showToast('Missing estimate', 'Set working days or a completion date.', 'error');
        return;
    }
    const formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('action', 'update_estimate');
    formData.append('order_id', orderId);
    formData.append('working_days', workingDays);
    formData.append('completion_date', completionDate);
    button.disabled = true;
    button.textContent = 'Saving...';
    fetch('orders.php', {method:'POST', body:formData})
        .then(response => response.json())
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Unable to update estimate.');
            overlay.remove();
            showToast('Estimate Updated', 'The order completion estimate was updated.', 'success');
            setTimeout(() => window.location.reload(), 500);
        })
        .catch(error => {
            showToast('Update Failed', error.message, 'error');
            button.disabled = false;
            button.textContent = 'Save Estimate';
        });
}

function closeOrderDetails() {
    document.getElementById('orderDetailsModal').style.display = 'none';
}

const ORDER_PAGE_SIZE = 10;
const orderPageState = { all: 1 };

function getOrderRowsForStatus(status) {
    return Array.from(document.querySelectorAll('.orders-table tbody tr[data-order-status]')).filter(row => {
        return status === 'all' || row.dataset.orderStatus === status;
    });
}

function renderOrderPagination(status) {
    const rows = getOrderRowsForStatus(status);
    const totalPages = Math.max(1, Math.ceil(rows.length / ORDER_PAGE_SIZE));
    const currentPage = Math.min(Math.max(1, orderPageState[status] || 1), totalPages);
    orderPageState[status] = currentPage;

    const pagination = document.getElementById('ordersPagination');
    if (!pagination) return;

    if (rows.length === 0) {
        pagination.innerHTML = '<span class="page-info">No orders</span>';
        return;
    }

    const startIndex = (currentPage - 1) * ORDER_PAGE_SIZE;
    const endIndex = Math.min(startIndex + ORDER_PAGE_SIZE, rows.length);

    let startPage = Math.max(1, currentPage - 2);
    let endPage = Math.min(totalPages, startPage + 4);
    if (endPage - startPage < 4) {
        startPage = Math.max(1, endPage - 4);
    }

    const pageButtons = [];
    for (let page = startPage; page <= endPage; page++) {
        pageButtons.push(`<button type="button" class="${page === currentPage ? 'is-active' : ''}" data-page="${page}" ${page === currentPage ? 'disabled' : ''}>${page}</button>`);
    }

    pagination.innerHTML = `
        <span class="page-info">Showing ${startIndex + 1}-${endIndex} of ${rows.length}</span>
        <button type="button" data-page="prev" ${currentPage === 1 ? 'disabled' : ''}>&laquo;</button>
        ${pageButtons.join('')}
        <button type="button" data-page="next" ${currentPage === totalPages ? 'disabled' : ''}>&raquo;</button>
    `;

    pagination.querySelectorAll('button[data-page]').forEach(button => {
        button.addEventListener('click', () => {
            const target = button.dataset.page;
            if (target === 'prev') {
                orderPageState[status] = Math.max(1, currentPage - 1);
            } else if (target === 'next') {
                orderPageState[status] = Math.min(totalPages, currentPage + 1);
            } else {
                orderPageState[status] = Number(target);
            }
            filterOrdersByStatus(status);
        });
    });
}

function filterOrdersByStatus(status) {
    const allRows = Array.from(document.querySelectorAll('.orders-table tbody tr[data-order-status]'));
    const filteredRows = allRows.filter(row => status === 'all' || row.dataset.orderStatus === status);
    const totalPages = Math.max(1, Math.ceil(filteredRows.length / ORDER_PAGE_SIZE));
    const currentPage = Math.min(Math.max(1, orderPageState[status] || 1), totalPages);
    orderPageState[status] = currentPage;

    const startIndex = (currentPage - 1) * ORDER_PAGE_SIZE;
    const endIndex = startIndex + ORDER_PAGE_SIZE;

    allRows.forEach(row => {
        const matches = status === 'all' || row.dataset.orderStatus === status;
        row.hidden = !matches;
        if (matches) {
            const rowIndex = filteredRows.indexOf(row);
            row.hidden = rowIndex < startIndex || rowIndex >= endIndex;
        }
    });

    renderOrderPagination(status);
}

function lockCompletedStatuses() {
    const statusFlow = ['In Cart', 'Order Placed', 'Order Confirmed', 'Preparing Order', 'Ready for Pickup', 'Delivered', 'Completed'];
    document.querySelectorAll('.status-select').forEach(select => {
        if (select.dataset.overrideEnabled === 'true') return;
        const currentIndex = orderStatusProgressIndex(select.dataset.original || select.value);
        if (currentIndex < 0) return;
        Array.from(select.options).forEach(option => {
            const optionIndex = orderStatusProgressIndex(option.value);
            option.disabled = optionIndex >= 0 && optionIndex < currentIndex;
        });
    });
}

function toggleDeliveryOverride(button) {
    const select = button.parentElement.querySelector('.status-select');
    if (!select) return;
    const enabled = select.dataset.overrideEnabled !== 'true';
    select.dataset.overrideEnabled = enabled ? 'true' : 'false';
    select.disabled = !enabled;
    Array.from(select.options).forEach(option => { option.disabled = false; });
    button.textContent = enabled ? 'Override enabled · lock' : 'Enable delivery override';
    button.style.color = enabled ? '#b45309' : '';
}

function updateStatus(select) {
    const orderId = select.dataset.orderId;
    const status = select.value;
    const needsCancellationReason = status === 'Cancelled' && select.dataset.deliveryMethod === 'Delivery';
    const needsCompletionOverride = status === 'Completed'
        && select.dataset.deliveryMethod === 'Delivery'
        && select.dataset.deliveryStatus !== 'delivered';
    const manualOverride = select.dataset.overrideEnabled === 'true';
    const originalValue = select.getAttribute('data-original') || '';
    const paymentAmount = parseFloat(select.dataset.paymentAmount) || 0;
    const totalPrice = parseFloat(select.dataset.totalPrice) || 0;
    const hasRemainingBalance = totalPrice > 0 && paymentAmount < totalPrice;
    const remainingBalance = Math.max(totalPrice - paymentAmount, 0);
    // Revert select visually until confirmed
    select.value = originalValue;

    let overrideReason = '';
    if (manualOverride || needsCompletionOverride) {
        const reason = prompt('Enter the reason for this delivery status override:');
        if (!reason || !reason.trim()) {
            showToast('Override cancelled', 'A reason is required for an audited delivery override.', 'warning');
            return;
        }
        overrideReason = reason.trim();
    }

    let cancellationReason = '';
    if (needsCancellationReason) {
        cancellationReason = prompt('Enter the reason for cancelling this delivery:') || '';
        if (!cancellationReason.trim()) {
            showToast('Cancellation cancelled', 'A cancellation reason is required.', 'warning');
            return;
        }
    }

    if (manualOverride) {
        _doUpdateStatus(orderId, status, null, false, true, overrideReason, cancellationReason.trim());
        return;
    }

    if (status === 'Ready for Pickup') {
        showReleaseDateModal(orderId, status);
        return;
    }

    if (status === 'Completed' && hasRemainingBalance) {
        showConfirm({
            title: 'Remaining Balance Required',
            message: 'This order still has a remaining balance of <strong>₱' + remainingBalance.toFixed(2) + '</strong>. Please confirm that the customer has already paid the remaining amount before proceeding.',
            type: 'warning',
            confirmText: 'Yes, Remaining Balance Received',
            onConfirm: () => { _doUpdateStatus(orderId, status, null, true, needsCompletionOverride, overrideReason); },
        });
        return;
    }

    showConfirm({
        title: 'Update Order Status?',
        message: 'Change order #' + orderId + ' status to <strong>' + status + '</strong>.',
        type: status === 'Cancelled' ? 'danger' : status === 'Completed' ? 'success' : 'warning',
        confirmText: 'Update',
        onConfirm: () => { _doUpdateStatus(orderId, status, null, false, needsCompletionOverride, overrideReason, cancellationReason.trim()); },
    });
}

function showReleaseDateModal(orderId, status) {
    const today = new Date().toISOString().split('T')[0];
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:9999;display:flex;align-items:center;justify-content:center;';
    overlay.innerHTML = `
        <div style="background:#fff;border-radius:16px;padding:2rem;width:380px;max-width:94vw;box-shadow:0 20px 60px rgba(0,0,0,0.2);">
            <h3 style="font-size:1.1rem;font-weight:700;margin-bottom:0.5rem;">Set Ready for Pickup</h3>
            <p style="color:#6b7280;font-size:0.85rem;margin-bottom:1.25rem;">Order #${orderId} &mdash; Set an optional scheduled release/pickup date for the customer.</p>
            <label style="display:block;font-size:0.8rem;font-weight:600;color:#374151;margin-bottom:0.4rem;">Scheduled Release Date <span style="color:#9ca3af;">(optional)</span></label>
            <input type="date" id="releaseDate" min="${today}" style="width:100%;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:0.9rem;outline:none;margin-bottom:1.25rem;">
            <div style="display:flex;gap:0.75rem;">
                <button onclick="this.closest('div[style*=fixed]').remove()" style="flex:1;padding:10px;border:1px solid #e5e7eb;border-radius:8px;font-size:0.85rem;font-weight:600;background:#f9fafb;cursor:pointer;color:#374151;">Cancel</button>
                <button onclick="_confirmReleaseDate(${orderId}, '${status}', this)" style="flex:2;padding:10px;background:linear-gradient(135deg,#ff6b35,#e55a2b);border:none;border-radius:8px;font-size:0.85rem;font-weight:700;color:#fff;cursor:pointer;">Confirm Ready for Pickup</button>
            </div>
        </div>`;
    document.body.appendChild(overlay);
}

function _confirmReleaseDate(orderId, status, btn) {
    const releaseDate = document.getElementById('releaseDate').value || null;
    btn.closest('div[style*=fixed]').remove();
    _doUpdateStatus(orderId, status, releaseDate, false);
}

function _doUpdateStatus(orderId, status, scheduledRelease, paymentCompleted, adminOverride = false, overrideReason = '', cancellationReason = '') {
    const formData = new FormData();
    formData.append('action', 'update_status');
    formData.append('order_id', orderId);
    formData.append('status', status);
    formData.append('csrf_token', csrfToken);
    if (scheduledRelease) formData.append('scheduled_release', scheduledRelease);
    if (paymentCompleted) formData.append('payment_completed', '1');
    if (adminOverride) {
        formData.append('admin_override', '1');
        formData.append('override_reason', overrideReason);
    }
    if (cancellationReason) formData.append('cancellation_reason', cancellationReason);

    fetch('orders.php', { method: 'POST', body: formData })
        .then(async response => {
            const text = await response.text();
            let data;
            try {
                const jsonStart = text.indexOf('{');
                const jsonEnd = text.lastIndexOf('}');
                if (jsonStart < 0 || jsonEnd < jsonStart) throw new Error('No JSON response');
                data = JSON.parse(text.slice(jsonStart, jsonEnd + 1));
            } catch (error) {
                throw new Error(response.redirected ? 'Your admin session expired. Refresh the page and try again.' : 'The server returned an unexpected response.');
            }
            if (!response.ok) throw new Error(data.message || 'Unable to update order status.');
            return data;
        })
        .then(data => {
            if (data.success) {
                showToast('Status Updated', 'Order status changed to ' + status + '.', 'success');
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast('Error', data.message || 'Failed to update order status.', 'error');
            }
        })
        .catch(error => showToast('Error', error.message || 'Something went wrong.', 'error'));
}

function viewPhoto(src) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.85);z-index:9999;display:flex;align-items:center;justify-content:center;cursor:pointer;';
    overlay.onclick = () => overlay.remove();
    const img = document.createElement('img');
    img.src = src;
    img.style.cssText = 'max-width:85%;max-height:85%;border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,0.5);';
    overlay.appendChild(img);
    document.body.appendChild(overlay);
}

function playNewOrderSound() {
    try {
        const context = new (window.AudioContext || window.webkitAudioContext)();
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(880, context.currentTime);
        oscillator.frequency.setValueAtTime(1175, context.currentTime + 0.12);
        gain.gain.setValueAtTime(0.0001, context.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.18, context.currentTime + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.45);
        oscillator.connect(gain);
        gain.connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.45);
    } catch (error) {}
}

// ── Live polling for orders ──
let _lastOrderData = null;
let _isUpdating = false;

function getStatusBadgeClass(status) {
    const map = { 'In Cart': 'badge-incart', 'Order Placed': 'badge-incart', 'Order Confirmed': 'badge-processing', 'Processing': 'badge-processing', 'Preparing Order': 'badge-production', 'Production': 'badge-production', 'Ready for Pickup': 'badge-ready', 'Delivered': 'badge-completed', 'Completed': 'badge-completed', 'Cancelled': 'badge-cancelled' };
    return map[status] || 'badge-pending';
}

function normalizeOrderStatus(status) {
    return {'Processing':'Order Confirmed','Production':'Preparing Order'}[status] || status;
}

function orderStatusProgressIndex(status) {
    return ['In Cart','Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed'].indexOf(normalizeOrderStatus(status));
}

function escHtml(str) {
    const d = document.createElement('div'); d.textContent = str || ''; return d.innerHTML;
}

function buildOrderRow(o) {
    const orderId = String(o.id).padStart(3, '0');
    const displayStatus = normalizeOrderStatus(o.status);
    const bankPaymentLocked = o.payment_mode === 'Bank Transfer'
        && ['Awaiting payment verification', 'Payment rejected'].includes(o.status);
    const statusOpts = ['Awaiting payment verification','Payment rejected','Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed','Cancelled'];
    const flowStatuses = ['Awaiting payment verification','Payment rejected','Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed'];
    const currentStatusIndex = flowStatuses.indexOf(displayStatus);
    const optionsHtml = statusOpts.map(s => {
        const statusIndex = flowStatuses.indexOf(s);
        const disabled = statusIndex !== -1 && currentStatusIndex !== -1 && statusIndex < currentStatusIndex ? 'disabled' : '';
        return `<option value="${s}" ${displayStatus === s ? 'selected' : ''} ${disabled}>${s}</option>`;
    }).join('');
    const variantHtml = o.variant_name ? `<div class="product-variants-scroll"><div class="variant-line">${escHtml(o.variant_name)}${o.size ? `<span class="meta"> &mdash; Size: ${escHtml(o.size)}</span>` : ''}</div></div>` : '';
    const dateStr = new Date(o.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    const priceHtml = o.price > 0 ? `\u20b1${parseFloat(o.price).toFixed(2)}` : '<span style="color:#cbd5e1">&mdash;</span>';
    const totalPrice = parseFloat(o.batch_total_price ?? ((parseFloat(o.price) || 0) * (parseInt(o.quantity) || 0))) || 0;
    const paymentAmount = parseFloat(o.batch_payment_amount ?? o.down_payment_amount) || 0;
    const remainingBalance = Math.max(totalPrice - paymentAmount, 0);
    const paymentMode = String(o.payment_mode || '').trim().toLowerCase();
    const paymentMethodLabel = String(o.payment_mode || 'Not recorded');
    const isCashOnDelivery = ['cash on delivery (cod)', 'cash on delivery', 'cod'].includes(paymentMode);
    const cashOnDeliverySettled = String(o.payment_status || '').toLowerCase() === 'paid'
        || o.delivery_status === 'delivered';
    const paymentType = isCashOnDelivery
        ? (cashOnDeliverySettled ? 'Paid at delivery' : 'Cash on Delivery')
        : (paymentAmount <= 0 ? 'No Payment' : (totalPrice > 0 && paymentAmount >= totalPrice ? 'Full Payment' : 'Down Payment'));
    const cashDueAmount = (isCashOnDelivery || paymentMode.includes('gcash') && paymentMode.includes('cod'))
        && !cashOnDeliverySettled
        ? remainingBalance
        : 0;
    const payHtml = `<div class="pmt-type">${escHtml(paymentMethodLabel)}</div>`
        + (paymentAmount > 0
            ? `<div class="pmt-ref">${escHtml(paymentType)}</div><div class="pmt-amount">\u20b1${paymentAmount.toFixed(2)}</div>${remainingBalance > 0 ? `<div class="pmt-ref">Remaining: \u20b1${remainingBalance.toFixed(2)}</div>` : ''}${o.gcash_reference ? `<div class="pmt-ref">Ref: ${escHtml(o.gcash_reference)}</div>` : ''}`
            : `<div class="pmt-ref">${escHtml(paymentType)}</div>${cashDueAmount > 0 ? `<div class="pmt-ref">Cash due on delivery: \u20b1${cashDueAmount.toFixed(2)}</div>` : ''}`);
    const detailData = encodeURIComponent(JSON.stringify({
        orderId: 'ORD-' + orderId,
        orderDbId: Number(o.id),
        batchId: o.batch_id || null,
        status: o.status,
        deliveryMethod: o.delivery_method || 'Pickup',
        deliveryStatus: o.delivery_status || 'pending',
        updatedAt: o.updated_at || null,
        productName: o.product_name,
        customerName: o.customer_name || 'Unknown',
        customerEmail: o.customer_email || '',
        customerPhone: o.customer_phone || '',
        customerAddress: o.customer_address || '',
        paymentMode: paymentMethodLabel,
        paymentType: paymentType,
        paymentStatus: o.payment_status || 'pending',
        paymentAmount: paymentAmount,
        totalPrice: totalPrice,
        deliveryFee: Number(o.batch_delivery_fee ?? o.delivery_fee ?? 0),
        cashDueAmount: cashDueAmount,
        productImage: o.product_image || '',
        workingDays: o.estimated_working_days || null,
        estimatedFinishDate: o.estimated_finish_date || '',
        scheduledRelease: o.scheduled_release || '',
        items: [{ variant_name: o.variant_name || 'Product', size: o.size || '', quantity: o.quantity, price: o.price }]
    })).replace(/'/g, '%27');
    const releaseHtml = o.scheduled_release ? new Date(o.scheduled_release + 'T00:00:00').toLocaleDateString('en-US', { month:'short', day:'numeric', year:'numeric' }) : '<span style="color:#cbd5e1">&mdash;</span>';
    const notesHtml = o.order_notes ? `<span title="${escHtml(o.order_notes)}" class="notes-chip">\ud83d\udcdd ${escHtml(o.order_notes.substring(0,20))}...</span>` : '';
    const pillMap = {'In Cart':'s-incart','Awaiting payment verification':'s-processing','Payment rejected':'s-cancelled','Order Placed':'s-incart','Driver Assigned':'s-ready','Order Confirmed':'s-processing','Preparing Order':'s-production','Ready for Pickup':'s-ready','Picked Up':'s-ready','Out for Delivery':'s-ready','Delivered':'s-completed','Completed':'s-completed','Cancelled':'s-cancelled'};
    const pillCls = pillMap[displayStatus] || 's-incart';
    const multiHtml = o.items_count > 1 ? `<span class="order-id-chip"><span class="multi-badge">${o.items_count} items</span></span>` : '';

    const rowClass = displayStatus === 'Completed' ? 'completed-row' : '';
    return `<tr class="${rowClass}" data-order-status="${escHtml(displayStatus)}">
        <td><span class="order-id-chip">ORD-${orderId}</span>${multiHtml}</td>
        <td><div class="customer-info"><div class="name">${escHtml(o.customer_name || 'Unknown')}</div><div class="email">${escHtml(o.customer_email || '')}</div></div></td>
        <td><div class="product-cell"><div class="prod-name">${escHtml(o.product_name)}</div>${variantHtml}</div></td>
        <td class="num-cell">${o.quantity}</td>
        <td class="price-cell">${priceHtml}</td>
        <td><div class="pmt-cell">${payHtml}</div></td>
        <td class="release-cell">${releaseHtml}</td>
        <td><span class="status-pill ${pillCls}"><span class="status-dot"></span>${displayStatus}</span></td>
        <td class="date-cell">${dateStr}</td>
        <td><div style="display:flex;flex-direction:column;gap:4px;">
            <button type="button" class="details-button" onclick="openOrderDetails(JSON.parse(decodeURIComponent('${detailData}')))" >View Details</button>
            <select class="action-select status-select" data-order-id="${o.id}" data-delivery-method="${escHtml(o.delivery_method || 'Pickup')}" data-delivery-status="${escHtml(o.delivery_status || 'pending')}" data-payment-amount="${paymentAmount}" data-total-price="${totalPrice}" data-original="${escHtml(displayStatus)}" ${bankPaymentLocked ? 'disabled' : ''} onchange="updateStatus(this)">${optionsHtml}</select>
            ${o.delivery_method === 'Delivery' ? '<button type="button" class="details-button admin-override-toggle" onclick="toggleDeliveryOverride(this)">Enable delivery override</button>' : ''}
            ${notesHtml}
        </div></td>
    </tr>`;
}

function pollOrders() {
    if (_isUpdating) return;
    fetch('poll_api.php?action=orders')
        .then(r => r.json())
        .then(data => {
            const newOrders = data.orders;
            const newSnapshot = newOrders.map(o => ({ id: o.id, status: o.status }));

            // First poll: just seed the data, no notifications
            if (_lastOrderData === null) {
                _lastOrderData = newSnapshot;
                return;
            }

            const newMap = newOrders.map(o => o.id + ':' + o.status).join(',');
            const oldMap = _lastOrderData.map(o => o.id + ':' + o.status).join(',');

            if (newMap !== oldMap) {
                // Check for new orders
                const oldIds = new Set(_lastOrderData.map(o => o.id));
                const newIds = newOrders.filter(o => !oldIds.has(o.id));
                // Check for status changes
                const oldStatusMap = {};
                _lastOrderData.forEach(o => oldStatusMap[o.id] = o.status);
                const changed = newOrders.filter(o => oldStatusMap[o.id] && oldStatusMap[o.id] !== o.status);

                // Rebuild table
                const tbody = document.querySelector('.admin-table tbody');
                if (newOrders.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="10" class="text-center text-gray-400 py-8">No orders found</td></tr>';
                } else {
                    tbody.innerHTML = newOrders.map(buildOrderRow).join('');
                    filterOrdersByStatus(document.getElementById('orderStatusFilter')?.value || 'all');
                    lockCompletedStatuses();
                }

                // Update count
                const countEl = document.querySelector('.orders-count');
                if (countEl) countEl.textContent = data.count + ' total orders';

                // Toast notifications
                if (newIds.length > 0) {
                    playNewOrderSound();
                    showToast('New Order', newIds.length + ' new order' + (newIds.length > 1 ? 's' : '') + ' received!', 'info');
                }
                if (changed.length > 0) {
                    changed.forEach(o => {
                        showToast('Order Updated', 'ORD-' + String(o.id).padStart(3,'0') + ' is now ' + o.status, 'info');
                    });
                }

                _lastOrderData = newSnapshot;
            }
        })
        .catch(() => {});
}

setInterval(pollOrders, 5000);
lockCompletedStatuses();
filterOrdersByStatus(document.getElementById('orderStatusFilter')?.value || 'all');
</script>
</body>
</html>
