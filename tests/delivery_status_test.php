<?php

require_once __DIR__ . '/../delivery_status_helper.php';
require_once __DIR__ . '/../upload_helper.php';

$checks = [
    'delivery can be rated after rider marks it delivered' => isCustomerOrderRateable([
        'delivery_method' => 'Delivery',
        'delivery_status' => 'delivered',
        'status' => 'Delivered',
    ]),
    'receipt cannot be confirmed before delivery' => !canCustomerConfirmReceipt([
        'delivery_method' => 'Delivery',
        'status' => 'Out for Delivery',
        'delivery_status' => 'out_for_delivery',
    ]),
    'pickup can be rated after completion' => isCustomerOrderRateable([
        'delivery_method' => 'Pickup',
        'status' => 'Completed',
    ]),
    'delivery cannot be rated before delivery' => !isCustomerOrderRateable([
        'delivery_method' => 'Delivery',
        'delivery_status' => 'out_for_delivery',
        'status' => 'Out for Delivery',
    ]),
    'receipt can be confirmed only while awaiting customer confirmation' => canCustomerConfirmReceipt([
        'delivery_method' => 'Delivery',
        'status' => 'Delivered',
        'delivery_status' => 'delivered',
    ]),
    'receipt cannot be confirmed after completion' => !canCustomerConfirmReceipt([
        'delivery_method' => 'Delivery',
        'status' => 'Completed',
        'delivery_status' => 'delivered',
    ]),
    'single undelivered delivery completion requires an override' => requiresAdminDeliveryCompletionOverride([
        'delivery_method' => 'Delivery',
        'delivery_status' => 'out_for_delivery',
    ], 'Completed'),
    'delivered order completion does not require an override' => !requiresAdminDeliveryCompletionOverride([
        'delivery_method' => 'Delivery',
        'delivery_status' => 'delivered',
    ], 'Completed'),
    'pickup completion does not require a delivery override' => !requiresAdminDeliveryCompletionOverride([
        'delivery_method' => 'Pickup',
        'delivery_status' => 'pending',
    ], 'Completed'),
    'missing admin completion reason is rejected' => !isValidAdminDeliveryOverrideReason('   '),
    'admin completion reason keeps the 350 character limit' => isValidAdminDeliveryOverrideReason(str_repeat('r', 350))
        && !isValidAdminDeliveryOverrideReason(str_repeat('r', 351)),
    'admin completion audit note identifies delivery override' => buildAdminDeliveryCompletionAuditNote('Seller confirmed delivery')
        === 'Admin marked delivered on behalf of rider: Seller confirmed delivery',
    'Cash on Delivery COD suffix is recognized as COD' => isDeliveryCashOnDeliveryPaymentMode('Cash on Delivery (COD)'),
    'plain COD and GCash plus COD are recognized' => isDeliveryCashOnDeliveryPaymentMode('COD')
        && isDeliveryCashOnDeliveryPaymentMode('GCash+COD'),
    'non-COD payment is not recognized as COD' => !isDeliveryCashOnDeliveryPaymentMode('GCash'),
    'rider can complete own out-for-delivery order' => isRiderOwnedOutForDeliveryOrder([
        'driver_id' => 17,
        'delivery_method' => 'Delivery',
        'delivery_status' => 'out_for_delivery',
        'status' => 'Out for Delivery',
    ], 17),
    'rider cannot complete another rider order' => !isRiderOwnedOutForDeliveryOrder([
        'driver_id' => 18,
        'delivery_method' => 'Delivery',
        'delivery_status' => 'out_for_delivery',
        'status' => 'Out for Delivery',
    ], 17),
    'rider cannot complete before order is out for delivery' => !isRiderOwnedOutForDeliveryOrder([
        'driver_id' => 17,
        'delivery_method' => 'Delivery',
        'delivery_status' => 'picked_up',
        'status' => 'Picked Up',
    ], 17),
    'proof and customer receipt confirmation are both required' =>
        validateRiderDeliveryConfirmation('customer_received', false) !== null
        && validateRiderDeliveryConfirmation('', true) !== null
        && validateRiderDeliveryConfirmation('customer_received', true) === null,
    'delivered timeline step maps to rider delivery event' => getDeliveryTimelineStatus('Delivered') === 'delivered',
    'completed timeline step maps to customer confirmation' => getDeliveryTimelineStatus('Completed') === 'customer_confirmed',
    'proof upload size errors are explained' => str_contains(
        deliveryProofUploadErrorMessage(UPLOAD_ERR_INI_SIZE) ?? '',
        'smaller image'
    ),
    'partial proof upload can be retried' => str_contains(
        deliveryProofUploadErrorMessage(UPLOAD_ERR_PARTIAL) ?? '',
        'try again'
    ),
    'missing optional proof does not raise an upload error' => deliveryProofUploadErrorMessage(UPLOAD_ERR_NO_FILE) === null,
    'rider contact is hidden after delivery' => shouldHideRiderContact([
        'status' => 'Delivered',
        'delivery_status' => 'delivered',
    ]),
    'rider contact is hidden after customer completion' => shouldHideRiderContact([
        'status' => 'Completed',
        'delivery_status' => 'delivered',
    ]),
    'rider contact is hidden on cancelled orders' => shouldHideRiderContact([
        'status' => 'Cancelled',
        'delivery_status' => 'cancelled',
    ]),
    'rider contact remains visible during active delivery' => !shouldHideRiderContact([
        'status' => 'Out for Delivery',
        'delivery_status' => 'out_for_delivery',
    ]),
    'delivery is due after configured days' => isDeliveredAutoCompleteDue(
        '2026-11-01 11:14:00',
        3,
        '2026-11-04 11:14:00'
    ),
    'delivery is not due before configured days' => !isDeliveredAutoCompleteDue(
        '2026-11-02 11:14:00',
        3,
        '2026-11-04 11:14:00'
    ),
    'missing delivery timestamp cannot auto-complete' => !isDeliveredAutoCompleteDue(null, 3, '2026-11-04 11:14:00'),
];

