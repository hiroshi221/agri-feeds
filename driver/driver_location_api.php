<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
ob_start();
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('Driver location API fatal error: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['success' => false, 'error' => 'The server could not process this request. Please try again.']);
    }
});
require_once __DIR__ . '/driver_session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../checkout_pricing_helper.php';
require_once __DIR__ . '/../firebase_realtime_helper.php';
require_once __DIR__ . '/../delivery_status_helper.php';
require_once __DIR__ . '/../upload_helper.php';

header('Content-Type: application/json; charset=utf-8');

function locationApiError(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
    && empty($_POST)
    && empty($_FILES)) {
    locationApiError(413, 'The upload is too large for the server to receive. Choose a smaller photo.');
}

$driverId = (int)($_SESSION['driver_id'] ?? 0);
$sessionTokenHash = (string)($_SESSION['driver_location_token_hash'] ?? '');
$accountAuthenticated = !empty($_SESSION['driver_account_auth']);
if ($driverId < 1) locationApiError(401, 'Sign in to your approved driver account to continue.');

if ($accountAuthenticated) {
    $accessStmt = $conn->prepare("SELECT driver_id FROM drivers WHERE driver_id=? AND is_active=1 AND application_status='approved' LIMIT 1");
    $accessStmt->bind_param('i', $driverId);
} else {
    if ($sessionTokenHash === '') locationApiError(401, 'Your rider link is not active. Ask dispatch for a new link.');
    $accessStmt = $conn->prepare("SELECT d.driver_id, a.token_hash FROM drivers d INNER JOIN driver_location_access a ON a.driver_id=d.driver_id WHERE d.driver_id=? AND d.is_active=1 AND d.application_status='approved' AND a.revoked_at IS NULL LIMIT 1");
    $accessStmt->bind_param('i', $driverId);
}
if (!$accessStmt || !$accessStmt->execute()) locationApiError(500, 'Unable to verify rider access.');
$accessRow = $accessStmt->get_result()->fetch_assoc();
if (!$accessRow || (!$accountAuthenticated && !hash_equals((string)$accessRow['token_hash'], $sessionTokenHash))) {
    unset($_SESSION['driver_id'], $_SESSION['driver_location_token_hash'], $_SESSION['driver_account_auth']);
    locationApiError(401, 'Your rider access was revoked or disabled. Sign in again or ask dispatch for help.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_requests') {
    require_csrf_token();
    header('Cache-Control: no-store, private');

    $presenceStmt = $conn->prepare("UPDATE drivers SET last_seen_at=NOW() WHERE driver_id=? AND is_active=1 AND application_status='approved'");
    if (!$presenceStmt) locationApiError(500, 'Unable to update rider availability.');
    $presenceStmt->bind_param('i', $driverId);
    if (!$presenceStmt->execute()) {
        locationApiError(500, 'Unable to update rider availability.');
    }

    $availabilityStmt = $conn->prepare("SELECT NOT EXISTS (SELECT 1 FROM customer_orders WHERE driver_id=? AND delivery_status IN ('assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery') AND status NOT IN ('In Cart','Cancelled')) AS is_available");
    if (!$availabilityStmt) locationApiError(500, 'Unable to check rider availability.');
    $availabilityStmt->bind_param('i', $driverId);
    if (!$availabilityStmt->execute()) locationApiError(500, 'Unable to check rider availability.');
    $isAvailable = (int)$availabilityStmt->get_result()->fetch_assoc()['is_available'] === 1;

    $requestsStmt = $conn->prepare("SELECT MIN(co.id) AS id, MAX(co.batch_id) AS batch_id, GROUP_CONCAT(CONCAT(co.product_name, ' × ', co.quantity) ORDER BY co.id SEPARATOR ', ') AS product_name, SUM(co.quantity) AS quantity, SUM(co.price * co.quantity) AS total_amount, SUM(co.delivery_fee) AS delivery_fee, SUM(co.down_payment_amount) AS down_payment_amount, GROUP_CONCAT(DISTINCT NULLIF(co.payment_mode, '') SEPARATOR ', ') AS payment_mode, MAX(co.created_at) AS created_at, MAX(co.updated_at) AS updated_at, MAX(co.delivery_address) AS delivery_address, MAX(co.delivery_latitude) AS delivery_latitude, MAX(co.delivery_longitude) AS delivery_longitude, MAX(co.delivery_status) AS delivery_status, MAX(c.username) AS customer_name, MAX(c.phone) AS customer_phone, COALESCE(NULLIF(MAX(ps.business_name),''),'AgriFeeds inventory') AS pickup_partner, MAX(ps.address) AS pickup_address, MAX(ps.phone) AS pickup_phone FROM customer_orders co LEFT JOIN customer c ON c.customer_id=co.customer_id LEFT JOIN partner_stores ps ON ps.merchant_id=co.merchant_id WHERE co.delivery_method='Delivery' AND co.status NOT IN ('In Cart','Cancelled') AND ((co.driver_id=? AND co.delivery_status IN ('assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery')) OR (?=1 AND COALESCE(co.driver_id,0)=0 AND co.delivery_status='pending')) GROUP BY COALESCE(NULLIF(co.batch_id,''), CONCAT('order_', co.id)) ORDER BY MIN(co.created_at) ASC, MIN(co.id) ASC");
    if (!$requestsStmt) locationApiError(500, 'Unable to check for delivery requests.');
    $availableValue = $isAvailable ? 1 : 0;
    $requestsStmt->bind_param('ii', $driverId, $availableValue);
    if (!$requestsStmt->execute()) locationApiError(500, 'Unable to check for delivery requests.');
    $requestRows = $requestsStmt->get_result();
    $requests = [];
    while ($row = $requestRows->fetch_assoc()) {
        $row['id'] = (int)$row['id'];
        $row['quantity'] = (int)$row['quantity'];
        $row['delivery_fee'] = (float)$row['delivery_fee'];
        $row['down_payment_amount'] = (float)$row['down_payment_amount'];
        $row['total_amount'] = (float)$row['total_amount'] + $row['delivery_fee'];
        $row['cash_due_amount'] = 0.00;
        $row['delivery_latitude'] = $row['delivery_latitude'] !== null ? (float)$row['delivery_latitude'] : null;
        $row['delivery_longitude'] = $row['delivery_longitude'] !== null ? (float)$row['delivery_longitude'] : null;
        $row['formatted_time'] = !empty($row['created_at']) ? date('M j, Y · g:i A', strtotime($row['created_at'])) : '';
        $requests[] = $row;
    }
    echo json_encode([
        'success' => true,
        'requests' => $requests,
        'available' => $isAvailable,
        'checked_at' => date(DATE_ATOM),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'get_history') {
    $historyStmt = $conn->prepare("SELECT MIN(co.id) AS id, GROUP_CONCAT(DISTINCT co.product_name ORDER BY co.id SEPARATOR ', ') AS product_name, SUM(co.quantity) AS quantity, SUM(co.price * co.quantity) AS total_amount, SUM(co.delivery_fee) AS delivery_fee, SUM(co.down_payment_amount) AS down_payment_amount, GROUP_CONCAT(DISTINCT NULLIF(co.payment_mode, '') SEPARATOR ', ') AS payment_mode, GROUP_CONCAT(DISTINCT NULLIF(co.delivery_address, '') SEPARATOR ' · ') AS delivery_address, GROUP_CONCAT(DISTINCT NULLIF(c.username, '') SEPARATOR ', ') AS customer_name, CASE WHEN SUM(co.delivery_status='delivered') > 0 THEN 'delivered' WHEN SUM(co.delivery_status='out_for_delivery') > 0 THEN 'out_for_delivery' WHEN SUM(co.delivery_status='picked_up') > 0 THEN 'picked_up' WHEN SUM(co.delivery_status='ready_for_pickup') > 0 THEN 'ready_for_pickup' WHEN SUM(co.delivery_status='preparing_order') > 0 THEN 'preparing_order' WHEN SUM(co.delivery_status='order_confirmed') > 0 THEN 'order_confirmed' WHEN SUM(co.delivery_status='accepted') > 0 THEN 'accepted' ELSE 'assigned' END AS delivery_status, MAX(co.delivered_at) AS delivered_at, COALESCE(MAX(co.delivered_at), MAX(co.updated_at), MAX(co.created_at)) AS activity_at FROM customer_orders co LEFT JOIN customer c ON c.customer_id=co.customer_id WHERE co.driver_id=? AND co.delivery_status IN ('assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery','delivered') AND co.status NOT IN ('In Cart','Cancelled') GROUP BY COALESCE(NULLIF(co.batch_id,''), CONCAT('order_', co.id)) ORDER BY activity_at DESC");
    if (!$historyStmt) locationApiError(500, 'Unable to load delivery history.');
    $historyStmt->bind_param('i', $driverId);
    if (!$historyStmt->execute()) locationApiError(500, 'Unable to load delivery history.');
    $historyRows = $historyStmt->get_result();
    $history = [];
    while ($row = $historyRows->fetch_assoc()) {
        $row['quantity'] = (int)$row['quantity'];
        $row['delivery_fee'] = (float)$row['delivery_fee'];
        $row['down_payment_amount'] = (float)$row['down_payment_amount'];
        $row['total_amount'] = (float)$row['total_amount'] + $row['delivery_fee'];
        $row['cash_due_amount'] = 0.00;
        $row['formatted_time'] = !empty($row['activity_at']) ? date('M j, Y · g:i A', strtotime($row['activity_at'])) : '';
        $history[] = $row;
    }

    $walletSummaryStmt = $conn->prepare("SELECT COUNT(*) AS total_jobs, COALESCE(SUM(order_total), 0) AS delivered_order_value, COALESCE(SUM(DATE(delivered_at)=CURDATE()), 0) AS jobs_today, COALESCE(SUM(DATE(delivered_at)=DATE_SUB(CURDATE(), INTERVAL 1 DAY)), 0) AS jobs_yesterday, COALESCE(SUM(YEARWEEK(delivered_at, 1)=YEARWEEK(CURDATE(), 1)), 0) AS jobs_this_week, COALESCE(SUM(YEARWEEK(delivered_at, 1)=YEARWEEK(DATE_SUB(CURDATE(), INTERVAL 1 WEEK), 1)), 0) AS jobs_last_week, COALESCE(SUM(DATE_FORMAT(delivered_at, '%Y-%m')=DATE_FORMAT(CURDATE(), '%Y-%m')), 0) AS jobs_this_month, COALESCE(SUM(DATE_FORMAT(delivered_at, '%Y-%m')=DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m')), 0) AS jobs_last_month FROM (SELECT COALESCE(NULLIF(batch_id,''), CONCAT('order_', id)) AS job_key, MAX(delivered_at) AS delivered_at, SUM(price * quantity) AS order_total FROM customer_orders WHERE driver_id=? AND delivery_status='delivered' GROUP BY COALESCE(NULLIF(batch_id,''), CONCAT('order_', id))) AS delivered_jobs");
    if (!$walletSummaryStmt) locationApiError(500, 'Unable to load delivery summary.');
    $walletSummaryStmt->bind_param('i', $driverId);
    if (!$walletSummaryStmt->execute()) locationApiError(500, 'Unable to load delivery summary.');
    $summary = $walletSummaryStmt->get_result()->fetch_assoc();
    $summary = array_map('intval', array_intersect_key($summary, array_flip([
        'total_jobs', 'jobs_today', 'jobs_yesterday', 'jobs_this_week',
        'jobs_last_week', 'jobs_this_month', 'jobs_last_month',
    ]))) + ['delivered_order_value' => (float)($summary['delivered_order_value'] ?? 0)];
    echo json_encode(['success' => true, 'history' => $history, 'summary' => $summary], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    locationApiError(405, 'Unsupported location action.');
}
if (str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data')
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
    && empty($_POST)
    && empty($_FILES)) {
    locationApiError(413, 'The upload exceeds the server request limit. Choose a smaller proof photo and try again.');
}
require_csrf_token();
$action = $_POST['action'] ?? '';

if ($action === 'update_profile') {
    if (!$accountAuthenticated) {
        locationApiError(403, 'Sign in to your driver account to update profile details.');
    }
    $vehicleType = trim((string)($_POST['vehicle_type'] ?? ''));
    $deliveryConfig = loadCheckoutDeliveryConfig();
    $allowedVehicleTypes = $deliveryConfig['delivery_vehicle_types'] ?? ['E-trike', 'Motorcycle'];
    if (!in_array($vehicleType, $allowedVehicleTypes, true)) {
        locationApiError(400, 'Choose a valid vehicle type.');
    }
    $profileStmt = $conn->prepare("UPDATE drivers SET vehicle_type=? WHERE driver_id=? AND is_active=1 AND application_status='approved'");
    if (!$profileStmt) locationApiError(500, 'Unable to prepare the profile update.');
    $profileStmt->bind_param('si', $vehicleType, $driverId);
    if (!$profileStmt->execute()) {
        error_log('Driver vehicle profile update failed: ' . $profileStmt->error);
        locationApiError(500, 'Unable to save your vehicle type.');
    }
    echo json_encode(['success' => true, 'vehicle_type' => $vehicleType]);
    exit;
}

if ($action === 'accept_order') {
    $orderId = (int)($_POST['order_id'] ?? 0);
    if ($orderId < 1) locationApiError(400, 'Select a valid delivery to accept.');
    $conn->begin_transaction();
    try {
        $driverLockStmt = $conn->prepare("SELECT last_seen_at >= DATE_SUB(NOW(), INTERVAL 15 SECOND) AS is_online FROM drivers WHERE driver_id=? AND is_active=1 AND application_status='approved' FOR UPDATE");
        if (!$driverLockStmt) throw new RuntimeException('Could not verify rider availability.');
        $driverLockStmt->bind_param('i', $driverId);
        if (!$driverLockStmt->execute()) throw new RuntimeException('Could not verify rider availability.');
        $driverState = $driverLockStmt->get_result()->fetch_assoc();
        if (!$driverState || (int)$driverState['is_online'] !== 1) {
            $conn->rollback();
            locationApiError(409, 'Your rider session is offline. Reconnect to the dashboard before accepting a job.');
        }

        $targetStmt = $conn->prepare("SELECT id, batch_id FROM customer_orders WHERE id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') LIMIT 1");
        $targetStmt->bind_param('i', $orderId);
        if (!$targetStmt->execute()) throw new RuntimeException('Could not load this delivery request.');
        $target = $targetStmt->get_result()->fetch_assoc();
        if (!$target) {
            $conn->rollback();
            locationApiError(409, 'This delivery request is no longer available to accept.');
        }
        $batchId = $target['batch_id'] ?? '';
        if ($batchId !== '') {
            $lockStmt = $conn->prepare("SELECT id, driver_id, delivery_status FROM customer_orders WHERE batch_id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') ORDER BY id FOR UPDATE");
            $lockStmt->bind_param('s', $batchId);
        } else {
            $lockStmt = $conn->prepare("SELECT id, driver_id, delivery_status FROM customer_orders WHERE id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') FOR UPDATE");
            $lockStmt->bind_param('i', $orderId);
        }
        if (!$lockStmt->execute()) throw new RuntimeException('Could not lock this delivery request.');
        $lockedRows = $lockStmt->get_result();
        $orderCount = 0;
        $isAvailable = true;
        while ($lockedOrder = $lockedRows->fetch_assoc()) {
            $orderCount++;
            $assignedDriver = (int)($lockedOrder['driver_id'] ?? 0);
            $isPending = $lockedOrder['delivery_status'] === 'pending' && $assignedDriver === 0;
            $isLegacyAssignment = $lockedOrder['delivery_status'] === 'assigned' && $assignedDriver === $driverId;
            if (!$isPending && !$isLegacyAssignment) $isAvailable = false;
        }
        if ($orderCount === 0 || !$isAvailable) {
            $conn->rollback();
            locationApiError(409, 'Another driver has already accepted this delivery.');
        }

        $targetJobKey = $batchId !== '' ? 'batch_' . $batchId : 'order_' . $orderId;
        $activeJobsStmt = $conn->prepare("SELECT id, batch_id FROM customer_orders WHERE driver_id=? AND delivery_status IN ('assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery') AND status NOT IN ('In Cart','Cancelled') FOR UPDATE");
        if (!$activeJobsStmt) throw new RuntimeException('Could not verify other active jobs.');
        $activeJobsStmt->bind_param('i', $driverId);
        if (!$activeJobsStmt->execute()) throw new RuntimeException('Could not verify other active jobs.');
        $activeJobs = $activeJobsStmt->get_result();
        while ($activeJob = $activeJobs->fetch_assoc()) {
            $activeJobKey = !empty($activeJob['batch_id'])
                ? 'batch_' . $activeJob['batch_id']
                : 'order_' . (int)$activeJob['id'];
            if ($activeJobKey !== $targetJobKey) {
                $conn->rollback();
                locationApiError(409, 'You already have an active job. Complete it before accepting another.');
            }
        }

        if ($batchId !== '') {
            $acceptStmt = $conn->prepare("UPDATE customer_orders SET driver_id=?, delivery_status='accepted', status=IF(status='Order Placed','Driver Assigned',status), updated_at=NOW() WHERE batch_id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') AND ((delivery_status='pending' AND (driver_id IS NULL OR driver_id=0)) OR (delivery_status='assigned' AND driver_id=?))");
            $acceptStmt->bind_param('isi', $driverId, $batchId, $driverId);
        } else {
            $acceptStmt = $conn->prepare("UPDATE customer_orders SET driver_id=?, delivery_status='accepted', status=IF(status='Order Placed','Driver Assigned',status), updated_at=NOW() WHERE id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') AND ((delivery_status='pending' AND (driver_id IS NULL OR driver_id=0)) OR (delivery_status='assigned' AND driver_id=?))");
            $acceptStmt->bind_param('iii', $driverId, $orderId, $driverId);
        }
        if (!$acceptStmt->execute() || $acceptStmt->affected_rows !== $orderCount) {
            throw new RuntimeException('This delivery request could not be accepted.');
        }

        $trackingStmt = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, status, notes) VALUES (?, ?, 'accepted', 'Delivery request accepted by driver')");
        $trackingStmt->bind_param('ii', $orderId, $driverId);
        if (!$trackingStmt->execute()) throw new RuntimeException('Could not record delivery acceptance.');
        require_once __DIR__ . '/../notifications_helper.php';
        $customerStmt = $conn->prepare('SELECT customer_id FROM customer_orders WHERE id=? LIMIT 1');
        if (!$customerStmt) throw new RuntimeException('Could not load the customer for the assignment notice.');
        $customerStmt->bind_param('i', $orderId);
        if (!$customerStmt->execute()) throw new RuntimeException('Could not load the customer for the assignment notice.');
        $customerId = (int)($customerStmt->get_result()->fetch_assoc()['customer_id'] ?? 0);
        if ($customerId > 0) {
            createNotification($conn, 'customer', $customerId, 'status', 'Rider Assigned', 'A rider accepted delivery order #' . $orderId . '.', 'customer_orders.php');
        }
        $conn->commit();
        echo json_encode(['success' => true, 'accepted_order_id' => $orderId, 'updated_at' => date(DATE_ATOM)]);
        exit;
    } catch (Throwable $error) {
        $conn->rollback();
        error_log('Driver order acceptance failed: ' . $error->getMessage());
        locationApiError(500, 'Unable to accept this delivery. Please try again.');
    }
}

if ($action === 'update_delivery_status') {
    require_csrf_token();
    $orderId = (int)($_POST['order_id'] ?? 0);
    $nextStatus = trim((string)($_POST['delivery_status'] ?? ''));
    $transitions = [
        'accepted' => ['order_confirmed', 'Order Confirmed'],
        'order_confirmed' => ['preparing_order', 'Preparing Order'],
        'preparing_order' => ['ready_for_pickup', 'Ready for Pickup'],
        'ready_for_pickup' => ['picked_up', 'Picked Up'],
        'picked_up' => ['out_for_delivery', 'Out for Delivery'],
        'out_for_delivery' => ['delivered', 'Delivered'],
    ];
    if ($orderId < 1 || !in_array($nextStatus, array_column($transitions, 0), true)) {
        locationApiError(400, 'Select a valid next delivery status.');
    }
    $proofFile = $_FILES['delivery_proof'] ?? null;
    $proofUploadError = is_array($proofFile) ? (int)($proofFile['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    $hasProofUpload = $proofUploadError === UPLOAD_ERR_OK;
    if ($nextStatus === 'delivered') {
        $uploadErrorMessage = deliveryProofUploadErrorMessage($proofUploadError);
        if ($uploadErrorMessage !== null) {
            locationApiError(400, $uploadErrorMessage);
        }
        $confirmationError = validateRiderDeliveryConfirmation(
            (string)($_POST['delivery_confirmation'] ?? ''),
            $hasProofUpload
        );
        if ($confirmationError !== null) {
            locationApiError(400, $confirmationError);
        }
        if (!is_array($proofFile) || !is_uploaded_file((string)($proofFile['tmp_name'] ?? ''))) {
            locationApiError(400, 'Choose a valid proof-of-delivery photo and try again.');
        }
        $proofExtension = get_valid_image_upload_extension(
            (string)$proofFile['tmp_name'],
            (string)($proofFile['name'] ?? ''),
            5242880
        );
        if ($proofExtension === null) {
            locationApiError(400, 'Proof photo must be a supported image up to 5 MB. Choose a JPG, PNG, GIF, WebP, AVIF, BMP, or ICO image.');
        }
    }

    $proofRelativePath = null;
    $proofAbsolutePath = null;
    if (!$conn->begin_transaction()) {
        locationApiError(500, 'Could not start the delivery update. Please try again.');
    }
    try {
        $targetStmt = $conn->prepare("SELECT id, batch_id, customer_id, product_name, driver_id, delivery_method, delivery_status, status FROM customer_orders WHERE id=? AND driver_id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') LIMIT 1 FOR UPDATE");
        if (!$targetStmt) throw new RuntimeException('Could not prepare the delivery status check.');
        $targetStmt->bind_param('ii', $orderId, $driverId);
        if (!$targetStmt->execute()) throw new RuntimeException('Could not check the assigned delivery.');
        $target = $targetStmt->get_result()->fetch_assoc();
        if (!$target) {
            $conn->rollback();
            locationApiError(404, 'This delivery is not assigned to your rider account.');
        }
        if (!isRiderOwnedOutForDeliveryOrder($target, $driverId)
            && $nextStatus === 'delivered') {
            $conn->rollback();
            locationApiError(409, 'This order is not ready to be confirmed as delivered.');
        }

        $batchId = (string)($target['batch_id'] ?? '');
        if ($batchId !== '') {
            $groupStmt = $conn->prepare("SELECT id, customer_id, delivery_status FROM customer_orders WHERE batch_id=? AND driver_id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') ORDER BY id FOR UPDATE");
            $groupStmt->bind_param('si', $batchId, $driverId);
        } else {
            $groupStmt = $conn->prepare("SELECT id, customer_id, delivery_status FROM customer_orders WHERE id=? AND driver_id=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled') FOR UPDATE");
            $groupStmt->bind_param('ii', $orderId, $driverId);
        }
        if (!$groupStmt || !$groupStmt->execute()) throw new RuntimeException('Could not lock the delivery items.');
        $groupRows = $groupStmt->get_result();
        $orderIds = [];
        $expectedPrevious = null;
        while ($row = $groupRows->fetch_assoc()) {
            $orderIds[] = (int)$row['id'];
            $expectedPrevious = $transitions[$row['delivery_status']] ?? null;
            if (!$expectedPrevious
                || $expectedPrevious[0] !== $nextStatus
                || (int)$row['customer_id'] !== (int)$target['customer_id']) {
                $conn->rollback();
                locationApiError(409, 'This status is not the next valid step for every item in the delivery.');
            }
        }
        if (!$orderIds || !$expectedPrevious) {
            $conn->rollback();
            locationApiError(409, 'This delivery is no longer available for a status update.');
        }

        if ($nextStatus === 'delivered') {
            $proofDirectory = __DIR__ . '/../uploads/delivery_proofs';
            if (!is_dir($proofDirectory) && !mkdir($proofDirectory, 0755, true) && !is_dir($proofDirectory)) {
                throw new RuntimeException('Could not create the proof upload directory.');
            }
            $proofFilename = bin2hex(random_bytes(16)) . '.' . $proofExtension;
            $proofAbsolutePath = $proofDirectory . '/' . $proofFilename;
            $proofRelativePath = 'uploads/delivery_proofs/' . $proofFilename;
            if (!move_uploaded_file($proofFile['tmp_name'], $proofAbsolutePath)) {
                throw new RuntimeException('Could not store the proof photo.');
            }
        }

        $orderStatus = $nextStatus === 'delivered' ? 'Delivered' : $expectedPrevious[1];
        $statusLabel = $expectedPrevious[1];
        if ($nextStatus === 'delivered') {
            recordRiderDeliveryCompletion(
                $conn,
                $orderIds,
                $driverId,
                (int)$target['customer_id'],
                $orderId,
                (string)$proofRelativePath
            );
            $orderStatus = 'Completed';
        } else {
            $idList = implode(',', array_map('intval', $orderIds));
            $updateStmt = $conn->prepare("UPDATE customer_orders SET delivery_status=?, status=?, updated_at=NOW() WHERE id IN ($idList) AND driver_id=? AND delivery_status=? AND delivery_method='Delivery' AND status NOT IN ('In Cart','Cancelled')");
            if (!$updateStmt) throw new RuntimeException('Could not prepare the order status update.');
            $previousStatus = (string)$target['delivery_status'];
            $updateStmt->bind_param('ssis', $nextStatus, $orderStatus, $driverId, $previousStatus);
            if (!$updateStmt->execute() || $updateStmt->affected_rows !== count($orderIds)) {
                throw new RuntimeException('The delivery status changed before this update could be saved.');
            }

            $positionStmt = $conn->prepare('SELECT last_latitude, last_longitude FROM drivers WHERE driver_id=? LIMIT 1');
            $positionStmt->bind_param('i', $driverId);
            if (!$positionStmt->execute()) throw new RuntimeException('Could not read the rider location.');
            $position = $positionStmt->get_result()->fetch_assoc();
            $latitude = $position['last_latitude'] ?? null;
            $longitude = $position['last_longitude'] ?? null;
            $trackingStmt = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, actor_type, actor_name, status, latitude, longitude, notes) VALUES (?, ?, 'driver', NULL, ?, ?, ?, ?)");
            if (!$trackingStmt) throw new RuntimeException('Could not prepare the delivery history update.');
            $trackingNote = 'Rider updated delivery status to ' . $statusLabel . '.';
            foreach ($orderIds as $trackedOrderId) {
                $trackingStmt->bind_param('iisdds', $trackedOrderId, $driverId, $nextStatus, $latitude, $longitude, $trackingNote);
                if (!$trackingStmt->execute()) throw new RuntimeException('Could not save the delivery status history.');
            }

            require_once __DIR__ . '/../notifications_helper.php';
            if (!createNotification(
                $conn,
                'customer',
                (int)$target['customer_id'],
                'status',
                'Order ' . $statusLabel,
                'Your order #' . $orderId . ' is now ' . $statusLabel . '.',
                'customer_orders.php'
            )) {
                throw new RuntimeException('Could not create the delivery notification.');
            }
        }

        if (!$conn->commit()) {
            throw new RuntimeException('Could not commit the delivery update.');
        }
        echo json_encode([
            'success' => true,
            'order_id' => $orderId,
            'delivery_status' => $nextStatus,
            'order_status' => $orderStatus,
            'status_label' => $statusLabel,
            'updated_at' => date(DATE_ATOM),
        ]);
        exit;
    } catch (Throwable $error) {
        rollbackRiderDelivery($conn, $proofAbsolutePath);
        error_log('Rider delivery status update failed for order ' . $orderId . ': ' . $error->getMessage());
        locationApiError(500, 'Unable to save this delivery status. Please try again.');
    }
}

if ($action === 'mark_delivered') {
    locationApiError(400, 'Use the sequential delivery status workflow to confirm delivery.');
}

if ($action === 'legacy_mark_delivered_disabled') {
    locationApiError(400, 'Use the sequential delivery status workflow to confirm delivery.');
    $orderId = (int)($_POST['order_id'] ?? 0);
    if ($orderId < 1) locationApiError(400, 'Select a valid delivery to complete.');
    $conn->begin_transaction();
    try {
        $assignedStmt = $conn->prepare("SELECT id, batch_id FROM customer_orders WHERE id=? AND driver_id=? AND delivery_status='out_for_delivery' AND status NOT IN ('In Cart','Cancelled') LIMIT 1 FOR UPDATE");
        $assignedStmt->bind_param('ii', $orderId, $driverId);
        if (!$assignedStmt->execute()) throw new RuntimeException('Could not load active deliveries.');
        $target = $assignedStmt->get_result()->fetch_assoc();
        if (!$target) {
            $conn->rollback();
            locationApiError(409, 'This delivery is not assigned to you or is not out for delivery.');
        }
        $batchId = $target['batch_id'] ?? '';
        if ($batchId !== '') {
            $groupStmt = $conn->prepare("SELECT id FROM customer_orders WHERE batch_id=? AND driver_id=? AND delivery_status='out_for_delivery' AND status NOT IN ('In Cart','Cancelled') ORDER BY id FOR UPDATE");
            $groupStmt->bind_param('si', $batchId, $driverId);
        } else {
            $groupStmt = $conn->prepare("SELECT id FROM customer_orders WHERE id=? AND driver_id=? AND delivery_status='out_for_delivery' AND status NOT IN ('In Cart','Cancelled') FOR UPDATE");
            $groupStmt->bind_param('ii', $orderId, $driverId);
        }
        if (!$groupStmt->execute()) throw new RuntimeException('Could not load the delivery items.');
        $groupRows = $groupStmt->get_result();
        $completedOrderIds = [];
        while ($row = $groupRows->fetch_assoc()) $completedOrderIds[] = (int)$row['id'];
        if (!$completedOrderIds) throw new RuntimeException('The delivery is no longer active.');

        $positionStmt = $conn->prepare('SELECT last_latitude, last_longitude FROM drivers WHERE driver_id=? AND is_active=1 LIMIT 1');
        $positionStmt->bind_param('i', $driverId);
        $positionStmt->execute();
        $position = $positionStmt->get_result()->fetch_assoc();
        $latitude = $position['last_latitude'] ?? null;
        $longitude = $position['last_longitude'] ?? null;

        if ($batchId !== '') {
            $updateStmt = $conn->prepare("UPDATE customer_orders SET delivery_status='delivered', delivery_method='Delivery', delivered_at=NOW() WHERE batch_id=? AND driver_id=? AND delivery_status='out_for_delivery' AND status NOT IN ('In Cart','Cancelled')");
            $updateStmt->bind_param('si', $batchId, $driverId);
        } else {
            $updateStmt = $conn->prepare("UPDATE customer_orders SET delivery_status='delivered', delivery_method='Delivery', delivered_at=NOW() WHERE id=? AND driver_id=? AND delivery_status='out_for_delivery' AND status NOT IN ('In Cart','Cancelled')");
            $updateStmt->bind_param('ii', $orderId, $driverId);
        }
        if (!$updateStmt->execute()) throw new RuntimeException('Could not complete the delivery.');

        $trackingStmt = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, status, latitude, longitude, notes) VALUES (?, ?, 'delivered', ?, ?, 'Delivery confirmed by assigned rider')");
        $trackingOrderId = $completedOrderIds[0];
        $trackingStmt->bind_param('iidd', $trackingOrderId, $driverId, $latitude, $longitude);
        if (!$trackingStmt->execute()) throw new RuntimeException('Could not record the delivery completion.');
        $conn->commit();

        // Notify customer via chat and notification to rate the rider and product (Shopee style)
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
        } catch (Throwable $e) {
            error_log('Delivery rate message failed: ' . $e->getMessage());
        }

        echo json_encode(['success' => true, 'completed_order_id' => $orderId, 'completed_items' => count($completedOrderIds)]);
        exit;
    } catch (Throwable $error) {
        $conn->rollback();
        error_log('Rider delivery completion failed: ' . $error->getMessage());
        locationApiError(500, 'Unable to confirm this delivery. Please try again.');
    }
}

if ($action !== 'update_location') {
    locationApiError(400, 'Unsupported location action.');
}

$latitude = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
$longitude = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
$accuracyInput = trim((string)($_POST['accuracy'] ?? ''));
$accuracy = $accuracyInput === '' ? null : filter_var($accuracyInput, FILTER_VALIDATE_FLOAT);
if ($latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
    locationApiError(400, 'The phone did not provide valid coordinates.');
}
if ($accuracy === false || ($accuracy !== null && (!is_finite($accuracy) || $accuracy < 0 || $accuracy > 10000))) {
    $accuracy = null;
}

$conn->begin_transaction();
try {
    $assignedStmt = $conn->prepare("SELECT id, batch_id FROM customer_orders WHERE driver_id=? AND delivery_status IN ('accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery') AND status NOT IN ('In Cart','Cancelled') ORDER BY id FOR UPDATE");
    $assignedStmt->bind_param('i', $driverId);
    if (!$assignedStmt->execute()) throw new RuntimeException('Could not load assigned deliveries.');
    $assignedResult = $assignedStmt->get_result();
    $trackedOrders = [];
    while ($row = $assignedResult->fetch_assoc()) {
        $groupKey = !empty($row['batch_id']) ? 'batch_' . $row['batch_id'] : 'order_' . (int)$row['id'];
        if (!isset($trackedOrders[$groupKey])) $trackedOrders[$groupKey] = (int)$row['id'];
    }

    $driverUpdate = $conn->prepare('UPDATE drivers SET last_latitude=?, last_longitude=?, last_location_at=NOW() WHERE driver_id=? AND is_active=1');
    $driverUpdate->bind_param('ddi', $latitude, $longitude, $driverId);
    if (!$driverUpdate->execute() || $driverUpdate->affected_rows !== 1) throw new RuntimeException('Could not save the rider position.');

    $trackingStmt = $conn->prepare("INSERT INTO delivery_tracking (order_id, driver_id, status, latitude, longitude, notes) VALUES (?, ?, 'location_update', ?, ?, 'Rider GPS location update')");
    if (!$trackingStmt) throw new RuntimeException('Could not prepare the tracking update.');
    foreach ($trackedOrders as $orderId) {
        $trackingStmt->bind_param('iidd', $orderId, $driverId, $latitude, $longitude);
        if (!$trackingStmt->execute()) throw new RuntimeException('Could not save a delivery tracking point.');
    }
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    error_log('Rider location save failed: ' . $error->getMessage());
    locationApiError(500, 'Unable to save the GPS update. Please retry.');
}

$location = [
    'latitude' => (float)$latitude,
    'longitude' => (float)$longitude,
    'accuracy_meters' => $accuracy === false ? null : (float)$accuracy,
    'updated_at' => gmdate('c'),
];
$firebaseSynced = firebaseRealtimeWrite('live_locations/drivers/' . $driverId, $location);
foreach ($trackedOrders as $groupKey => $orderId) {
    $firebaseSynced = firebaseRealtimeWrite('live_locations/orders/' . substr($groupKey, strpos($groupKey, '_') + 1), $location + ['driver_id' => $driverId, 'order_id' => $orderId]) && $firebaseSynced;
}

echo json_encode([
    'success' => true,
    'updated_at' => $location['updated_at'],
    'active_deliveries' => count($trackedOrders),
    'route_started' => count($trackedOrders) > 0,
    'firebase_synced' => $firebaseSynced,
    'accuracy_meters' => $location['accuracy_meters'],
]);