$wrongTypeFile = tempnam(sys_get_temp_dir(), 'delivery-proof-type-');
file_put_contents($wrongTypeFile, 'not an image');
$checks['wrong proof file type is rejected'] = get_image_upload_extension($wrongTypeFile, 'proof.txt') === null;
unlink($wrongTypeFile);

$oversizedProofFile = tempnam(sys_get_temp_dir(), 'delivery-proof-size-');
$oversizedHandle = fopen($oversizedProofFile, 'wb');
ftruncate($oversizedHandle, 5242881);
fclose($oversizedHandle);
$checks['proof file over 5 MB is rejected'] = get_image_upload_extension($oversizedProofFile, 'proof.jpg') === null;
unlink($oversizedProofFile);

if (getenv('AGRIFEEDS_TEST_DB') === '1') {
    require __DIR__ . '/../db_conn.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $conn->query("CREATE TEMPORARY TABLE customer_orders (
        id INT PRIMARY KEY,
        batch_id VARCHAR(64) NULL,
        status VARCHAR(32) NOT NULL,
        delivery_method VARCHAR(16) NOT NULL,
        delivery_status VARCHAR(32) NOT NULL,
        delivered_at DATETIME NULL,
        payment_mode VARCHAR(64) NOT NULL,
        payment_status VARCHAR(16) NOT NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TEMPORARY TABLE delivery_tracking (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        driver_id INT NULL,
        actor_type VARCHAR(24) NOT NULL,
        actor_name VARCHAR(120) NULL,
        status VARCHAR(32) NOT NULL,
        notes VARCHAR(500) NULL
    ) ENGINE=InnoDB");
    $conn->query("INSERT INTO customer_orders VALUES
        (910001, NULL, 'Out for Delivery', 'Delivery', 'out_for_delivery', NULL, 'Cash on Delivery (COD)', 'pending'),
        (910002, 'delivery-test-batch', 'Out for Delivery', 'Delivery', 'out_for_delivery', NULL, 'Cash on Delivery (COD)', 'pending'),
        (910003, 'delivery-test-batch', 'Out for Delivery', 'Delivery', 'out_for_delivery', NULL, 'Cash on Delivery (COD)', 'pending')");

    $completeTestOrder = static function (mysqli $db, int $id, ?string $batchId, string $reason): int {
        $where = $batchId !== null ? 'batch_id=?' : 'id=?';
        $recordId = $batchId ?? $id;
        $recordType = $batchId !== null ? 's' : 'i';
        $update = $db->prepare("UPDATE customer_orders
            SET status='Completed', delivery_status='delivered', delivered_at=NOW(),
                payment_status=IF(REPLACE(LOWER(REPLACE(payment_mode,' ','')),'(cod)','')
                    IN ('cod','cashondelivery','gcash+cod'), 'paid', payment_status)
            WHERE $where");
        $update->bind_param($recordType, $recordId);
        $update->execute();

        $note = buildAdminDeliveryCompletionAuditNote($reason);
        $audit = $db->prepare("INSERT INTO delivery_tracking
            (order_id, driver_id, actor_type, actor_name, status, notes)
            SELECT id, NULL, 'admin', 'Admin #test', 'admin_override', ?
            FROM customer_orders WHERE $where");
        if ($batchId !== null) {
            $audit->bind_param('ss', $note, $recordId);
        } else {
            $audit->bind_param('si', $note, $recordId);
        }
        $audit->execute();
        return $audit->affected_rows;
    };

    $conn->begin_transaction();
    $singleAuditRows = $completeTestOrder($conn, 910001, null, 'Single order test');
    $single = $conn->query("SELECT status, delivery_status, payment_status, delivered_at
        FROM customer_orders WHERE id=910001")->fetch_assoc();
    $checks['single admin completion records audit, marks COD paid, and timestamps delivery'] =
        $singleAuditRows === 1 && $single['status'] === 'Completed'
        && $single['delivery_status'] === 'delivered' && $single['payment_status'] === 'paid'
        && !empty($single['delivered_at']);
    $conn->rollback();

    $conn->begin_transaction();
    $batchAuditRows = $completeTestOrder($conn, 910002, 'delivery-test-batch', 'Batch test');
    $batchCount = (int)$conn->query("SELECT COUNT(*) AS count FROM customer_orders
        WHERE batch_id='delivery-test-batch' AND status='Completed'
          AND delivery_status='delivered' AND payment_status='paid' AND delivered_at IS NOT NULL")
        ->fetch_assoc()['count'];
    $checks['batch admin completion records audit for each row and pays COD'] =
        $batchAuditRows === 2 && $batchCount === 2;
    $conn->rollback();

    $conn->query('DROP TEMPORARY TABLE delivery_tracking');
    $conn->query("CREATE TEMPORARY TABLE delivery_tracking (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        driver_id INT NULL,
        actor_type VARCHAR(24) NOT NULL,
        actor_name VARCHAR(120) NULL,
        status VARCHAR(32) NOT NULL,
        notes VARCHAR(500) NULL,
        CONSTRAINT reject_admin_audit CHECK (status <> 'admin_override')
    ) ENGINE=InnoDB");
    $conn->begin_transaction();
    $conn->query("UPDATE customer_orders SET status='Completed', delivery_status='delivered',
        delivered_at=NOW(), payment_status='paid' WHERE id=910001");
    $auditFailed = false;
    try {
        $completeTestOrder($conn, 910001, null, 'Forced audit failure');
    } catch (mysqli_sql_exception $exception) {
        $auditFailed = true;
    }
    $conn->rollback();
    $unchanged = $conn->query("SELECT status, delivery_status, payment_status, delivered_at
        FROM customer_orders WHERE id=910001")->fetch_assoc();
    $checks['audit insert failure rolls back the status and payment update'] =
        $auditFailed && $unchanged['status'] === 'Out for Delivery'
        && $unchanged['delivery_status'] === 'out_for_delivery'
        && $unchanged['payment_status'] === 'pending' && $unchanged['delivered_at'] === null;

    $conn->query('DROP TEMPORARY TABLE delivery_tracking');
    $conn->query('DROP TEMPORARY TABLE customer_orders');
    $conn->query("CREATE TEMPORARY TABLE customer_orders (
        id INT PRIMARY KEY,
        batch_id VARCHAR(64) NULL,
        customer_id INT NOT NULL,
        driver_id INT NOT NULL,
        delivery_method VARCHAR(16) NOT NULL,
        delivery_status VARCHAR(32) NOT NULL,
        status VARCHAR(32) NOT NULL,
        delivered_at DATETIME NULL,
        delivery_proof_image VARCHAR(255) NULL,
        updated_at DATETIME NULL,
        payment_mode VARCHAR(64) NOT NULL,
        payment_status VARCHAR(16) NOT NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TEMPORARY TABLE drivers (
        driver_id INT PRIMARY KEY,
        last_latitude DECIMAL(10,7) NULL,
        last_longitude DECIMAL(10,7) NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TEMPORARY TABLE delivery_tracking (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        driver_id INT NULL,
        actor_type VARCHAR(24) NOT NULL,
        actor_name VARCHAR(120) NULL,
        status VARCHAR(32) NOT NULL,
        latitude DECIMAL(10,7) NULL,
        longitude DECIMAL(10,7) NULL,
        notes VARCHAR(500) NULL
    ) ENGINE=InnoDB");
    $conn->query("CREATE TEMPORARY TABLE notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_type VARCHAR(16) NOT NULL,
        user_id INT NOT NULL,
        type VARCHAR(32) NOT NULL,
        title VARCHAR(120) NOT NULL,
        message TEXT NOT NULL,
        link VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB");
    $conn->query("INSERT INTO drivers VALUES (71, 14.5000000, 121.0000000)");
    $conn->query("INSERT INTO customer_orders
        (id,batch_id,customer_id,driver_id,delivery_method,delivery_status,status,payment_mode,payment_status)
        VALUES
        (910011,'driver-test-batch',42,71,'Delivery','out_for_delivery','Out for Delivery','Cash on Delivery (COD)','pending'),
        (910012,'driver-test-batch',42,71,'Delivery','out_for_delivery','Out for Delivery','Cash on Delivery (COD)','pending'),
        (910013,NULL,42,71,'Delivery','out_for_delivery','Out for Delivery','Cash on Delivery (COD)','pending')");

    $conn->begin_transaction();
    recordRiderDeliveryCompletion($conn, [910011, 910012], 71, 42, 910011, 'uploads/delivery_proofs/test-proof.jpg');
    $completedRows = (int)$conn->query("SELECT COUNT(*) AS count FROM customer_orders
        WHERE id IN (910011,910012) AND status='Completed' AND delivery_status='delivered'
        AND payment_status='paid' AND delivered_at IS NOT NULL
        AND delivery_proof_image='uploads/delivery_proofs/test-proof.jpg'")->fetch_assoc()['count'];
    $completionTracking = (int)$conn->query("SELECT COUNT(*) AS count FROM delivery_tracking
        WHERE order_id IN (910011,910012) AND driver_id=71 AND status='delivered'
        AND latitude=14.5000000 AND longitude=121.0000000")->fetch_assoc()['count'];
    $notificationCount = (int)$conn->query("SELECT COUNT(*) AS count FROM notifications
        WHERE user_id=42")->fetch_assoc()['count'];
    $ratingPrompt = (int)$conn->query("SELECT COUNT(*) AS count FROM notifications
        WHERE type='review' AND link='customer_orders.php?rate=910011'")->fetch_assoc()['count'];
    $checks['successful delivery completes batch, tracks rider location, and notifies customer'] =
        $completedRows === 2 && $completionTracking === 2 && $notificationCount === 2 && $ratingPrompt === 1;
    $conn->rollback();

    $conn->query('DROP TEMPORARY TABLE notifications');
    $conn->query('CREATE TEMPORARY TABLE notifications (id INT PRIMARY KEY) ENGINE=InnoDB');
    $rollbackProof = tempnam(sys_get_temp_dir(), 'delivery-proof-rollback-');
    file_put_contents($rollbackProof, 'test proof');
    $conn->begin_transaction();
    $databaseFailure = false;
    try {
        recordRiderDeliveryCompletion($conn, [910013], 71, 42, 910013, 'uploads/delivery_proofs/test-proof.jpg');
    } catch (Throwable $error) {
        $databaseFailure = true;
        rollbackRiderDelivery($conn, $rollbackProof);
    }
    $failedDelivery = $conn->query("SELECT status, delivery_status, payment_status, delivered_at
        FROM customer_orders WHERE id=910013")->fetch_assoc();
    $checks['database failure rolls back completion and removes the proof file'] =
        $databaseFailure && !is_file($rollbackProof)
        && $failedDelivery['status'] === 'Out for Delivery'
        && $failedDelivery['delivery_status'] === 'out_for_delivery'
        && $failedDelivery['payment_status'] === 'pending' && $failedDelivery['delivered_at'] === null;
    $conn->close();
}

$failed = [];
foreach ($checks as $name => $passed) {
    if (!$passed) {
        $failed[] = $name;
    }
}

if ($failed) {
    fwrite(STDERR, 'Failed: ' . implode(', ', $failed) . PHP_EOL);
    exit(1);
}

echo count($checks) . " delivery status checks passed." . PHP_EOL;
