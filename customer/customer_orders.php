<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once '../checkout_pricing_helper.php';
require_once '../bank_transfer_payment_helper.php';
require_once 'check_customer.php';
require_once '../csrf_helper.php';

expireUnpaidBankTransfers($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
}
require_once '../inventory_helper.php';
require_once __DIR__ . '/../delivery_status_helper.php';

$customerId = $_SESSION['user_id'];
$customerName = $_SESSION['username'] ?? 'Customer';
$deliveryConfig = loadCheckoutDeliveryConfig();
autoCompleteDeliveredOrders($conn, (int)($deliveryConfig['delivered_auto_complete_days'] ?? 7));

function getCustomerOrderProgress(array $order): array
{
    $pickupSteps = ['Order Placed', 'Order Confirmed', 'Preparing Order', 'Ready for Pickup', 'Completed'];
    $deliverySteps = ['Order Placed', 'Driver Assigned', 'Order Confirmed', 'Preparing Order', 'Ready for Pickup', 'Picked Up', 'Out for Delivery', 'Delivered', 'Completed'];
    $steps = ($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? $deliverySteps : $pickupSteps;
    $status = (string)($order['status'] ?? '');
    $deliveryStatus = (string)($order['delivery_status'] ?? 'pending');
    $statusIndex = [
        'Order Placed' => 0,
        'In Cart' => 0,
        'Order Confirmed' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 2 : 1),
        'Driver Assigned' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 1 : -1),
        'Processing' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 2 : 1),
        'Preparing Order' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 3 : 2),
        'Production' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 3 : 2),
        'Ready for Pickup' => (($order['delivery_method'] ?? 'Pickup') === 'Delivery' ? 4 : 3),
        'Delivered' => count($steps) - 2,
        'Completed' => count($steps) - 1,
    ];
    $index = $statusIndex[$status] ?? -1;
    if (($order['delivery_method'] ?? 'Pickup') === 'Delivery') {
        if ($status === 'Cancelled') {
            $index = -1;
        } elseif ($status === 'Completed') {
            $index = 8;
        } elseif ($status === 'Delivered' || $deliveryStatus === 'delivered') {
            $index = 7;
        } else {
            $deliveryProgress = [
                'assigned' => 1,
                'accepted' => 1,
                'order_confirmed' => 2,
                'preparing_order' => 3,
                'ready_for_pickup' => 4,
                'picked_up' => 5,
                'out_for_delivery' => 6,
            ];
            if (isset($deliveryProgress[$deliveryStatus])) {
                $index = max($index, $deliveryProgress[$deliveryStatus]);
            }
        }
    }

    return [
        'steps' => $steps,
        'index' => $index,
        'label' => $status === 'Completed' ? 'Completed' : ($index >= 0 ? $steps[$index] : $status),
    ];
}

if (isset($_GET['get_review'])) {
    header('Content-Type: application/json');
    $orderId = (int)$_GET['get_review'];
    $stmt = $conn->prepare("
        SELECT pr.rating, pr.driver_rating, pr.seller_rating, pr.delivery_speed_rating,
               pr.delivery_tags, pr.driver_comment, pr.review_image, pr.is_anonymous, pr.review_text
        FROM product_reviews pr
        INNER JOIN customer_orders co ON co.id = pr.order_id AND co.product_id = pr.product_id
        WHERE pr.order_id = ? AND pr.customer_id = ? AND co.customer_id = ?
        LIMIT 1
    ");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load your rating.']);
        exit;
    }
    $stmt->bind_param('iii', $orderId, $customerId, $customerId);
    if (!$stmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load your rating.']);
        exit;
    }
    $review = $stmt->get_result()->fetch_assoc();
    if (!$review) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Rating not found.']);
        exit;
    }
    echo json_encode(['success' => true, 'review' => $review]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_receipt') {
    header('Content-Type: application/json');
    $orderId = (int)($_POST['order_id'] ?? 0);
    if ($orderId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Select a valid delivered order.']);
        exit;
    }

    $conn->begin_transaction();
    $orderStmt = $conn->prepare("SELECT id, batch_id, delivery_method, delivery_status, status FROM customer_orders WHERE id=? AND customer_id=? AND delivery_method='Delivery' AND delivery_status='delivered' AND status='Delivered' FOR UPDATE");
    if (!$orderStmt) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to confirm this delivery.']);
        exit;
    }
    $orderStmt->bind_param('ii', $orderId, $customerId);
    if (!$orderStmt->execute() || !($confirmedOrder = $orderStmt->get_result()->fetch_assoc())
        || !canCustomerConfirmReceipt($confirmedOrder)) {
        $conn->rollback();
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'This order is not awaiting receipt confirmation.']);
        exit;
    }

    $batchId = (string)($confirmedOrder['batch_id'] ?? '');
    if ($batchId !== '') {
        $updateStmt = $conn->prepare("UPDATE customer_orders SET status='Completed', updated_at=NOW() WHERE batch_id=? AND customer_id=? AND delivery_method='Delivery' AND delivery_status='delivered' AND status='Delivered'");
        $updateStmt->bind_param('si', $batchId, $customerId);
    } else {
        $updateStmt = $conn->prepare("UPDATE customer_orders SET status='Completed', updated_at=NOW() WHERE id=? AND customer_id=? AND delivery_status='delivered' AND status='Delivered'");
        $updateStmt->bind_param('ii', $orderId, $customerId);
    }
    if (!$updateStmt || !$updateStmt->execute()) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to confirm receipt. Please try again.']);
        exit;
    }

    $confirmedIds = [];
    if ($batchId !== '') {
        $idsStmt = $conn->prepare("SELECT id FROM customer_orders WHERE batch_id=? AND customer_id=? AND delivery_status='delivered' AND status='Completed'");
        $idsStmt->bind_param('si', $batchId, $customerId);
    } else {
        $idsStmt = $conn->prepare("SELECT id FROM customer_orders WHERE id=? AND customer_id=? AND status='Completed'");
        $idsStmt->bind_param('ii', $orderId, $customerId);
    }
    if (!$idsStmt || !$idsStmt->execute()) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to record receipt confirmation.']);
        exit;
    }
    $idRows = $idsStmt->get_result();
    while ($row = $idRows->fetch_assoc()) $confirmedIds[] = (int)$row['id'];
    $hasActorColumns = getDeliveryTrackingActorSelect($conn) === 'actor_type, actor_name';
    $trackingStmt = $hasActorColumns
        ? $conn->prepare("INSERT INTO delivery_tracking (order_id, status, notes, actor_type, actor_name) VALUES (?, 'customer_confirmed', 'Customer confirmed receipt of the delivery.', 'customer', ?)")
        : $conn->prepare("INSERT INTO delivery_tracking (order_id, status, notes) VALUES (?, 'customer_confirmed', 'Customer confirmed receipt of the delivery.')");
    if (!$trackingStmt) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to prepare the receipt confirmation history.']);
        exit;
    }
    foreach ($confirmedIds as $confirmedId) {
        if ($hasActorColumns) {
            $trackingStmt->bind_param('is', $confirmedId, $customerName);
        } else {
            $trackingStmt->bind_param('i', $confirmedId);
        }
        if (!$trackingStmt->execute()) {
            $conn->rollback();
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to record receipt confirmation.']);
            exit;
        }
    }
    $conn->commit();
    echo json_encode(['success' => true, 'message' => 'Receipt confirmed. Thank you!']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_review') {
    header('Content-Type: application/json');
    $orderId = (int)($_POST['order_id'] ?? 0);
    $rating = max(1, min(5, (int)($_POST['rating'] ?? 5)));
    $sellerRating = isset($_POST['seller_rating']) && (int)$_POST['seller_rating'] >= 1 && (int)$_POST['seller_rating'] <= 5 ? (int)$_POST['seller_rating'] : 5;
    $deliverySpeedRating = isset($_POST['delivery_speed_rating']) && (int)$_POST['delivery_speed_rating'] >= 1 && (int)$_POST['delivery_speed_rating'] <= 5 ? (int)$_POST['delivery_speed_rating'] : 5;
    $driverRating = isset($_POST['driver_rating']) && (int)$_POST['driver_rating'] >= 1 && (int)$_POST['driver_rating'] <= 5 ? (int)$_POST['driver_rating'] : 5;
    $deliveryTags = trim($_POST['delivery_tags'] ?? '');
    $driverComment = trim($_POST['driver_comment'] ?? '');
    $isAnonymous = !empty($_POST['is_anonymous']) ? 1 : 0;
    $reviewText = trim($_POST['review_text'] ?? '');

    if ($orderId < 1 || mb_strlen($reviewText) > 1500) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please provide a valid review under 1,500 characters.']);
        exit;
    }
    $orderStmt = $conn->prepare("SELECT product_id, delivery_method, delivery_status, status FROM customer_orders WHERE id=? AND customer_id=? LIMIT 1");
    $orderStmt->bind_param('ii', $orderId, $customerId);
    if (!$orderStmt->execute() || !($order = $orderStmt->get_result()->fetch_assoc()) || !isCustomerOrderRateable($order)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Only delivered orders can be reviewed.']);
        exit;
    }
    $productId = (int)$order['product_id'];
    $existingReviewStmt = $conn->prepare('SELECT review_id, review_image FROM product_reviews WHERE order_id = ? AND product_id = ? AND customer_id = ? LIMIT 1');
    if (!$existingReviewStmt) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to save your rating. Please try again.']);
        exit;
    }
    $existingReviewStmt->bind_param('iii', $orderId, $productId, $customerId);
    if (!$existingReviewStmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to save your rating. Please try again.']);
        exit;
    }
    $existingReview = $existingReviewStmt->get_result()->fetch_assoc();

    // Handle optional review photo upload
    $reviewImagePath = $existingReview['review_image'] ?? null;
    if (isset($_FILES['review_photo']) && $_FILES['review_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['review_photo'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            http_response_code($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE ? 413 : 400);
            echo json_encode(['success' => false, 'error' => $file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE
                ? 'The photo is too large. Please choose an image under 6 MB.'
                : 'The photo could not be uploaded. Please choose it again.']);
            exit;
        }
        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/jpg'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, $allowedTypes, true) || $file['size'] > 6 * 1024 * 1024) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Choose a JPG, PNG, or WebP photo under 6 MB.']);
            exit;
        }
        $extensionByMime = ['image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $targetDir = __DIR__ . '/../uploads/reviews';
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'The photo could not be saved. Please try again.']);
            exit;
        }
        $filename = 'review_' . $customerId . '_' . $productId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $extensionByMime[$mime];
        $targetPath = $targetDir . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            error_log('Product review photo save failed for customer ' . $customerId . ' and product ' . $productId . '.');
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'The photo could not be saved. Please try again.']);
            exit;
        }
        $reviewImagePath = 'uploads/reviews/' . $filename;
    }

    if ($existingReview) {
        $reviewStmt = $conn->prepare("UPDATE product_reviews SET rating=?, driver_rating=?, seller_rating=?, delivery_speed_rating=?, delivery_tags=?, driver_comment=?, review_image=?, is_anonymous=?, review_text=? WHERE review_id=? AND customer_id=?");
        if (!$reviewStmt) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to save your rating. Please try again.']);
            exit;
        }
        $reviewStmt->bind_param('iiiisssisii', $rating, $driverRating, $sellerRating, $deliverySpeedRating, $deliveryTags, $driverComment, $reviewImagePath, $isAnonymous, $reviewText, $existingReview['review_id'], $customerId);
    } else {
        $reviewStmt = $conn->prepare("INSERT INTO product_reviews (order_id, product_id, customer_id, rating, driver_rating, seller_rating, delivery_speed_rating, delivery_tags, driver_comment, review_image, is_anonymous, review_text, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'published')");
        if (!$reviewStmt) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to submit your review. Please try again.']);
            exit;
        }
        $reviewStmt->bind_param('iiiiiiisssis', $orderId, $productId, $customerId, $rating, $driverRating, $sellerRating, $deliverySpeedRating, $deliveryTags, $driverComment, $reviewImagePath, $isAnonymous, $reviewText);
    }
    if (!$reviewStmt->execute()) {
        if ($reviewStmt->errno === 1062) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'You have already reviewed this product for this order.']);
        } else {
            error_log('Product review submit failed: ' . $reviewStmt->error);
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Unable to submit your review. Please try again.']);
        }
        exit;
    }
    echo json_encode(['success' => true, 'message' => $existingReview ? 'Your rating has been updated.' : 'Thank you for your rating & review!']);
    exit;
}

// Handle cancel order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cancel_order') {
    header('Content-Type: application/json');
    $orderId  = (int)$_POST['order_id'];
    $batchId  = trim($_POST['batch_id'] ?? '');
    $conn->begin_transaction();

    if ($batchId) {
        $stmt = $conn->prepare("SELECT id, product_id, variant_id, quantity FROM customer_orders WHERE batch_id = ? AND customer_id = ? AND status IN ('In Cart', 'Order Placed', 'Order Confirmed', 'Processing') FOR UPDATE");
        $stmt->bind_param('si', $batchId, $customerId);
    } else {
        $stmt = $conn->prepare("SELECT id, product_id, variant_id, quantity FROM customer_orders WHERE id = ? AND customer_id = ? AND status IN ('In Cart', 'Order Placed', 'Order Confirmed', 'Processing') FOR UPDATE");
        $stmt->bind_param('ii', $orderId, $customerId);
    }

    if (!$stmt->execute()) {
        $conn->rollback();
        echo json_encode(['success' => false]);
        exit;
    }

    $orders = [];
    $result = $stmt->get_result();
    while ($order = $result->fetch_assoc()) $orders[] = $order;
    if (empty($orders)) {
        $conn->rollback();
        echo json_encode(['success' => false]);
        exit;
    }

    foreach ($orders as $order) {
        if (!releaseInventory($conn, (int)$order['product_id'], $order['variant_id'] !== null ? (int)$order['variant_id'] : null, (int)$order['quantity'])) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to restore stock. Please try again.']);
            exit;
        }
    }

    $ids = implode(',', array_map('intval', array_column($orders, 'id')));
    if (!$conn->query("UPDATE customer_orders SET status = 'Cancelled', updated_at = NOW() WHERE id IN ($ids)")) {
        $conn->rollback();
        echo json_encode(['success' => false]);
        exit;
    }

    $conn->commit();
    echo json_encode(['success' => true]);
    exit;
}

// Fetch orders by status
$statusFilter = $_GET['status'] ?? 'all';
$where = "WHERE co.customer_id = $customerId";
$filterConditions = [
    'In Cart' => "co.status = 'In Cart'",
    'Order Placed' => "co.status IN ('Order Placed','Awaiting payment verification','Payment rejected')",
    'Order Confirmed' => "co.status IN ('Order Confirmed','Processing')",
    'Preparing Order' => "co.status IN ('Preparing Order','Production')",
    'Ready for Pickup' => "co.status = 'Ready for Pickup'",
    'Completed' => "(co.status IN ('Delivered','Completed') OR (co.delivery_method = 'Delivery' AND co.delivery_status = 'delivered'))",
];
if (isset($filterConditions[$statusFilter])) {
    $where .= ' AND ' . $filterConditions[$statusFilter];
}
$ordersRes = $conn->query("SELECT co.*, bt.reference_number AS bank_transfer_reference, bt.deadline_at AS bank_transfer_deadline, bt.status AS bank_transfer_status, bt.rejection_reason AS bank_transfer_rejection_reason, ps.business_name AS merchant_name, d.full_name AS driver_name, d.phone AS driver_phone, d.vehicle_type AS driver_vehicle_type FROM customer_orders co LEFT JOIN bank_transfer_payments bt ON bt.order_id=co.id OR (bt.batch_id IS NOT NULL AND bt.batch_id=co.batch_id) LEFT JOIN partner_stores ps ON ps.merchant_id=co.merchant_id LEFT JOIN drivers d ON d.driver_id=co.driver_id $where ORDER BY co.created_at DESC");
$rawOrders = [];
while ($r = $ordersRes->fetch_assoc()) $rawOrders[] = $r;

$orderIds = array_map('intval', array_column($rawOrders, 'id'));
$reviewedOrders = [];
$trackingByOrder = [];
if ($orderIds) {
    $orderIdList = implode(',', $orderIds);
    $reviewResult = $conn->query("SELECT order_id, product_id, status FROM product_reviews WHERE customer_id = " . (int)$customerId . " AND order_id IN ($orderIdList)");
    while ($review = $reviewResult->fetch_assoc()) {
        $reviewedOrders[(int)$review['order_id'] . ':' . (int)$review['product_id']] = $review['status'];
    }
    $trackingActorColumns = getDeliveryTrackingActorSelect($conn);
    $trackingResult = $conn->query("SELECT order_id, driver_id, $trackingActorColumns, status, notes, recorded_at FROM delivery_tracking WHERE order_id IN ($orderIdList) AND status NOT IN ('location_update', 'admin_override') ORDER BY recorded_at DESC LIMIT 500");
    if (!$trackingResult) {
        throw new RuntimeException('Unable to load delivery tracking: ' . $conn->error);
    }
    while ($event = $trackingResult->fetch_assoc()) {
        $trackingByOrder[(int)$event['order_id']][] = $event;
    }
}

// Preload product & variant images
$productCache = [];
$variantCache = [];
foreach ($rawOrders as $o) {
    $pid = $o['product_id'];
    $vid = $o['variant_id'] ?? 0;
    if ($pid && !isset($productCache[$pid])) {
        $pr = $conn->query("SELECT img, description FROM product WHERE product_id = " . (int)$pid);
        $productCache[$pid] = $pr ? $pr->fetch_assoc() : null;
    }
    if ($vid && !isset($variantCache[$vid])) {
        $vr = $conn->query("SELECT image FROM product_variants WHERE variant_id = " . (int)$vid);
        $variantCache[$vid] = $vr ? $vr->fetch_assoc() : null;
    }
}

// Group by batch_id — single-variant orders use their own id as key
$batchMap = [];
foreach ($rawOrders as $o) {
    $key = !empty($o['batch_id']) ? $o['batch_id'] : 'solo_' . $o['id'];
    if (!isset($batchMap[$key])) {
        $pid = $o['product_id'];
        $prodImg = $productCache[$pid]['img'] ?? '';
        $prodDesc = $productCache[$pid]['description'] ?? '';
        $batchMap[$key] = [
            'batch_id'            => $o['batch_id'] ?? null,
            'first_id'            => $o['id'],
            'product_name'        => $o['product_name'],
            'product_img'         => $prodImg,
            'product_desc'        => $prodDesc,
            'payment_mode'        => $o['payment_mode'],
            'gcash_reference'     => $o['gcash_reference'],
            'bank_transfer_reference' => $o['bank_transfer_reference'] ?? '',
            'bank_transfer_deadline' => $o['bank_transfer_deadline'] ?? null,
            'bank_transfer_status' => $o['bank_transfer_status'] ?? '',
            'bank_transfer_rejection_reason' => $o['bank_transfer_rejection_reason'] ?? '',
            'down_payment_amount' => 0.00,
            'delivery_fee'        => 0.00,
            'down_payment_proof'  => $o['down_payment_proof'] ?? '',
            'order_notes'         => $o['order_notes'],
            'status'              => $o['status'],
            'created_at'          => $o['created_at'],
            'updated_at'          => $o['updated_at'],
            'scheduled_release'   => $o['scheduled_release'],
            'estimated_finish_date' => $o['estimated_finish_date'] ?? null,
            'estimated_working_days' => $o['estimated_working_days'] ?? null,
            'merchant_name'       => $o['merchant_name'] ?? 'AgriFeeds inventory',
            'delivery_method'     => $o['delivery_method'] ?? 'Pickup',
            'delivery_status'     => $o['delivery_status'] ?? 'pending',
            'delivered_at'        => $o['delivered_at'] ?? null,
            'delivery_proof_image' => !empty($o['delivery_proof_image']),
            'proof_order_id'      => !empty($o['delivery_proof_image']) ? (int)$o['id'] : null,
            'cancellation_reason' => $o['cancellation_reason'] ?? null,
            'delivery_address'    => $o['delivery_address'] ?? '',
            'delivery_latitude'   => $o['delivery_latitude'] ?? null,
            'delivery_longitude'  => $o['delivery_longitude'] ?? null,
            'driver_id'           => $o['driver_id'] ?? null,
            'driver_name'         => $o['driver_name'] ?? '',
            'driver_phone'        => shouldHideRiderContact($o) ? '' : ($o['driver_phone'] ?? ''),
            'driver_vehicle_type' => $o['driver_vehicle_type'] ?? '',
            'payment_status'      => $o['payment_status'] ?? 'pending',
            'tracking'            => [],
            'items'               => [],
        ];
    }
    $batchKey = $key;
    $batchMap[$batchKey]['delivery_fee'] += (float)($o['delivery_fee'] ?? 0);
    $batchMap[$batchKey]['down_payment_amount'] += (float)($o['down_payment_amount'] ?? 0);
    if (!empty($o['delivery_proof_image'])) {
        $batchMap[$batchKey]['delivery_proof_image'] = true;
        $batchMap[$batchKey]['proof_order_id'] = (int)$o['id'];
        $batchMap[$batchKey]['delivered_at'] = $o['delivered_at'] ?? $batchMap[$batchKey]['delivered_at'];
        $batchMap[$batchKey]['driver_id'] = $o['driver_id'] ?? $batchMap[$batchKey]['driver_id'];
        $batchMap[$batchKey]['driver_name'] = $o['driver_name'] ?? $batchMap[$batchKey]['driver_name'];
    }
    foreach ($trackingByOrder[(int)$o['id']] ?? [] as $trackingEvent) {
        $batchMap[$batchKey]['tracking'][] = $trackingEvent;
    }
    $vid = $o['variant_id'] ?? 0;
    $batchMap[$key]['items'][] = [
        'id'           => $o['id'],
        'customer_id'   => $o['customer_id'],
        'product_id'   => $o['product_id'],
        'review_status' => $reviewedOrders[(int)$o['id'] . ':' . (int)$o['product_id']] ?? '',
        'variant_id' => $o['variant_id'] ?? 0,
        'size'         => $o['size'] ?? '',
        'quantity'     => $o['quantity'],
        'price'        => $o['price'],
        'variant_img'  => $variantCache[$vid]['image'] ?? '',
    ];
    if ($o['updated_at'] > $batchMap[$key]['updated_at'])
        $batchMap[$key]['updated_at'] = $o['updated_at'];
}
foreach ($batchMap as &$batch) {
    usort($batch['tracking'], static function ($first, $second) {
        return strcmp((string)$second['recorded_at'], (string)$first['recorded_at']);
    });
}
unset($batch);
$orders = array_values($batchMap);

// Counts per status
$allCount        = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId")->fetch_assoc()['c'];
$cartCount       = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status = 'In Cart'")->fetch_assoc()['c'];
$placedCount     = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Order Placed','Awaiting payment verification','Payment rejected')")->fetch_assoc()['c'];
$confirmedCount  = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Order Confirmed','Processing')")->fetch_assoc()['c'];
$preparingCount  = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Preparing Order','Production')")->fetch_assoc()['c'];
$readyCount      = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status = 'Ready for Pickup'")->fetch_assoc()['c'];
$completedCount  = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND (status IN ('Delivered','Completed') OR (delivery_method = 'Delivery' AND delivery_status = 'delivered'))")->fetch_assoc()['c'];

$unreviewedCount = 0;
foreach ($orders as $_chkOrder) {
    if ($_chkOrder['status'] === 'Completed' || ($_chkOrder['delivery_method'] === 'Delivery' && $_chkOrder['delivery_status'] === 'delivered')) {
        foreach ($_chkOrder['items'] as $_chkItem) {
            if (empty($_chkItem['review_status'])) {
                $unreviewedCount++;
            }
        }
    }
}
$autoRateOrderId = isset($_GET['rate']) ? (int)$_GET['rate'] : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Orders - AgriFeeds Digital</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../js/leaflet/leaflet.css">
    <link rel="stylesheet" href="../css/customer.css?v=<?= time() ?>">
    <style>
    /* ── Main Layout Reset ── */
    .main-content {
        padding: 40px 60px;
        max-width: 1200px;
        margin: 0 auto;
        box-sizing: border-box;
    }
    .page-header {
        display: block !important;
        margin-bottom: 24px;
    }
    .page-header h1 {
        font-size: 28px;
        font-weight: 700;
        color: #1a1a1a;
        margin-bottom: 6px;
    }
    .page-header p {
        font-size: 14px;
        color: #666;
    }
    @media (max-width: 768px) {
        .main-content {
            padding: 24px 16px;
        }
    }

    /* ── Order Timeline ── */
    .order-card { padding: 1.5rem; }
    .order-card-header { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:1.25rem; flex-wrap:wrap; gap:0.5rem; }
    .order-id-badge { font-weight:800; color:#ff6b35; font-size:1rem; }
    .order-meta { display:flex; align-items:center; gap:0.75rem; }
    .order-date-sm { color:hsl(215 16% 47%); font-size:0.72rem; }

    /* Timeline stepper */
    .order-timeline { display:flex; align-items:center; margin-bottom:1.25rem; overflow-x:auto; padding-bottom:4px; }
    .timeline-step { display:flex; flex-direction:column; align-items:center; min-width:64px; position:relative; }
    .step-dot { width:32px; height:32px; border-radius:50%; border:2px solid hsl(214 32% 85%); background:hsl(210 20% 96%); display:flex; align-items:center; justify-content:center; font-size:0.95rem; transition:all 0.3s; flex-shrink:0; }
    .timeline-step.done .step-dot { background:#ff6b35; border-color:#ff6b35; }
    .timeline-step.active .step-dot { background:#ff6b35; border-color:#ff6b35; box-shadow:0 0 0 4px rgba(255,107,53,0.2); }
    .timeline-step.cancelled .step-dot { background:#ef4444; border-color:#ef4444; }
    .step-label { font-size:0.6rem; font-weight:600; color:hsl(215 16% 47%); margin-top:5px; text-align:center; white-space:nowrap; }
    .step-time { color:hsl(215 16% 47%); font-size:0.55rem; line-height:1.25; margin-top:3px; text-align:center; white-space:nowrap; }
    .timeline-step.done .step-label, .timeline-step.active .step-label { color:#ff6b35; }
    .timeline-step.cancelled .step-label { color:#ef4444; }
    .timeline-step.pending .step-dot { opacity:0.35; filter:blur(0.8px); border-color:hsl(214 32% 80%); background:hsl(210 20% 94%); }
    .timeline-step.pending .step-label { opacity:0.4; }
    .timeline-connector { flex:1; height:2px; background:hsl(214 32% 88%); min-width:20px; margin-top:-16px; }
    .timeline-connector.done { background:#ff6b35; }

    /* Order body */
    .order-body-grid { display:grid; grid-template-columns:auto 1fr; gap:0.75rem 1rem; align-items:start; margin-bottom:1rem; }
    .order-ref-photos { display:flex; gap:6px; flex-wrap:wrap; }
    .order-ref-photos img { width:52px; height:52px; object-fit:cover; border-radius:8px; border:1px solid hsl(214 32% 91%); cursor:pointer; transition:opacity 0.2s; }
    .order-ref-photos img:hover { opacity:0.85; }
    .product-order-image { width:52px; height:52px; border-radius:8px; border:1px solid hsl(214 32% 91%); background:hsl(210 20% 96%); align-items:center; justify-content:center; overflow:hidden; }
    .order-ref-photos.product-order-image img { width:100%; height:100%; object-fit:contain; border:0; border-radius:0; padding:3px; }
    .product-order-image.image-unavailable { color:hsl(214 32% 70%); }
    .order-product-info .product-name { font-weight:700; font-size:0.95rem; }
    .order-product-info .variant-label { font-size:0.78rem; color:#ff6b35; font-weight:600; margin-top:2px; }
    .order-product-info .qty-price { font-size:0.78rem; color:hsl(215 16% 47%); margin-top:4px; }

    /* Info pills */
    .info-row { display:flex; gap:0.5rem; flex-wrap:wrap; margin-top:0.75rem; }
    .info-pill { background:hsl(210 20% 96%); border:1px solid hsl(214 32% 91%); border-radius:8px; padding:6px 10px; font-size:0.72rem; display:flex; align-items:center; gap:6px; color:hsl(222 47% 20%); }
    .info-pill.payment { border-color:rgba(34,197,94,0.3); color:#4ade80; }
    .info-pill.release { border-color:rgba(251,191,36,0.3); color:#fbbf24; }
    .info-pill.notes { border-color:rgba(147,197,253,0.3); color:#93c5fd; }
    .rider-profile { display:flex; align-items:center; gap:14px; width:100%; max-width:460px; padding:14px 16px; border:1px solid #fed7c8; border-radius:14px; background:linear-gradient(135deg,#fff8f4 0%,#fffaf8 100%); box-shadow:0 2px 8px rgba(255,107,53,0.08); }
    .rider-profile-avatar { width:48px; height:48px; flex:0 0 48px; display:flex; align-items:center; justify-content:center; border-radius:50%; background:linear-gradient(135deg,#ff6b35,#e55a2b); color:#fff; font-size:1.35rem; font-weight:800; text-transform:uppercase; box-shadow:0 2px 6px rgba(255,107,53,0.35); }
    .rider-profile-info { min-width:0; flex:1; }
    .rider-profile-label { color:#9a3412; font-size:0.62rem; font-weight:800; text-transform:uppercase; letter-spacing:.08em; margin-bottom:2px; }
    .rider-profile-name { color:#1f2937; font-size:0.9rem; font-weight:700; overflow-wrap:anywhere; line-height:1.2; }
    .rider-profile-meta { display:flex; flex-wrap:wrap; gap:5px; margin-top:5px; align-items:center; }
    .rider-vehicle-badge { display:inline-flex; align-items:center; gap:4px; background:#fff3ee; border:1px solid #fed7c8; border-radius:20px; padding:2px 9px; font-size:0.67rem; font-weight:700; color:#c2410c; }
    .rider-profile-phone { color:#64748b; font-size:0.73rem; font-weight:500; }
    .rider-profile-call { flex:0 0 auto; display:flex; flex-direction:column; align-items:center; gap:2px; padding:8px 12px; border-radius:10px; background:linear-gradient(135deg,#ff6b35,#e55a2b); color:#fff; font-size:0.72rem; font-weight:700; text-decoration:none; box-shadow:0 2px 6px rgba(255,107,53,0.3); transition:all 0.18s; }
    .rider-profile-call:hover { background:linear-gradient(135deg,#e55a2b,#c94d24); color:#fff; transform:translateY(-1px); box-shadow:0 4px 10px rgba(255,107,53,0.4); }
    .rider-profile-call-icon { font-size:1.05rem; line-height:1; }
    .od-rider-profile { max-width:none; margin-bottom:16px; }

    /* Actions */
    .order-footer { display:grid; grid-template-columns:1fr auto; align-items:center; gap:0 12px; margin-top:1rem; padding-top:0.75rem; border-top:1px solid hsl(214 32% 91%); }
    .order-footer-status { grid-column:1 / -1; margin-top:0.65rem; }
    .btn-cancel { background:transparent; border:1px solid hsl(214 32% 85%); border-radius:8px; color:hsl(215 16% 47%); padding:6px 14px; font-size:0.75rem; font-weight:600; cursor:pointer; font-family:inherit; transition:all 0.2s; }
    .btn-cancel:hover { border-color:#ef4444; color:#ef4444; }

    /* View Details button */
    .btn-view-details { background:#ff6b35; border:none; border-radius:8px; color:#fff; padding:6px 14px; font-size:0.75rem; font-weight:600; cursor:pointer; font-family:inherit; transition:all 0.2s; display:inline-flex; align-items:center; gap:5px; }
    .btn-view-details:hover { background:#e55a2b; box-shadow:0 2px 8px rgba(255,107,53,0.3); }
    .btn-confirm-receipt { background:#16a34a; border:none; border-radius:8px; color:#fff; padding:6px 14px; font-size:0.75rem; font-weight:600; cursor:pointer; font-family:inherit; }
    .btn-confirm-receipt:hover { background:#15803d; }

    /* ── Detail Modal ── */
    .od-overlay { position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(15,23,42,0.6); backdrop-filter:blur(4px); z-index:9999; display:none; align-items:center; justify-content:center; animation:odFadeIn .2s ease; }
    .od-overlay.active { display:flex; }
    @keyframes odFadeIn { from { opacity:0; } to { opacity:1; } }
    .od-modal { background:#fff; border-radius:16px; width:90%; max-width:560px; max-height:85vh; overflow-y:auto; box-shadow:0 25px 60px rgba(0,0,0,0.25); animation:odSlideUp .25s ease; }
    @keyframes odSlideUp { from { opacity:0; transform:translateY(20px); } to { opacity:1; transform:translateY(0); } }
    .od-header { display:flex; justify-content:space-between; align-items:center; padding:18px 22px; border-bottom:1px solid hsl(214 32% 93%); position:sticky; top:0; background:#fff; border-radius:16px 16px 0 0; z-index:1; }
    .od-header h3 { margin:0; font-size:1rem; font-weight:700; color:hsl(222 47% 11%); }
    .od-close { background:none; border:none; cursor:pointer; color:hsl(215 16% 47%); font-size:1.2rem; padding:4px; border-radius:6px; transition:all .2s; line-height:1; }
    .od-close:hover { background:hsl(210 20% 96%); color:hsl(222 47% 11%); }
    .od-body { padding:18px 22px; }
    .od-section { margin-bottom:18px; }
    .od-section:last-child { margin-bottom:0; }
    .od-section-title { font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:hsl(215 16% 55%); margin-bottom:8px; }
    .od-status-row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:12px; }

    /* Product hero */
    .od-product-hero { display:flex; gap:14px; align-items:center; padding:12px; background:hsl(210 20% 97%); border-radius:12px; }
    .od-product-img { width:64px; height:64px; border-radius:10px; object-fit:cover; border:1px solid hsl(214 32% 91%); flex-shrink:0; }
    .od-product-img-placeholder { width:64px; height:64px; border-radius:10px; background:hsl(214 32% 91%); display:flex; align-items:center; justify-content:center; color:hsl(214 32% 70%); flex-shrink:0; }
    .od-product-name { font-weight:700; font-size:0.92rem; color:hsl(222 47% 11%); }
    .od-product-desc { font-size:0.75rem; color:hsl(215 16% 47%); margin-top:3px; line-height:1.4; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }

    /* Variant cards */
    .od-variant-list { display:flex; flex-direction:column; gap:8px; }
    .od-variant-card { display:flex; gap:12px; align-items:center; padding:10px 12px; background:#fff; border:1px solid hsl(214 32% 91%); border-radius:10px; transition:box-shadow .2s; }
    .od-variant-card:hover { box-shadow:0 2px 8px rgba(0,0,0,0.06); }
    .od-variant-thumb { width:48px; height:48px; border-radius:8px; object-fit:cover; border:1px solid hsl(214 32% 91%); flex-shrink:0; }
    .od-variant-thumb-placeholder { width:48px; height:48px; border-radius:8px; background:hsl(210 20% 96%); border:1px solid hsl(214 32% 91%); display:flex; align-items:center; justify-content:center; color:hsl(214 32% 75%); font-size:0.7rem; flex-shrink:0; }
    .od-variant-info { flex:1; min-width:0; }
    .od-variant-name { font-weight:600; font-size:0.82rem; color:hsl(222 47% 11%); }
    .od-variant-meta { font-size:0.72rem; color:hsl(215 16% 47%); margin-top:2px; }
    .od-variant-price { font-weight:700; font-size:0.82rem; color:#ff6b35; white-space:nowrap; }
    .od-live-map { width:100%; height:280px; border:1px solid hsl(214 32% 91%); border-radius:10px; background:#edf2ed; }

    /* Detail grid */
    .od-info-grid { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
    .od-info-item { padding:10px 12px; background:hsl(210 20% 97%); border-radius:10px; }
    .od-info-label { font-size:0.65rem; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; color:hsl(215 16% 55%); margin-bottom:3px; }
    .od-info-value { font-size:0.8rem; font-weight:600; color:hsl(222 47% 11%); word-break:break-word; }
    .od-proof-open { display:block; padding:0; border:0; background:transparent; cursor:zoom-in; }
    .od-proof-thumb { display:block; width:min(160px, 100%); max-height:160px; object-fit:cover; border:1px solid hsl(214 32% 85%); border-radius:10px; }
    .od-proof-hint { color:hsl(215 16% 47%); font-size:.72rem; margin-top:5px; }
    .proof-lightbox { position:fixed; inset:0; z-index:11000; display:flex; align-items:center; justify-content:center; padding:5vh 5vw; background:rgba(8,12,16,.92); }
    .proof-lightbox[hidden] { display:none; }
    .proof-lightbox img { max-width:90vw; max-height:90vh; object-fit:contain; border-radius:8px; }
    .proof-lightbox-close { position:absolute; top:16px; right:18px; width:44px; height:44px; border:1px solid rgba(255,255,255,.55); border-radius:50%; color:#fff; background:rgba(255,107,53,.95); font-size:1.6rem; cursor:pointer; }

    .order-status-note { margin:10px 0 0; padding:10px 12px; border-radius:10px; font-size:0.75rem; line-height:1.45; border:1px solid transparent; }
    .processing-note { background:#eff6ff; color:#1d4ed8; border-color:#bfdbfe; }
    .production-note { background:#fffbeb; color:#92400e; border-color:#fde68a; }
    .ready-note { background:#f5f3ff; color:#6d28d9; border-color:#ddd6fe; }
    .completed-note { background:#f0fdf4; color:#166534; border-color:#bbf7d0; }
    .cancelled-note { background:#fef2f2; color:#b91c1c; border-color:#fecaca; }
    .modal-status-note { margin-top:12px; }
    /* Total bar */
    .od-total-bar { display:flex; justify-content:space-between; align-items:center; padding:14px 22px; border-top:1px solid hsl(214 32% 93%); background:hsl(210 20% 97%); border-radius:0 0 16px 16px; }
    .od-total-label { font-size:0.75rem; font-weight:600; color:hsl(215 16% 47%); }
    .od-total-value { font-size:1.05rem; font-weight:800; color:#ff6b35; }

    /* ── Shopee-Style Review & Delivery Rating Modal ── */
    .shopee-review-modal {
        max-width: 480px;
        width: 95%;
        border-radius: 16px;
        overflow: hidden;
        background: #f4f5f7;
        box-shadow: 0 20px 40px rgba(0,0,0,0.22);
        display: flex;
        flex-direction: column;
        max-height: 90vh;
        animation: shopeeModalSlideUp 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    }
    @keyframes shopeeModalSlideUp {
        from { opacity: 0; transform: translateY(20px) scale(0.98); }
        to { opacity: 1; transform: translateY(0) scale(1); }
    }
    .shopee-modal-header {
        background: #ffffff;
        padding: 14px 18px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        border-bottom: 1px solid #f0f0f0;
        position: sticky;
        top: 0;
        z-index: 20;
    }
    .shopee-header-left {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .shopee-back-btn {
        background: none;
        border: none;
        padding: 4px;
        cursor: pointer;
        color: #ee4d2d;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 6px;
        transition: background 0.15s;
    }
    .shopee-back-btn:hover {
        background: #fef2f2;
    }
    .shopee-modal-title {
        font-size: 1.15rem;
        font-weight: 700;
        color: #222222;
        margin: 0;
        letter-spacing: -0.2px;
    }
    .shopee-modal-body {
        padding: 12px 14px;
        overflow-y: auto;
        flex: 1;
        background: #f5f5f5;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .shopee-card {
        background: #ffffff;
        border-radius: 12px;
        padding: 14px 16px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.03);
    }
    .shopee-prod-header {
        display: flex;
        align-items: center;
        gap: 12px;
        padding-bottom: 12px;
        border-bottom: 1px solid #f1f3f5;
        margin-bottom: 12px;
    }
    .shopee-prod-thumb-wrap {
        width: 72px;
        height: 72px;
        border-radius: 9px;
        background: #fffaf7;
        overflow: hidden;
        border: 1px solid #e9ecef;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .shopee-prod-thumb-wrap img {
        width: 100%;
        height: 100%;
        object-fit: contain;
        padding: 4px;
        box-sizing: border-box;
    }
    .shopee-prod-name {
        font-size: 0.86rem;
        font-weight: 600;
        color: #1e293b;
        line-height: 1.35;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .shopee-prod-var {
        font-size: 0.74rem;
        color: #8c8c8c;
        margin-top: 3px;
    }
    .shopee-section-title {
        font-size: 0.82rem;
        font-weight: 600;
        color: #222222;
        margin-bottom: 8px;
    }
    .shopee-big-stars-wrap {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        margin-bottom: 14px;
    }
    .shopee-stars-row {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .shopee-star-big {
        background: none;
        border: none;
        font-size: 2.2rem;
        color: #e2e8f0;
        cursor: pointer;
        padding: 0;
        line-height: 1;
        transition: transform 0.15s ease, color 0.15s ease;
    }
    .shopee-star-big:hover {
        transform: scale(1.15);
    }
    .shopee-star-big.active {
        color: #ffaa00;
    }
    .shopee-upload-section {
        margin-bottom: 14px;
    }
    .shopee-upload-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 8px;
    }
    .shopee-sublabel {
        font-size: 0.8rem;
        font-weight: 500;
        color: #222222;
    }
    .shopee-photo-dropzone {
        border: 1.5px dashed #d1d5db;
        border-radius: 8px;
        background: #fafafa;
        padding: 18px 12px;
        text-align: center;
        cursor: pointer;
        position: relative;
        transition: border-color 0.2s, background 0.2s;
    }
    .shopee-photo-dropzone:hover {
        border-color: #ee4d2d;
        background: #fffcfb;
    }
    .shopee-camera-icon {
        color: #555555;
        margin-bottom: 4px;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .shopee-upload-text {
        font-size: 0.76rem;
        color: #666666;
        font-weight: 500;
    }
    .shopee-photo-preview {
        position: relative;
        display: inline-block;
        margin-top: 8px;
    }
    .shopee-photo-preview img {
        width: 80px;
        height: 80px;
        object-fit: cover;
        border-radius: 8px;
        border: 1px solid #e2e8f0;
    }
    .shopee-remove-photo {
        position: absolute;
        top: -6px;
        right: -6px;
        background: rgba(0,0,0,0.7);
        color: #fff;
        border: none;
        border-radius: 50%;
        width: 20px;
        height: 20px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 13px;
        cursor: pointer;
    }
    .shopee-textarea-wrap {
        margin-bottom: 14px;
    }
    .shopee-textarea-box {
        background: #f8f9fa;
        border: 1px solid #eaedf0;
        border-radius: 8px;
        padding: 10px 12px;
        position: relative;
    }
    .shopee-textarea-box textarea {
        width: 100%;
        border: none;
        background: transparent;
        font-size: 0.8rem;
        font-family: inherit;
        color: #222222;
        outline: none;
        resize: vertical;
        line-height: 1.5;
        min-height: 95px;
    }
    .shopee-textarea-box textarea::placeholder {
        color: #9ca3af;
        font-size: 0.78rem;
        line-height: 1.5;
    }
    .shopee-char-count {
        text-align: right;
        font-size: 0.7rem;
        color: #999999;
        margin-top: 4px;
    }
    .shopee-tags-section {
        margin-bottom: 12px;
    }
    .shopee-chips-grid {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
    }
    .shopee-chip-pill {
        background: #f4f5f7;
        border: 1px solid #eaedf0;
        color: #333333;
        font-size: 0.75rem;
        padding: 6px 14px;
        border-radius: 6px;
        cursor: pointer;
        font-weight: 500;
        transition: all 0.15s ease;
        user-select: none;
    }
    .shopee-chip-pill:hover {
        background: #e9ecef;
    }
    .shopee-chip-pill.active {
        background: #fff5f1;
        border-color: #ee4d2d;
        color: #ee4d2d;
        font-weight: 600;
    }
    .shopee-anon-row {
        margin-top: 8px;
        padding-top: 6px;
    }
    .shopee-checkbox-label {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        font-size: 0.8rem;
        color: #555555;
        user-select: none;
    }
    .shopee-checkbox-label input {
        width: 17px;
        height: 17px;
        accent-color: #ee4d2d;
        cursor: pointer;
    }
    .shopee-service-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 9px 0;
    }
    .shopee-service-label {
        font-size: 0.86rem;
        font-weight: 500;
        color: #222222;
    }
    .shopee-stars-compact {
        display: flex;
        gap: 6px;
    }
    .shopee-star-compact {
        background: none;
        border: none;
        font-size: 1.55rem;
        color: #e2e8f0;
        cursor: pointer;
        padding: 0;
        line-height: 1;
        transition: transform 0.15s ease, color 0.15s ease;
    }
    .shopee-star-compact:hover {
        transform: scale(1.15);
    }
    .shopee-star-compact.active {
        color: #ffaa00;
    }
    .shopee-card-divider {
        height: 1px;
        background: #f1f3f5;
        margin: 10px 0 14px;
    }
    .shopee-courier-row {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 12px;
    }
    .shopee-driver-avatar {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        overflow: hidden;
        background: #fff0eb;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        border: 1px solid #ffd8cc;
    }
    .shopee-driver-avatar img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .shopee-courier-name {
        font-size: 0.86rem;
        font-weight: 700;
        color: #222222;
    }
    .shopee-driver-sub {
        font-size: 0.72rem;
        color: #8c8c8c;
    }
    .shopee-rider-tags-wrap {
        display: flex;
        flex-wrap: wrap;
        gap: 7px;
        margin-bottom: 12px;
    }
    .shopee-rider-comment-box {
        margin-bottom: 10px;
    }
    .shopee-rider-comment-box textarea {
        width: 100%;
        background: #f8f9fa;
        border: 1px solid #eaedf0;
        border-radius: 8px;
        padding: 10px 12px;
        font-size: 0.8rem;
        font-family: inherit;
        color: #222222;
        outline: none;
        resize: vertical;
        min-height: 70px;
    }
    .shopee-rider-comment-box textarea::placeholder {
        color: #9ca3af;
        font-size: 0.78rem;
    }
    .shopee-disclaimer {
        font-size: 0.69rem;
        color: #9ca3af;
        line-height: 1.45;
        margin-top: 6px;
    }
    .shopee-modal-footer {
        background: #ffffff;
        padding: 12px 18px;
        border-top: 1px solid #f0f0f0;
        position: sticky;
        bottom: 0;
        z-index: 20;
    }
    .shopee-submit-btn {
        width: 100%;
        background: #ee4d2d;
        color: #ffffff;
        border: none;
        border-radius: 8px;
        padding: 12px 20px;
        font-size: 0.95rem;
        font-weight: 700;
        cursor: pointer;
        transition: background 0.15s, transform 0.1s;
        box-shadow: 0 4px 12px rgba(238, 77, 45, 0.28);
    }
    .shopee-submit-btn:hover {
        background: #d73211;
    }
    .shopee-submit-btn:active {
        transform: scale(0.99);
    }
    .btn-rate-order { background:#ee4d2d; color:#fff; border:none; border-radius:8px; padding:7px 14px; font-size:0.76rem; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:5px; transition:all 0.2s ease; box-shadow:0 2px 6px rgba(238,77,45,0.25); }
    .btn-rate-order:hover { background:#d73211; transform:translateY(-1px); box-shadow:0 4px 10px rgba(238,77,45,0.35); }
    .unreviewed-order-banner { background:linear-gradient(135deg, #fff7ed 0%, #ffedd5 100%); border:1px solid #fed7aa; border-radius:14px; padding:14px 20px; margin-bottom:1.5rem; display:flex; align-items:center; justify-content:space-between; gap:14px; box-shadow:0 2px 8px rgba(234,88,12,0.06); }
    </style>
</head>
<body>

<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="page-header">
        <h1>My Orders</h1>
        <p>Track your AgriFeeds Digital orders</p>
    </div>

    <div class="filter-bar">
        <a href="?status=all" class="filter-btn <?= $statusFilter==='all'?'active':'' ?>">All <span class="filter-count">(<?= $allCount ?>)</span></a>
        <a href="?status=In Cart" class="filter-btn <?= $statusFilter==='In Cart'?'active':'' ?>">In Cart <span class="filter-count">(<?= $cartCount ?>)</span></a>
        <a href="?status=Order Placed" class="filter-btn <?= $statusFilter==='Order Placed'?'active':'' ?>">Order Placed <span class="filter-count">(<?= $placedCount ?>)</span></a>
        <a href="?status=Order Confirmed" class="filter-btn <?= $statusFilter==='Order Confirmed'?'active':'' ?>">Order Confirmed <span class="filter-count">(<?= $confirmedCount ?>)</span></a>
        <a href="?status=Preparing Order" class="filter-btn <?= $statusFilter==='Preparing Order'?'active':'' ?>">Preparing Order <span class="filter-count">(<?= $preparingCount ?>)</span></a>
        <a href="?status=Ready for Pickup" class="filter-btn <?= $statusFilter==='Ready for Pickup'?'active':'' ?>">Ready for Pickup <span class="filter-count">(<?= $readyCount ?>)</span></a>
        <a href="?status=Completed" class="filter-btn <?= $statusFilter==='Completed'?'active':'' ?>">Completed <span class="filter-count">(<?= $completedCount ?>)</span></a>
    </div>

    <?php if (empty($orders)): ?>
        <div class="empty-state">
            <h3>No orders found</h3>
            <p>You don't have any orders matching this filter.</p>
        </div>
    <?php else: ?>
        <div class="orders-list">
            <?php foreach ($orders as $o):
                $progress = getCustomerOrderProgress($o);
                $steps = $progress['steps'];
                $cancelled = ($o['status'] === 'Cancelled');
                $currentIdx = $progress['index'];
                $displayStatus = $progress['label'];
                $productDisplayImage = $o['items'][0]['variant_img'] ?? '';
                if ($productDisplayImage === '') {
                    $productDisplayImage = $o['product_img'] ?? '';
                }
                $statusColorMap = ['In Cart'=>'status-incart','Awaiting payment verification'=>'status-processing','Payment rejected'=>'status-cancelled','Order Placed'=>'status-incart','Order Confirmed'=>'status-processing','Processing'=>'status-processing','Preparing Order'=>'status-production','Production'=>'status-production','Ready for Pickup'=>'status-ready','Driver Assigned'=>'status-ready','Picked Up'=>'status-ready','Out for Delivery'=>'status-ready','Delivered'=>'status-completed','Completed'=>'status-completed','Cancelled'=>'status-cancelled'];
                $sc = $statusColorMap[$displayStatus] ?? 'status-incart';
                $stepIconMap = ['Order Placed'=>'📝','Order Confirmed'=>'✅','Preparing Order'=>'⚙️','Ready for Pickup'=>'📦','Driver Assigned'=>'🚚','Picked Up'=>'📦','Out for Delivery'=>'🛵','Delivered'=>'✅','Completed'=>'✅'];
                $stepIcons = array_map(static fn($label) => $stepIconMap[$label] ?? '•', $steps);
                $stepLabels = $steps;
                $isMulti = count($o['items']) > 1;
                $batchIdJs = htmlspecialchars($o['batch_id'] ?? '');
                $totalQty = array_sum(array_column($o['items'], 'quantity'));
                $totalPrice = array_sum(array_map(fn($it) => (float)$it['price'] * (int)$it['quantity'], $o['items']));
                $deliveryFee = (float)($o['delivery_fee'] ?? 0);
                $orderTotal = $totalPrice + $deliveryFee;
                $deliveryFeePending = ($o['delivery_method'] ?? '') === 'Delivery'
                    && $deliveryFee <= 0
                    && $totalPrice < 3000
                    && (empty($o['delivery_latitude']) || empty($o['delivery_longitude']));
                $isCashOnDeliverySplit = isCashOnDeliverySplitPayment((string)$o['payment_mode']);
                $paymentLabel = $isCashOnDeliverySplit
                    ? 'GCash Down Payment'
                    : ($orderTotal > 0 && (float)$o['down_payment_amount'] >= $orderTotal - 0.005 ? 'Full Payment' : 'Down Payment');
                $paymentStatus = (string)($o['payment_status'] ?? 'pending');
                $paymentMode = strtolower(trim((string)($o['payment_mode'] ?? '')));
                $paymentStatusLabel = in_array($paymentMode, ['cod', 'cash on delivery', 'gcash+cod'], true)
                    && (strtolower($paymentStatus) === 'paid' || ($o['delivery_status'] ?? '') === 'delivered')
                    ? 'Already Paid'
                    : ucfirst($paymentStatus);
                $riderAssigned = $o['delivery_method'] === 'Delivery'
                    && (int)($o['driver_id'] ?? 0) > 0
                    && ($o['status'] === 'Ready for Pickup' || in_array($o['delivery_status'], ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery', 'delivered'], true));
            ?>
            <div class="order-card" id="order-<?= $o['first_id'] ?>">
                <!-- Header -->
                <div class="order-card-header">
                    <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
                        <span class="order-id-badge">ORD-<?= str_pad($o['first_id'], 3, '0', STR_PAD_LEFT) ?></span>
                        <?php if ($cancelled): ?>
                            <span class="status-badge status-cancelled">Cancelled</span>
                        <?php else: ?>
                            <span class="status-badge <?= $sc ?>"><?= htmlspecialchars($displayStatus) ?></span>
                        <?php endif; ?>
                        <?php if ($isMulti): ?><span style="font-size:0.65rem;background:hsl(214 32% 91%);color:hsl(222 47% 25%);padding:2px 8px;border-radius:10px;font-weight:700;"><?= count($o['items']) ?> variants</span><?php endif; ?>
                    </div>
                    <span class="order-date">Placed <?= date('M d, Y h:i A', strtotime($o['created_at'])) ?><small style="display:block;">Updated <?= !empty($o['updated_at']) ? date('M d, Y h:i A', strtotime($o['updated_at'])) : date('M d, Y h:i A', strtotime($o['created_at'])) ?></small></span>
                </div>

                <?php if (!$cancelled): ?>
                <div class="order-timeline">
                    <?php foreach ($steps as $si => $step):
                        $done    = $si < $currentIdx;
                        $active  = $si === $currentIdx;
                        $pending = $si > $currentIdx;
                        $cls     = $done ? 'done' : ($active ? 'active' : ($pending ? 'pending' : ''));
                        $stepStatus = getDeliveryTimelineStatus($step);
                        $stepTimestamp = $step === 'Order Placed' ? ($o['created_at'] ?? null) : null;
                        if ($step === 'Delivered') $stepTimestamp = $o['delivered_at'] ?? null;
                        if ($step === 'Completed' && $o['delivery_method'] === 'Delivery'
                            && $o['status'] === 'Completed') {
                            $stepTimestamp = $o['delivered_at'] ?? null;
                        }
                        foreach ($o['tracking'] as $trackingEvent) {
                            $matchesStep = $trackingEvent['status'] === $stepStatus
                                || ($stepStatus === 'accepted' && $trackingEvent['status'] === 'assigned')
                                || ($step === 'Completed' && in_array($trackingEvent['status'], ['customer_confirmed', 'auto_completed'], true));
                            if ($matchesStep && !empty($trackingEvent['recorded_at'])) {
                                $stepTimestamp = $trackingEvent['recorded_at'];
                                break;
                            }
                        }
                    ?>
                        <div class="timeline-step <?= $cls ?>">
                            <div class="step-dot"><?= $stepIcons[$si] ?></div>
                            <div class="step-label"><?= $stepLabels[$si] ?></div>
                            <?php if (($done || $active) && $stepTimestamp): ?>
                                <div class="step-time"><?= date('M j, Y g:i A', strtotime($stepTimestamp)) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if ($si < count($steps)-1): ?>
                        <div class="timeline-connector <?= $done ? 'done' : '' ?>"></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (in_array($o['status'], ['Order Confirmed', 'Processing'], true)): ?>
                    <div class="order-status-note processing-note"><strong>Order Confirmed:</strong> Your order has been confirmed and is awaiting preparation.</div>
                <?php elseif (in_array($o['status'], ['Preparing Order', 'Production'], true)): ?>
                    <div class="order-status-note production-note"><strong>Preparing Order:</strong> Your order is being prepared.
                        <?php if (!empty($o['estimated_finish_date'])): ?> Estimated completion: <strong><?= date('M d, Y', strtotime($o['estimated_finish_date'])) ?></strong><?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (($o['payment_mode'] ?? '') === CHECKOUT_BANK_TRANSFER_MODE): ?>
                    <?php if (($o['bank_transfer_status'] ?? '') === 'pending'): ?>
                        <div class="order-status-note processing-note">
                            <strong>Awaiting payment verification:</strong> We received your bank transfer details.
                            <?php if (!empty($o['bank_transfer_deadline'])): ?> Pay before <?= date('M d, Y h:i A', strtotime($o['bank_transfer_deadline'])) ?>.<?php endif; ?>
                        </div>
                    <?php elseif (($o['bank_transfer_status'] ?? '') === 'rejected'): ?>
                        <div class="order-status-note cancelled-note">
                            <strong>Bank transfer rejected:</strong> <?= htmlspecialchars($o['bank_transfer_rejection_reason'] ?? 'Please contact support for details.', ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <!-- Order Body -->
                <div class="order-body-grid">
                    <?php if ($productDisplayImage !== ''): ?>
                    <div class="order-ref-photos product-order-image">
                        <img src="../<?= htmlspecialchars($productDisplayImage, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($o['product_name'], ENT_QUOTES, 'UTF-8') ?>" onerror="showProductImagePlaceholder(this)">
                    </div>
                    <?php else: ?>
                    <div style="width:52px;height:52px;border-radius:8px;background:hsl(210 20% 96%);border:1px solid hsl(214 32% 91%);display:flex;align-items:center;justify-content:center;color:hsl(214 32% 70%);">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                    </div>
                    <?php endif; ?>

                    <div class="order-product-info">
                        <div class="product-name"><?= htmlspecialchars($o['product_name']) ?></div>
                        <?php foreach ($o['items'] as $it): ?>
                            <div style="display:flex;align-items:baseline;gap:0.4rem;flex-wrap:wrap;margin-top:3px;">
                                <?php if (!empty($it['variant_name'])): ?>
                                    <span class="variant-label" style="margin-top:0;"><?= htmlspecialchars($it['variant_name']) ?><?php if (!empty($it['size'])): ?><span style="color:hsl(215 16% 47%);font-weight:500;"> — <?= htmlspecialchars($it['size']) ?></span><?php endif; ?></span>
                                <?php endif; ?>
                                <span class="qty-price" style="margin-top:0;">&times;<?= $it['quantity'] ?><?php if ($it['price'] > 0): ?> @ &#8369;<?= number_format($it['price'], 2) ?> = <strong style="color:#ff6b35;">&#8369;<?= number_format($it['price'] * $it['quantity'], 2) ?></strong><?php endif; ?></span>
                            </div>
                        <?php endforeach; ?>
                        <?php if (($isMulti || $deliveryFee > 0 || $deliveryFeePending) && ($totalPrice > 0 || $deliveryFee > 0)): ?>
                            <div style="margin-top:6px;font-size:0.78rem;color:hsl(222 47% 11%);border-top:1px solid hsl(214 32% 91%);padding-top:4px;">
                                <div>Product subtotal: &#8369;<?= number_format($totalPrice, 2) ?><?= $isMulti ? ' (' . $totalQty . ' pcs)' : '' ?></div>
                                <?php if ($deliveryFee > 0): ?><div>Delivery fee: &#8369;<?= number_format($deliveryFee, 2) ?></div><?php elseif ($deliveryFeePending): ?><div>Delivery fee: To be confirmed by dispatch</div><?php endif; ?>
                                <div style="font-weight:700;">Order total<?= $deliveryFeePending ? ' (delivery fee pending)' : '' ?>: &#8369;<?= number_format($orderTotal, 2) ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Info Pills -->
                <div class="info-row">
                    <?php if ($riderAssigned): ?>
                        <?php
                            $driverInitial = mb_strtoupper(mb_substr($o['driver_name'] ?: 'R', 0, 1));
                            $vehicleType   = $o['driver_vehicle_type'] ?? '';
                            $vehicleEmoji  = match(strtolower($vehicleType)) {
                                'motorcycle', 'mio', 'motor' => '🏍️',
                                'van', 'truck'               => '🚐',
                                'car'                        => '🚗',
                                'bicycle', 'bike'            => '🚲',
                                default                      => '🛵',
                            };
                        ?>
                        <div class="rider-profile" aria-label="Assigned rider contact">
                            <div class="rider-profile-avatar" aria-hidden="true"><?= htmlspecialchars($driverInitial) ?></div>
                            <div class="rider-profile-info">
                                <div class="rider-profile-label">Your assigned rider</div>
                                <div class="rider-profile-name"><?= htmlspecialchars($o['driver_name'] ?: 'Assigned rider', ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="rider-profile-meta">
                                    <?php if (!empty($vehicleType)): ?>
                                        <span class="rider-vehicle-badge"><?= $vehicleEmoji ?> <?= htmlspecialchars(ucfirst($vehicleType)) ?></span>
                                    <?php endif; ?>
                                    <?php if (!shouldHideRiderContact($o)): ?>
                                        <span class="rider-profile-phone"><?= !empty($o['driver_phone']) ? htmlspecialchars($o['driver_phone'], ENT_QUOTES, 'UTF-8') : 'No number provided' ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (!shouldHideRiderContact($o) && !empty($o['driver_phone'])): ?>
                                <a class="rider-profile-call" href="tel:<?= htmlspecialchars($o['driver_phone'], ENT_QUOTES, 'UTF-8') ?>" aria-label="Call rider">
                                    <span class="rider-profile-call-icon">📞</span>
                                    <span>Call</span>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="info-pill">🏪 <?= htmlspecialchars($o['merchant_name'] ?: 'AgriFeeds inventory') ?></div>
                    <div class="info-pill">📦 <?= htmlspecialchars($o['delivery_method']) ?> · <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $o['delivery_status']))) ?></div>
                    <div class="info-pill">💳 Payment: <?= htmlspecialchars($paymentStatusLabel) ?></div>
                    <?php if ($o['delivery_method'] === 'Delivery' && !empty($o['delivery_address'])): ?>
                        <div class="info-pill notes">📍 <?= htmlspecialchars($o['delivery_address']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($o['delivery_latitude']) && !empty($o['delivery_longitude'])): ?>
                        <a class="info-pill" target="_blank" rel="noopener" href="https://maps.google.com/?q=<?= urlencode($o['delivery_latitude'] . ',' . $o['delivery_longitude']) ?>">View delivery location</a>
                    <?php endif; ?>
                    <?php if (!empty($o['tracking'])): ?>
                        <?php
                            $latestTracking = $o['tracking'][0];
                            $trackingActor = $latestTracking['actor_name'] ?: match ($latestTracking['actor_type'] ?? '') {
                                'driver' => 'Rider',
                                'store' => 'Store',
                                'dispatch' => 'Dispatch',
                                'admin' => 'Admin',
                                'customer' => 'Customer',
                                default => !empty($latestTracking['driver_id']) ? 'Rider' : 'System',
                            };
                        ?>
                        <div class="info-pill">Latest tracking: <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $latestTracking['status']))) ?> · <?= date('M j, Y g:i A', strtotime($latestTracking['recorded_at'])) ?> · Updated by <?= htmlspecialchars($trackingActor) ?><?= !empty($latestTracking['notes']) ? ' — ' . htmlspecialchars($latestTracking['notes']) : '' ?></div>
                    <?php endif; ?>
                    <?php if (!empty($o['down_payment_amount']) && $o['down_payment_amount'] > 0): ?>
                        <div class="info-pill payment">📱 <?= htmlspecialchars($isCashOnDeliverySplit ? $paymentLabel : $o['payment_mode'] . ' ' . $paymentLabel) ?>: <strong>&#8369;<?= number_format($o['down_payment_amount'], 2) ?></strong><?php if (!empty($o['gcash_reference'])): ?> &bull; Ref: <?= htmlspecialchars($o['gcash_reference']) ?><?php endif; ?></div>
                    <?php endif; ?>
                    <?php if (($o['payment_mode'] ?? '') === CHECKOUT_BANK_TRANSFER_MODE && !empty($o['bank_transfer_reference'])): ?>
                        <div class="info-pill payment">Bank transfer reference: <?= htmlspecialchars($o['bank_transfer_reference'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                    <?php if ($isCashOnDeliverySplit): ?>
                        <div class="info-pill payment">💵 Cash due on delivery: <strong>&#8369;<?= number_format(max(0, $orderTotal - (float)$o['down_payment_amount']), 2) ?></strong></div>
                    <?php endif; ?>
                    <?php if (!empty($o['scheduled_release'])): ?>
                        <div class="info-pill release">📅 Release: <?= date('M d, Y', strtotime($o['scheduled_release'])) ?></div>
                    <?php endif; ?>
                    <?php if (!in_array($o['status'], ['Delivered', 'Completed'], true) && !empty($o['estimated_finish_date'])): ?>
                        <div class="info-pill">⏱️ Estimated finish: <?= date('M d, Y', strtotime($o['estimated_finish_date'])) ?><?php if (!empty($o['estimated_working_days'])): ?> (<?= (int)$o['estimated_working_days'] ?> working day<?= (int)$o['estimated_working_days'] === 1 ? '' : 's' ?>)<?php endif; ?></div>
                    <?php endif; ?>
                    <?php if (!empty($o['order_notes'])): ?>
                        <div class="info-pill notes">💬 <?= htmlspecialchars($o['order_notes']) ?></div>
                    <?php endif; ?>
                    <?php if ($o['status'] === 'Cancelled' && !empty($o['cancellation_reason'])): ?>
                        <div class="info-pill notes">Cancellation reason: <?= htmlspecialchars($o['cancellation_reason'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                </div>

                <!-- Footer -->
                <div class="order-footer">
                    <div style="font-size:0.72rem;color:hsl(215 16% 55%);">Updated <?= date('M d, Y', strtotime($o['updated_at'])) ?></div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <button class="btn-view-details" type="button" data-order-details="<?= rawurlencode(json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            View Details
                        </button>
                        <?php if (in_array($o['status'], ['In Cart', 'Order Placed', 'Order Confirmed', 'Processing'], true)): ?>
                            <button class="btn-cancel" onclick="cancelOrder(<?= $o['first_id'] ?>,'<?= $batchIdJs ?>')">Cancel Order</button>
                        <?php endif; ?>
                        <?php if (canCustomerConfirmReceipt($o)): ?>
                            <button type="button" class="btn-confirm-receipt" onclick="confirmReceipt(<?= (int)$o['first_id'] ?>)">Confirm receipt</button>
                        <?php endif; ?>
                        <?php if (isCustomerOrderRateable($o)): ?>
                            <?php foreach ($o['items'] as $reviewItem):
                                $_itemImg = !empty($reviewItem['variant_img']) ? $reviewItem['variant_img'] : ($o['product_img'] ?? '');
                                $_itemVar = !empty($reviewItem['size']) ? $reviewItem['size'] : ($reviewItem['variant_name'] ?? '');
                                $_driverName = $o['driver_name'] ?? '';
                                $_delivMethod = $o['delivery_method'] ?? 'Pickup';
                            ?>
                                <?php if (empty($reviewItem['review_status'])): ?>
                                    <button type="button" class="btn-rate-order" data-review-order-id="<?= (int)$reviewItem['id'] ?>" onclick="openReviewModal(<?= (int)$reviewItem['id'] ?>, <?= htmlspecialchars(json_encode($o['product_name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_itemImg), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_itemVar), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_driverName), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_delivMethod), ENT_QUOTES) ?>)">⭐ Rate Product & Rider</button>
                                <?php else: ?>
                                    <button type="button" class="btn-rate-order" data-review-order-id="<?= (int)$reviewItem['id'] ?>" onclick="openReviewModal(<?= (int)$reviewItem['id'] ?>, <?= htmlspecialchars(json_encode($o['product_name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_itemImg), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_itemVar), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_driverName), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($_delivMethod), ENT_QUOTES) ?>, true)">⭐ View/Edit Rating</button>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($o['status'] === 'Ready for Pickup'): ?>
                        <div class="order-status-note ready-note order-footer-status"><strong>Ready for Pickup:</strong> Your order is finished and ready at AgriFeeds Digital. Please bring your order code when claiming it.
                            <?php if (!empty($o['scheduled_release'])): ?> Pickup date: <strong><?= date('M d, Y', strtotime($o['scheduled_release'])) ?></strong><?php endif; ?>
                        </div>
                    <?php elseif ($o['status'] === 'Completed' || ($o['delivery_method'] === 'Delivery' && $o['delivery_status'] === 'delivered')): ?>
                        <div class="order-status-note completed-note order-footer-status"><strong><?= $o['status'] === 'Completed' ? 'Completed' : 'Delivered' ?>:</strong> <?= $o['status'] === 'Completed' ? 'You confirmed receipt of this order.' : 'Your order has been delivered.' ?></div>
                    <?php elseif ($cancelled): ?>
                        <div class="order-status-note cancelled-note order-footer-status"><strong>Cancelled:</strong> This order was cancelled and is no longer in the production pipeline.</div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Order Detail Modal -->
<div class="od-overlay" id="odOverlay" onclick="if(event.target===this)closeOrderDetail()">
    <div class="od-modal">
        <div class="od-header">
            <h3 id="odTitle">Order Details</h3>
            <button class="od-close" onclick="closeOrderDetail()">&times;</button>
        </div>
        <div class="od-body" id="odBody"></div>
        <div class="od-total-bar" id="odFooter"></div>
    </div>
</div>

<div class="od-overlay" id="reviewOverlay" onclick="if(event.target===this)closeReviewModal()">
    <form class="shopee-review-modal" id="reviewForm" onsubmit="submitProductReview(event)" enctype="multipart/form-data">
        <!-- Top App Bar / Header -->
        <div class="shopee-modal-header">
            <div class="shopee-header-left">
                <button type="button" class="shopee-back-btn" onclick="closeReviewModal()" title="Back">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                </button>
                <h3 class="shopee-modal-title">Rate Product</h3>
            </div>
            <button type="button" class="od-close" onclick="closeReviewModal()" style="font-size:1.5rem; color:#888; background:none; border:none; cursor:pointer;">&times;</button>
        </div>

        <div class="shopee-modal-body">
            <!-- Hidden inputs -->
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
            <input type="hidden" name="action" value="submit_review">
            <input type="hidden" name="order_id" id="reviewOrderId">
            <input type="hidden" name="rating" id="reviewRating" value="5">
            <input type="hidden" name="seller_rating" id="reviewSellerRating" value="5">
            <input type="hidden" name="delivery_speed_rating" id="reviewDeliverySpeedRating" value="5">
            <input type="hidden" name="driver_rating" id="reviewDriverRating" value="5">
            <input type="hidden" name="delivery_tags" id="reviewDeliveryTags" value="">

            <!-- 1. Product Summary & Rating Card -->
            <div class="shopee-card">
                <div class="shopee-prod-header">
                    <div class="shopee-prod-thumb-wrap">
                        <img id="reviewProductImg" src="" alt="" style="display:none;">
                        <span id="reviewProductPlaceholder" style="font-size:1.4rem;">🌾</span>
                    </div>
                    <div class="shopee-prod-meta" style="flex:1; min-width:0;">
                        <div id="reviewProductName" class="shopee-prod-name">Product Name</div>
                        <div id="reviewProductVariant" class="shopee-prod-var">Standard Package</div>
                    </div>
                </div>

                <!-- Rate Product -->
                <div class="shopee-section-title">Rate Product</div>
                <div class="shopee-big-stars-wrap">
                    <div class="shopee-stars-row" id="productStarsRow"></div>
                </div>

                <!-- Photo Upload Box -->
                <div class="shopee-upload-section">
                    <div class="shopee-upload-header">
                        <span class="shopee-sublabel">Add a photo of the product</span>
                    </div>
                    <div class="shopee-photo-dropzone" id="reviewPhotoDropzone" onclick="document.getElementById('reviewPhotoInput').click()">
                        <div id="reviewDropzonePrompt">
                            <div class="shopee-camera-icon">
                                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            </div>
                            <div class="shopee-upload-text">Show the product you received</div>
                        </div>
                        <input type="file" id="reviewPhotoInput" name="review_photo" accept="image/jpeg,image/png,image/webp" style="display:none;" onchange="handleReviewPhotoSelect(this)" onclick="event.stopPropagation()">
                        <div id="reviewPhotoPreview" class="shopee-photo-preview" style="display:none;">
                            <img id="reviewPhotoImg" src="" alt="Review Photo">
                            <button type="button" class="shopee-remove-photo" onclick="event.stopPropagation(); removeReviewPhoto();">&times;</button>
                        </div>
                    </div>
                </div>

                <!-- Write characters / Textarea with Shopee template -->
                <div class="shopee-textarea-wrap">
                    <div class="shopee-textarea-header" style="margin-bottom:6px;">
                        <span class="shopee-sublabel">Write 50 characters</span>
                    </div>
                    <div class="shopee-textarea-box">
                        <textarea name="review_text" id="reviewText" maxlength="1500" rows="5"
                            placeholder="Appearance:&#10;Colour / Quality:&#10;Packaging:&#10;&#10;Share more thoughts on the product to help other buyers."
                            oninput="updateReviewCharCount(this)"></textarea>
                        <div class="shopee-char-count" id="reviewCharCount">0 characters</div>
                    </div>
                </div>

                <!-- Feed quality attributes / tags -->
                <div class="shopee-tags-section">
                    <div class="shopee-upload-header" style="margin-bottom:6px;">
                        <span class="shopee-sublabel">Tell us about feed quality & packaging</span>
                    </div>
                    <div class="shopee-chips-grid">
                        <button type="button" class="shopee-chip-pill" onclick="toggleProductTag(this, 'High Quality Formulation')">High Quality</button>
                        <button type="button" class="shopee-chip-pill" onclick="toggleProductTag(this, 'Fresh & Dry')">Fresh & Dry</button>
                        <button type="button" class="shopee-chip-pill" onclick="toggleProductTag(this, 'Well-Packaged')">Well-Packaged</button>
                    </div>
                </div>

                <!-- Review Anonymously -->
                <div class="shopee-anon-row">
                    <label class="shopee-checkbox-label">
                        <input type="checkbox" name="is_anonymous" id="reviewIsAnonymous" value="1">
                        <span class="shopee-anon-text">Review Anonymously</span>
                    </label>
                </div>
            </div>

            <!-- 2. Seller Service, Delivery Speed, and Driver Service Card -->
            <div class="shopee-card" id="riderRatingCard">
                <!-- 3 Star Rows -->
                <div class="shopee-service-row">
                    <span class="shopee-service-label">Seller Service</span>
                    <div class="shopee-stars-compact" id="sellerStarsRow"></div>
                </div>
                <div class="shopee-service-row">
                    <span class="shopee-service-label">Delivery Speed</span>
                    <div class="shopee-stars-compact" id="deliverySpeedStarsRow"></div>
                </div>
                <div class="shopee-service-row">
                    <span class="shopee-service-label">Driver Service</span>
                    <div class="shopee-stars-compact" id="driverStarsRow"></div>
                </div>

                <div class="shopee-card-divider"></div>

                <!-- Courier info / Rider profile -->
                <div class="shopee-courier-row">
                    <div class="shopee-driver-avatar">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#ee4d2d" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </div>
                    <div class="shopee-courier-info">
                        <div class="shopee-courier-name" id="reviewCourierName">AgriFeeds Express</div>
                        <div class="shopee-driver-sub" id="reviewDriverName">Assigned Courier Rider</div>
                    </div>
                </div>

                <!-- Rider chips matching Shopee screenshot 1 -->
                <div class="shopee-rider-tags-wrap" id="driverQuickTags">
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Friendly')">Friendly</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Good hygiene')">Good hygiene</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Good communication')">Good communication</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Reliable')">Reliable</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Regular delivery update')">Regular delivery update</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Helpful')">Helpful</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Responsive')">Responsive</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Professional')">Professional</button>
                    <button type="button" class="shopee-chip-pill" onclick="toggleRiderTag(this, 'Fast delivery')">Fast delivery</button>
                </div>

                <!-- Rider feedback "Tell us more" -->
                <div class="shopee-rider-comment-box">
                    <textarea name="driver_comment" id="driverComment" rows="3" placeholder="Tell us more"></textarea>
                </div>

                <!-- Exact Shopee disclaimer -->
                <div class="shopee-disclaimer">
                    Your rider rating and review will be shared to our partner courier and will be used to further improve our services. Thank you!
                </div>
            </div>
        </div>

        <!-- Sticky Submit Button -->
        <div class="shopee-modal-footer">
            <button type="submit" id="btnSubmitReview" class="shopee-submit-btn">Submit</button>
        </div>
    </form>
</div>

<script src="../js/leaflet/leaflet.js"></script>
<script>
let currentProductRating = 5;
let currentSellerRating = 5;
let currentDeliverySpeedRating = 5;
let currentDriverRating = 5;
let activeProductTags = new Set();
let activeRiderTags = new Set();

function renderStarRow(containerId, currentVal, onSelectFn, isBig = false) {
    const wrap = document.getElementById(containerId);
    if (!wrap) return;
    wrap.innerHTML = '';
    const btnCls = isBig ? 'shopee-star-big' : 'shopee-star-compact';
    for (let i = 1; i <= 5; i++) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = btnCls + (i <= currentVal ? ' active' : '');
        btn.innerHTML = '★';
        btn.dataset.val = i;
        btn.title = i + ' Star' + (i > 1 ? 's' : '');
        btn.onmouseover = () => previewStars(containerId, i, btnCls);
        btn.onmouseout = () => resetStars(containerId, currentVal, btnCls);
        btn.onclick = () => onSelectFn(i);
        wrap.appendChild(btn);
    }
}

function previewStars(containerId, hoverVal, btnCls) {
    const wrap = document.getElementById(containerId);
    if (!wrap) return;
    wrap.querySelectorAll('.' + btnCls).forEach((btn, idx) => {
        btn.classList.toggle('active', idx < hoverVal);
    });
}

function resetStars(containerId, savedVal, btnCls) {
    const wrap = document.getElementById(containerId);
    if (!wrap) return;
    wrap.querySelectorAll('.' + btnCls).forEach((btn, idx) => {
        btn.classList.toggle('active', idx < savedVal);
    });
}

function setProductRating(val) {
    currentProductRating = val;
    document.getElementById('reviewRating').value = val;
    renderStarRow('productStarsRow', currentProductRating, setProductRating, true);
}

function setSellerRating(val) {
    currentSellerRating = val;
    document.getElementById('reviewSellerRating').value = val;
    renderStarRow('sellerStarsRow', currentSellerRating, setSellerRating, false);
}

function setDeliverySpeedRating(val) {
    currentDeliverySpeedRating = val;
    document.getElementById('reviewDeliverySpeedRating').value = val;
    renderStarRow('deliverySpeedStarsRow', currentDeliverySpeedRating, setDeliverySpeedRating, false);
}

function setDriverRating(val) {
    currentDriverRating = val;
    document.getElementById('reviewDriverRating').value = val;
    renderStarRow('driverStarsRow', currentDriverRating, setDriverRating, false);
}

function toggleProductTag(btn, tagText) {
    btn.classList.toggle('active');
    if (btn.classList.contains('active')) {
        activeProductTags.add(tagText);
    } else {
        activeProductTags.delete(tagText);
    }
}

function toggleRiderTag(btn, tagText) {
    btn.classList.toggle('active');
    if (btn.classList.contains('active')) {
        activeRiderTags.add(tagText);
    } else {
        activeRiderTags.delete(tagText);
    }
    const hiddenDeliveryTags = document.getElementById('reviewDeliveryTags');
    if (hiddenDeliveryTags) {
        hiddenDeliveryTags.value = Array.from(activeRiderTags).join(', ');
    }
}

function handleReviewPhotoSelect(input) {
    if (!input.files || !input.files[0]) return;
    const file = input.files[0];
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 6 * 1024 * 1024) {
        input.value = '';
        showToast('Photo not added', 'Choose a JPG, PNG, or WebP image under 6 MB.', 'error');
        return;
    }
    const preview = document.getElementById('reviewPhotoPreview');
    const previewImg = document.getElementById('reviewPhotoImg');
    const promptEl = document.getElementById('reviewDropzonePrompt');
    if (previewImg.dataset.objectUrl) URL.revokeObjectURL(previewImg.dataset.objectUrl);
    const objectUrl = URL.createObjectURL(file);
    previewImg.dataset.objectUrl = objectUrl;
    previewImg.onerror = () => {
        URL.revokeObjectURL(objectUrl);
        delete previewImg.dataset.objectUrl;
        previewImg.removeAttribute('src');
        preview.style.display = 'none';
        promptEl.style.display = 'block';
        showToast('Photo preview unavailable', 'Please choose another image.', 'error');
    };
    previewImg.onload = () => {
        URL.revokeObjectURL(objectUrl);
        delete previewImg.dataset.objectUrl;
    };
    previewImg.src = objectUrl;
    preview.style.display = 'inline-block';
    promptEl.style.display = 'none';
    const removeButton = preview.querySelector('.shopee-remove-photo');
    if (removeButton) removeButton.style.display = 'flex';
}

function removeReviewPhoto() {
    const input = document.getElementById('reviewPhotoInput');
    const preview = document.getElementById('reviewPhotoPreview');
    const promptEl = document.getElementById('reviewDropzonePrompt');
    input.value = '';
    const previewImg = document.getElementById('reviewPhotoImg');
    if (previewImg.dataset.objectUrl) {
        URL.revokeObjectURL(previewImg.dataset.objectUrl);
        delete previewImg.dataset.objectUrl;
    }
    previewImg.removeAttribute('src');
    preview.style.display = 'none';
    promptEl.style.display = 'block';
    const removeButton = preview.querySelector('.shopee-remove-photo');
    if (removeButton) removeButton.style.display = 'flex';
}

function updateReviewCharCount(textarea) {
    const el = document.getElementById('reviewCharCount');
    if (el) {
        el.textContent = (textarea.value || '').length + ' characters';
    }
}

function openReviewModal(orderId, productName, productImg, variantName, driverName, deliveryMethod, isEdit = false) {
    document.getElementById('reviewOrderId').value = orderId;
    document.getElementById('reviewProductName').textContent = productName || 'Product';

    const imgEl = document.getElementById('reviewProductImg');
    const phEl = document.getElementById('reviewProductPlaceholder');
    if (productImg && productImg.trim()) {
        let src = productImg.trim();
        if (!/^(https?:)?\/\//i.test(src) && !src.startsWith('/')) {
            src = '../' + src.replace(/^(\.\/)+/, '');
        }
        imgEl.onerror = () => {
            imgEl.style.display = 'none';
            phEl.style.display = 'block';
        };
        imgEl.onload = () => {
            imgEl.style.display = 'block';
            phEl.style.display = 'none';
        };
        imgEl.alt = productName || 'Product image';
        imgEl.src = src;
    } else {
        imgEl.removeAttribute('src');
        imgEl.style.display = 'none';
        phEl.style.display = 'block';
    }

    const varEl = document.getElementById('reviewProductVariant');
    if (varEl) {
        varEl.textContent = variantName ? ('Variation: ' + variantName) : 'Standard package';
    }

    const riderCard = document.getElementById('riderRatingCard');
    const driverNameEl = document.getElementById('reviewDriverName');
    const courierNameEl = document.getElementById('reviewCourierName');
    const isDelivery = (deliveryMethod || '').toLowerCase() === 'delivery' || !!driverName;
    if (riderCard) {
        riderCard.style.display = 'block';
        if (courierNameEl) courierNameEl.textContent = 'AgriFeeds Express';
        if (driverNameEl) {
            driverNameEl.textContent = driverName ? ('Driver: ' + driverName) : (isDelivery ? 'Assigned Express Courier Rider' : 'Pickup Store & Warehouse');
        }
    }

    activeProductTags.clear();
    activeRiderTags.clear();
    document.querySelectorAll('.shopee-chip-pill').forEach(b => b.classList.remove('active'));
    document.getElementById('reviewText').value = '';
    document.getElementById('driverComment').value = '';
    document.getElementById('reviewIsAnonymous').checked = false;
    removeReviewPhoto();
    updateReviewCharCount(document.getElementById('reviewText'));

    setProductRating(5);
    setSellerRating(5);
    setDeliverySpeedRating(5);
    setDriverRating(5);

    const hiddenDeliveryTags = document.getElementById('reviewDeliveryTags');
    if (hiddenDeliveryTags) hiddenDeliveryTags.value = '';

    const modalTitle = document.querySelector('.shopee-modal-title');
    const submitBtn = document.getElementById('btnSubmitReview');
    if (modalTitle) modalTitle.textContent = isEdit ? 'View / Edit Your Rating' : 'Rate Product';
    if (submitBtn) {
        submitBtn.textContent = isEdit ? 'Loading your rating...' : 'Submit';
        submitBtn.disabled = isEdit;
    }

    if (!isEdit) {
        document.getElementById('reviewOverlay').classList.add('active');
        return;
    }

    fetch('customer_orders.php?get_review=' + encodeURIComponent(orderId))
        .then(response => {
            if (!response.ok) throw new Error('Unable to load your rating');
            return response.json();
        })
        .then(data => {
            if (!data.success || !data.review) throw new Error(data.error || 'Unable to load your rating');
            const review = data.review;
            setProductRating(Number(review.rating) || 5);
            setSellerRating(Number(review.seller_rating) || 5);
            setDeliverySpeedRating(Number(review.delivery_speed_rating) || 5);
            setDriverRating(Number(review.driver_rating) || 5);

            const savedText = review.review_text || '';
            const productTags = ['High Quality Formulation', 'Fresh & Dry', 'Well-Packaged'];
            const lines = savedText.split('\n');
            const savedTags = lines[0].split(' • ').filter(tag => productTags.includes(tag));
            if (savedTags.length) {
                savedTags.forEach(tag => activeProductTags.add(tag));
                document.querySelectorAll('.shopee-chip-pill').forEach(button => {
                    if (savedTags.includes(button.getAttribute('onclick')?.match(/'([^']+)'/)?.[1])) button.classList.add('active');
                });
            }
            document.getElementById('reviewText').value = savedTags.length ? lines.slice(1).join('\n') : savedText;
            document.getElementById('driverComment').value = review.driver_comment || '';
            document.getElementById('reviewIsAnonymous').checked = Number(review.is_anonymous) === 1;
            activeRiderTags = new Set((review.delivery_tags || '').split(',').map(tag => tag.trim()).filter(Boolean));
            document.querySelectorAll('#driverQuickTags .shopee-chip-pill').forEach(button => {
                if (activeRiderTags.has(button.getAttribute('onclick')?.match(/'([^']+)'/)?.[1])) button.classList.add('active');
            });
            document.getElementById('reviewDeliveryTags').value = Array.from(activeRiderTags).join(', ');
            updateReviewCharCount(document.getElementById('reviewText'));

            if (review.review_image) {
                const reviewPhotoImg = document.getElementById('reviewPhotoImg');
                const reviewPhotoPreview = document.getElementById('reviewPhotoPreview');
                const reviewPhotoPrompt = document.getElementById('reviewDropzonePrompt');
                let reviewImageSrc = review.review_image;
                if (!/^(https?:)?\/\//i.test(reviewImageSrc) && !reviewImageSrc.startsWith('/')) {
                    reviewImageSrc = '../' + reviewImageSrc.replace(/^(\.\/)+/, '');
                }
                reviewPhotoImg.onerror = () => {
                    reviewPhotoImg.removeAttribute('src');
                    reviewPhotoPreview.style.display = 'none';
                    reviewPhotoPrompt.style.display = 'block';
                };
                reviewPhotoImg.onload = () => {
                    reviewPhotoPreview.style.display = 'inline-block';
                    reviewPhotoPrompt.style.display = 'none';
                };
                reviewPhotoImg.src = reviewImageSrc;
                const removeButton = document.querySelector('#reviewPhotoPreview .shopee-remove-photo');
                if (removeButton) removeButton.style.display = 'none';
            }
            if (submitBtn) {
                submitBtn.textContent = 'Save Changes';
                submitBtn.disabled = false;
            }
            document.getElementById('reviewOverlay').classList.add('active');
        })
        .catch(error => {
            if (submitBtn) {
                submitBtn.textContent = 'Submit';
                submitBtn.disabled = false;
            }
            showToast('Rating not loaded', error.message || 'Unable to load your rating. Please try again.', 'error');
        });
}

function closeReviewModal() {
    document.getElementById('reviewOverlay').classList.remove('active');
}

function submitProductReview(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const submitBtn = document.getElementById('btnSubmitReview');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Submitting...';
    }

    const textEl = document.getElementById('reviewText');
    let combinedText = textEl ? textEl.value.trim() : '';
    if (activeProductTags.size > 0) {
        const tagsStr = Array.from(activeProductTags).join(' • ');
        combinedText = combinedText ? (tagsStr + '\n' + combinedText) : tagsStr;
    }

    const fd = new FormData(form);
    fd.set('review_text', combinedText);

    fetch('customer_orders.php', { method: 'POST', body: fd })
        .then(response => response.json())
        .then(data => {
            if (!data.success) {
                showToast('Review not submitted', data.error || 'Please try again.', 'error');
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Submit';
                }
                return;
            }
            closeReviewModal();
            showToast('Rating saved', data.message || 'Your rating has been saved.', 'success');
            setTimeout(() => {
                const url = new URL(window.location.href);
                url.searchParams.delete('rate');
                window.location.href = url.toString();
            }, 900);
        })
        .catch(() => {
            showToast('Review not submitted', 'Unable to submit your review. Please try again.', 'error');
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Submit';
            }
        });
}

// Auto-open review modal if ?rate=ORDER_ID is in the URL
document.addEventListener('DOMContentLoaded', () => {
    document.addEventListener('click', event => {
        const button = event.target.closest('.btn-view-details[data-order-details]');
        if (!button) return;
        try {
            viewOrderDetails(JSON.parse(decodeURIComponent(button.dataset.orderDetails)));
        } catch (error) {
            console.error('Unable to load order details.', error);
            showToast('Error', 'Unable to open order details. Refresh the page and try again.', 'error');
        }
    });

    const rateId = new URLSearchParams(window.location.search).get('rate');
    if (rateId) {
        setTimeout(() => {
            const btn = document.querySelector(`[data-review-order-id="${rateId}"]`);
            if (btn) {
                btn.click();
            } else {
                const allReviewBtns = document.querySelectorAll('.btn-rate-order, .btn-view-details');
                for (const b of allReviewBtns) {
                    const oc = b.getAttribute('onclick') || '';
                    if (oc.includes(`openReviewModal(${rateId},`)) {
                        b.click();
                        break;
                    }
                }
            }
        }, 350);
    }
});

function confirmReceipt(orderId) {
    showConfirm({
        title: 'Confirm receipt?',
        message: 'Confirm that you received this order. You can still view or edit your rating afterward.',
        type: 'success',
        confirmText: 'Confirm receipt',
        onConfirm: async () => {
            const form = new FormData();
            form.append('action', 'confirm_receipt');
            form.append('order_id', orderId);
            form.append('csrf_token', document.querySelector('#reviewForm input[name="csrf_token"]')?.value || '');
            try {
                const response = await fetch('customer_orders.php', {method:'POST', body:form});
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.error || 'Unable to confirm receipt.');
                showToast('Receipt confirmed', result.message || 'Thank you for confirming receipt.', 'success');
                setTimeout(() => location.reload(), 800);
            } catch (error) {
                showToast('Error', error.message || 'Unable to confirm receipt.', 'error');
            }
        }
    });
}

function cancelOrder(orderId, batchId) {
    showConfirm({
        title: 'Cancel Order?',
        message: 'Are you sure you want to cancel this order? This action cannot be undone.',
        type: 'danger',
        confirmText: 'Cancel Order',
        onConfirm: () => { _doCancelOrder(orderId, batchId); }
    });
}
function _doCancelOrder(orderId, batchId) {
    const fd = new FormData();
    fd.append('action', 'cancel_order');
    fd.append('order_id', orderId);
    if (batchId) fd.append('batch_id', batchId);
    fetch('customer_orders.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                showToast('Order Cancelled', 'Your order has been cancelled.', 'info');
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast('Error', 'Could not cancel order.', 'error');
            }
        })
        .catch(() => showToast('Error', 'Something went wrong.', 'error'));
}

function viewPhoto(src) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.85);z-index:99999;display:flex;align-items:center;justify-content:center;cursor:pointer;';
    overlay.onclick = () => overlay.remove();
    const img = document.createElement('img');
    img.src = src;
    img.style.cssText = 'max-width:85%;max-height:85%;border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,0.5);';
    overlay.appendChild(img);
    document.body.appendChild(overlay);
}

function showProductImagePlaceholder(image) {
    const placeholder = document.createElement('div');
    placeholder.className = image.classList.contains('od-product-img')
        ? 'od-product-img-placeholder'
        : 'product-order-image image-unavailable';
    placeholder.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';
    image.replaceWith(placeholder);
}

function viewOrderDetails(o) {
    const orderId = String(o.first_id).padStart(3, '0');
    const progress = getOrderProgress(o);
    const sc = STATUS_CLASS[progress.label] || 'status-incart';
    const dateStr = new Date(o.created_at).toLocaleDateString('en-US', { weekday:'short', month:'short', day:'numeric', year:'numeric' }) + ' ' + new Date(o.created_at).toLocaleTimeString('en-US', { hour:'numeric', minute:'2-digit', hour12:true });

    document.getElementById('odTitle').innerHTML = `<span style="color:#ff6b35;">ORD-${orderId}</span> Details`;

    const items = o.items || [];
    let totalPrice = 0, totalQty = 0;
    items.forEach(it => { totalPrice += (parseFloat(it.price)||0) * (parseInt(it.quantity)||1); totalQty += parseInt(it.quantity)||1; });
    const deliveryFee = parseFloat(o.delivery_fee) || 0;
    const orderTotal = totalPrice + deliveryFee;
    const isCashOnDeliverySplit = false;
    const paymentAmount = parseFloat(o.down_payment_amount) || 0;
    const paymentLabel = orderTotal > 0 && paymentAmount >= orderTotal - 0.005 ? 'Full Payment' : 'Down Payment';
    const paymentModeLabel = o.payment_mode || 'N/A';

    // Status + date row
    let html = `<div class="od-status-row">
        <span class="status-badge ${sc}">${escHtml(progress.label)}</span>
        <span style="font-size:0.72rem;color:hsl(215 16% 47%);">${dateStr}</span>
    </div>`;

    // Product hero
    const detailProductImage = (items[0] && items[0].variant_img) || o.product_img || '';
    const prodImg = detailProductImage ? `<img class="od-product-img" src="../${escHtml(detailProductImage)}" alt="${escHtml(o.product_name)}" onerror="showProductImagePlaceholder(this)">` : `<div class="od-product-img-placeholder"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></div>`;
    html += `<div class="od-section">
        <div class="od-section-title">Product</div>
        <div class="od-product-hero">
            ${prodImg}
            <div>
                <div class="od-product-name">${escHtml(o.product_name)}</div>
                ${o.product_desc ? `<div class="od-product-desc">${escHtml(o.product_desc)}</div>` : ''}
            </div>
        </div>
    </div>`;

    // Variant cards
    html += `<div class="od-section">
        <div class="od-section-title">Variants (${items.length})</div>
        <div class="od-variant-list">`;
    items.forEach(it => {
        const p = parseFloat(it.price) || 0;
        const q = parseInt(it.quantity) || 1;
        const vImg = it.variant_img ? `<img class="od-variant-thumb" src="../${escHtml(it.variant_img)}" alt="Variant" onclick="viewPhoto('../${escHtml(it.variant_img)}')">` : `<div class="od-variant-thumb-placeholder">N/A</div>`;
        html += `<div class="od-variant-card">
            ${vImg}
            <div class="od-variant-info">
                <div class="od-variant-name">${escHtml(it.variant_name) || 'Default'}</div>
                <div class="od-variant-meta">${it.size ? 'Size: ' + escHtml(it.size) + ' &bull; ' : ''}Qty: ${q}</div>
            </div>
            <div class="od-variant-price">\u20b1${(p * q).toFixed(2)}</div>
        </div>`;
    });
    html += `</div></div>`;

    html += buildRiderProfile(o, true);
    if (o.delivery_method === 'Delivery' && Number(o.driver_id) > 0) {
        html += `<div class="od-section">
            <div class="od-section-title">Live rider location</div>
            <div id="liveLocationStatus" class="mb-2 text-xs text-gray-500" role="status" aria-live="polite">Waiting for the rider's first GPS update.</div>
            <div id="customerLiveMap" class="od-live-map" aria-label="Live rider location map"></div>
        </div>`;
    }

    // Order info grid
    html += `<div class="od-section"><div class="od-section-title">Order Information</div><div class="od-info-grid">`;
    html += `<div class="od-info-item"><div class="od-info-label">Payment</div><div class="od-info-value">${escHtml(paymentModeLabel)}</div></div>`;
    html += `<div class="od-info-item"><div class="od-info-label">Product subtotal</div><div class="od-info-value">\u20b1${totalPrice.toFixed(2)}</div></div>`;
    const deliveryFeePending = o.delivery_method === 'Delivery'
        && deliveryFee <= 0
        && totalPrice < 3000
        && (!o.delivery_latitude || !o.delivery_longitude);
    if (deliveryFee > 0) {
        html += `<div class="od-info-item"><div class="od-info-label">Delivery fee</div><div class="od-info-value">\u20b1${deliveryFee.toFixed(2)}</div></div>`;
    } else if (deliveryFeePending) {
        html += `<div class="od-info-item"><div class="od-info-label">Delivery fee</div><div class="od-info-value">To be confirmed by dispatch</div></div>`;
    }
    html += `<div class="od-info-item"><div class="od-info-label">Order total${deliveryFeePending ? ' (delivery fee pending)' : ''}</div><div class="od-info-value">\u20b1${orderTotal.toFixed(2)}</div></div>`;
    if (paymentAmount > 0) {
        html += `<div class="od-info-item"><div class="od-info-label">${paymentLabel}</div><div class="od-info-value">\u20b1${paymentAmount.toFixed(2)}</div></div>`;
    }
    if (o.gcash_reference) {
        html += `<div class="od-info-item"><div class="od-info-label">GCash Ref</div><div class="od-info-value">${escHtml(o.gcash_reference)}</div></div>`;
    }
    html += `<div class="od-info-item"><div class="od-info-label">Partner</div><div class="od-info-value">${escHtml(o.merchant_name || 'AgriFeeds inventory')}</div></div>`;
    html += `<div class="od-info-item"><div class="od-info-label">Fulfillment</div><div class="od-info-value">${escHtml(o.delivery_method || 'Pickup')} · ${escHtml((o.delivery_status || 'pending').replaceAll('_', ' '))}</div></div>`;
    html += `<div class="od-info-item"><div class="od-info-label">Payment status</div><div class="od-info-value">${escHtml(getPaymentStatusLabel(o))}</div></div>`;
    if (o.delivery_address) {
        html += `<div class="od-info-item"><div class="od-info-label">Delivery address</div><div class="od-info-value">${escHtml(o.delivery_address)}</div></div>`;
    }
    if (o.delivery_latitude && o.delivery_longitude) {
        const deliveryMapUrl = 'https://maps.google.com/?q=' + encodeURIComponent(o.delivery_latitude + ',' + o.delivery_longitude);
        html += `<div class="od-info-item"><div class="od-info-label">Delivery location</div><div class="od-info-value"><a href="${deliveryMapUrl}" target="_blank" rel="noopener">View on map</a></div></div>`;
    }
    if (o.scheduled_release) {
        html += `<div class="od-info-item"><div class="od-info-label">Release Date</div><div class="od-info-value">${new Date(o.scheduled_release+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</div></div>`;
    }
    if (!['Delivered', 'Completed'].includes(o.status) && o.estimated_finish_date) {
        const workingDaysLabel = o.estimated_working_days ? ` (${o.estimated_working_days} working day${Number(o.estimated_working_days) === 1 ? '' : 's'})` : '';
        html += `<div class="od-info-item"><div class="od-info-label">Estimated Finish</div><div class="od-info-value">${new Date(o.estimated_finish_date+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}${workingDaysLabel}</div></div>`;
    }
    let proofSectionHtml = '';
    if (o.delivery_method === 'Delivery' && (o.delivery_status === 'delivered' || ['Delivered', 'Completed'].includes(o.status))) {
        const proofUrl = '../delivery_proof.php?order_id=' + encodeURIComponent(Number(o.proof_order_id || o.first_id));
        const proofThumbnailUrl = proofUrl + '&thumbnail=1';
        const proofContent = o.delivery_proof_image
            ? `<button type="button" class="od-proof-open" data-proof-src="${escHtml(proofUrl)}" aria-label="Tap to enlarge proof of delivery"><img class="od-proof-thumb" src="${escHtml(proofThumbnailUrl)}" alt="Proof of delivery" loading="lazy"></button><div class="od-proof-hint">Tap to enlarge</div>`
            : '<div class="od-info-value">No proof of delivery on file</div>';
        const riderName = o.driver_name ? escHtml(o.driver_name) : 'Not recorded';
        const deliveredOn = o.delivered_at ? escHtml('Delivered on ' + formatOrderTimestamp(o.delivered_at)) : 'Delivery time not recorded';
        proofSectionHtml = `<div class="od-section" id="odProofSection"><div class="od-section-title">Proof of delivery</div><div class="od-info-item">${proofContent}<div class="od-info-value" style="margin-top:8px;">${deliveredOn}</div><div class="od-info-value" style="margin-top:4px;">Rider: ${riderName}</div></div></div>`;
    }
    if (o.status === 'Cancelled' && o.cancellation_reason) {
        html += `<div class="od-info-item"><div class="od-info-label">Cancellation reason</div><div class="od-info-value">${escHtml(o.cancellation_reason)}</div></div>`;
    }
    html += `</div></div>`;
    html += proofSectionHtml;
    if (o.tracking && o.tracking.length) {
        html += `<div class="od-section"><div class="od-section-title">Delivery Tracking</div><div class="space-y-2">`;
        o.tracking.forEach(event => {
            const trackingLabel = event.status === 'delivered'
                ? 'Delivered to customer'
                : (event.status || '').replaceAll('_', ' ');
            html += `<div class="rounded-lg bg-gray-50 p-3 text-sm"><strong>${escHtml(trackingLabel)}</strong><div class="text-xs text-gray-500">${escHtml(event.recorded_at || '')}</div>${event.notes ? `<div class="mt-1">${escHtml(event.notes)}</div>` : ''}</div>`;
        });
        html += `</div></div>`;
    }

    const statusMessages = {
        'Order Placed': '<strong>Order Placed:</strong> We received your order.',
        'Order Confirmed': '<strong>Order Confirmed:</strong> Your order has been confirmed and is awaiting preparation.',
        Processing: '<strong>Order Confirmed:</strong> Your order has been confirmed and is awaiting preparation.',
        'Preparing Order': '<strong>Preparing Order:</strong> Your order is being prepared.',
        Production: '<strong>Preparing Order:</strong> Your order is being prepared.',
        'Ready for Pickup': '<strong>Ready for Pickup:</strong> Your order is finished. Bring your order code when claiming it.',
        Completed: '<strong>Completed:</strong> This order has been claimed and completed.',
        Cancelled: '<strong>Cancelled:</strong> This order is no longer in the production pipeline.'
    };
    if (statusMessages[o.status]) {
        html += `<div class="order-status-note modal-status-note">${statusMessages[o.status]}${o.estimated_finish_date && o.status === 'Production' ? ` Estimated completion: <strong>${new Date(o.estimated_finish_date+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</strong>.` : ''}</div>`;
    }

    // Notes
    if (o.order_notes) {
        html += `<div class="od-section"><div class="od-section-title">Notes</div><div style="font-size:0.8rem;color:hsl(222 47% 20%);line-height:1.5;padding:10px 12px;background:hsl(210 20% 97%);border-radius:10px;">${escHtml(o.order_notes)}</div></div>`;
    }

    document.getElementById('odBody').innerHTML = html;

    // Footer total
    document.getElementById('odFooter').innerHTML = `
        <div class="od-total-label">${totalQty} item${totalQty !== 1 ? 's' : ''}</div>
        <div class="od-total-value">Total: \u20b1${orderTotal.toFixed(2)}</div>`;

    document.getElementById('odOverlay').classList.add('active');
    document.body.style.overflow = 'hidden';
    const proofOpenButton = document.querySelector('#odBody .od-proof-open');
    if (proofOpenButton && !proofOpenButton.dataset.lightboxBound) {
        proofOpenButton.dataset.lightboxBound = 'true';
        proofOpenButton.addEventListener('click', () => openProofLightbox(proofOpenButton.dataset.proofSrc));
    }
    if (o.delivery_method === 'Delivery' && Number(o.driver_id) > 0) startLiveLocationMap(Number(o.first_id));
    else stopLiveLocationMap();
}

let liveLocationMap = null;
let liveLocationMarker = null;
let liveLocationTimer = null;
let liveLocationRequestId = 0;

function stopLiveLocationMap() {
    liveLocationRequestId++;
    if (liveLocationTimer) clearInterval(liveLocationTimer);
    liveLocationTimer = null;
    if (liveLocationMap) liveLocationMap.remove();
    liveLocationMap = null;
    liveLocationMarker = null;
}

function startLiveLocationMap(orderId) {
    stopLiveLocationMap();
    const requestId = liveLocationRequestId;
    const mapElement = document.getElementById('customerLiveMap');
    if (!mapElement) return;
    if (window.L) {
        liveLocationMap = L.map(mapElement).setView([7.05, 125.60], 12);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(liveLocationMap);
        window.setTimeout(() => liveLocationMap?.invalidateSize(), 300);
    } else {
        document.getElementById('liveLocationStatus').textContent = 'Map tiles are unavailable; loading the rider pinpoint.';
    }

    const updatePosition = async () => {
        try {
            const response = await fetch('live_location_api.php?order_id=' + encodeURIComponent(orderId), { credentials: 'same-origin' });
            const result = await response.json();
            if (requestId !== liveLocationRequestId) return;
            const status = document.getElementById('liveLocationStatus');
            if (!response.ok || !result.success) throw new Error(result.error || 'Unable to load rider location.');
            if (result.available) {
                const point = [Number(result.latitude), Number(result.longitude)];
                if (!Number.isFinite(point[0]) || !Number.isFinite(point[1]) || point[0] < -90 || point[0] > 90 || point[1] < -180 || point[1] > 180) {
                    throw new Error('The rider location is invalid.');
                }
                if (liveLocationMap) {
                    if (!liveLocationMarker) liveLocationMarker = L.marker(point).addTo(liveLocationMap);
                    else liveLocationMarker.setLatLng(point);
                    liveLocationMarker.bindPopup(escHtml(result.driver_name || 'AgriFeeds rider') + '<br>' + point[0].toFixed(6) + ', ' + point[1].toFixed(6));
                    liveLocationMap.panTo(point, { animate: true });
                }
                status.textContent = '';
            } else {
                status.textContent = result.active ? 'Waiting for the rider to start GPS sharing.' : 'No live location is available for this delivery.';
            }
            if (!result.active && liveLocationTimer) {
                clearInterval(liveLocationTimer);
                liveLocationTimer = null;
            }
        } catch (error) {
            const status = document.getElementById('liveLocationStatus');
            if (status && requestId === liveLocationRequestId) {
                status.textContent = error.message || 'Unable to load rider location.';
            }
        }
    };
    updatePosition();
    liveLocationTimer = setInterval(updatePosition, 5000);
}

function closeOrderDetail() {
    document.getElementById('odOverlay').classList.remove('active');
    document.body.style.overflow = '';
    stopLiveLocationMap();
}

function openProofLightbox(imageUrl) {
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
        overlay.remove();
        document.body.style.overflow = previousOverflow;
        document.removeEventListener('keydown', onKeydown);
        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    };
    const onKeydown = event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            close();
        } else if (event.key === 'Tab') {
            event.preventDefault();
            closeButton.focus();
        }
    };
    closeButton.addEventListener('click', close);
    overlay.addEventListener('click', event => {
        if (event.target === overlay) close();
    });
    document.addEventListener('keydown', onKeydown);
    document.body.style.overflow = 'hidden';
    document.body.appendChild(overlay);
    closeButton.focus();
}

// ── Live polling for customer orders ──
let _lastCustOrderData = <?= json_encode(array_map(function($o) { return ['first_id' => $o['first_id'], 'status' => $o['status'], 'delivery_status' => $o['delivery_status'], 'driver_id' => $o['driver_id'], 'driver_name' => $o['driver_name'], 'driver_phone' => $o['driver_phone'], 'driver_vehicle_type' => $o['driver_vehicle_type'], 'bank_transfer_status' => $o['bank_transfer_status'] ?? '', 'bank_transfer_rejection_reason' => $o['bank_transfer_rejection_reason'] ?? '']; }, $orders)) ?>;
const _currentFilter = '<?= addslashes($statusFilter) ?>';

function escHtml(str) {
    const d = document.createElement('div'); d.textContent = str || ''; return d.innerHTML;
}

function getPaymentStatusLabel(order) {
    const status = String(order.payment_status || 'pending');
    const paymentMode = String(order.payment_mode || '').trim().toLowerCase();
    const isCashOnDelivery = ['cod', 'cash on delivery', 'gcash+cod'].includes(paymentMode);
    return isCashOnDelivery && (status.toLowerCase() === 'paid' || order.delivery_status === 'delivered')
        ? 'Already Paid'
        : status;
}

// Timeline builder
const PICKUP_STEPS = ['Order Placed','Order Confirmed','Preparing Order','Ready for Pickup','Completed'];
const DELIVERY_STEPS = ['Order Placed','Driver Assigned','Order Confirmed','Preparing Order','Ready for Pickup','Picked Up','Out for Delivery','Delivered','Completed'];
const STEP_ICONS = {'Order Placed':'\uD83D\uDCDD','Order Confirmed':'\u2705','Preparing Order':'\u2699\uFE0F','Ready for Pickup':'\uD83D\uDCE6','Driver Assigned':'\uD83D\uDE9A','Picked Up':'\uD83D\uDCE6','Out for Delivery':'\uD83D\uDEF5','Delivered':'\u2705','Completed':'\u2705'};
const STATUS_CLASS = {'In Cart':'status-incart','Awaiting payment verification':'status-processing','Payment rejected':'status-cancelled','Order Placed':'status-incart','Order Confirmed':'status-processing','Processing':'status-processing','Preparing Order':'status-production','Production':'status-production','Ready for Pickup':'status-ready','Driver Assigned':'status-ready','Picked Up':'status-ready','Out for Delivery':'status-ready','Delivered':'status-completed','Completed':'status-completed','Cancelled':'status-cancelled'};

function getOrderProgress(order) {
    const steps = order.delivery_method === 'Delivery' ? DELIVERY_STEPS : PICKUP_STEPS;
    const statusIndex = order.delivery_method === 'Delivery'
        ? {'Order Placed':0,'In Cart':0,'Driver Assigned':1,'Order Confirmed':2,'Processing':2,'Preparing Order':3,'Production':3,'Ready for Pickup':4}
        : {'Order Placed':0,'In Cart':0,'Order Confirmed':1,'Processing':1,'Preparing Order':2,'Production':2,'Ready for Pickup':3};
    let index = statusIndex[order.status] ?? -1;
    let label = index >= 0 ? steps[index] : order.status;
    if (order.delivery_method === 'Delivery') {
        const deliveryProgress = {
            assigned: 1,
            accepted: 1,
            order_confirmed: 2,
            preparing_order: 3,
            ready_for_pickup: 4,
            picked_up: 5,
            out_for_delivery: 6,
            delivered: 7
        };
        if (order.status === 'Cancelled') index = -1;
        else if (order.status === 'Completed') index = 8;
        else if (Object.prototype.hasOwnProperty.call(deliveryProgress, order.delivery_status)) index = Math.max(index, deliveryProgress[order.delivery_status]);
        else if (order.status === 'Delivered') index = 7;
        if (index >= 0) label = order.status === 'Completed' ? 'Completed' : steps[index];
    } else if (order.status === 'Completed') {
        index = 4;
        label = 'Completed';
    }
    return {steps, index, label};
}

function formatOrderTimestamp(value) {
    if (!value) return '';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    const month = date.toLocaleString('en-US', {month:'short'});
    const day = date.getDate();
    const year = date.getFullYear();
    const time = date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit', hour12:true});
    return `${month} ${day}, ${year} ${time}`;
}

function buildTimeline(order) {
    if (order.status === 'Cancelled') return '';
    const {steps, index: idx} = getOrderProgress(order);
    const tracking = order.tracking || [];
    let html = '<div class="order-timeline">';
    steps.forEach((s, i) => {
        const done   = i < idx;
        const active = i === idx;
        const cls    = done ? 'done' : (active ? 'active' : '');
        const statusByStep = {
            'Order Placed': 'order_placed',
            'Driver Assigned': ['assigned', 'accepted'],
            'Order Confirmed': 'order_confirmed',
            'Preparing Order': 'preparing_order',
            'Ready for Pickup': 'ready_for_pickup',
            'Picked Up': 'picked_up',
            'Out for Delivery': 'out_for_delivery',
            'Delivered': 'delivered',
            'Completed': ['customer_confirmed', 'auto_completed']
        };
        const matches = Array.isArray(statusByStep[s]) ? statusByStep[s] : [statusByStep[s]];
        const event = tracking.find(item => matches.includes(item.status));
        const timestamp = s === 'Order Placed'
            ? order.created_at
            : s === 'Delivered'
                ? order.delivered_at
                : s === 'Completed' && order.delivery_method === 'Delivery' && order.status === 'Completed'
                    ? (event?.recorded_at || order.delivered_at)
                    : event?.recorded_at;
        html += `<div class="timeline-step ${cls}">
            <div class="step-dot">${done ? '\u2713' : STEP_ICONS[s]}</div>
            <div class="step-label">${s}</div>
            ${timestamp && (done || active) ? `<div class="step-time">${formatOrderTimestamp(timestamp)}</div>` : ''}
        </div>`;
        if (i < steps.length - 1) {
            html += `<div class="timeline-connector ${done ? 'done' : ''}"></div>`;
        }

    });
    html += '</div>';
    return html;
}

function buildStatusNote(order) {
    const messages = {
        'Order Placed': ['processing-note', '<strong>Order Placed:</strong> We received your order.'],
        'Order Confirmed': ['processing-note', '<strong>Order Confirmed:</strong> Your order has been confirmed and is awaiting preparation.'],
        Processing: ['processing-note', '<strong>Order Confirmed:</strong> Your order has been confirmed and is awaiting preparation.'],
        'Preparing Order': ['production-note', '<strong>Preparing Order:</strong> Your order is being prepared.'],
        Production: ['production-note', '<strong>Preparing Order:</strong> Your order is being prepared.'],
        'Picked Up': ['ready-note', '<strong>Picked Up:</strong> The rider collected your order from the partner store.'],
        'Out for Delivery': ['ready-note', '<strong>Out for Delivery:</strong> The rider is on the way to your address.'],
    };
    const message = messages[order.status];
    if (!message) return '';
    let extra = '';
    if (['Production', 'Preparing Order'].includes(order.status) && order.estimated_finish_date) {
        extra = ` Estimated completion: <strong>${new Date(order.estimated_finish_date+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</strong>.`;
    }
    if (order.status === 'Ready for Pickup' && order.scheduled_release) {
        extra = ` Pickup date: <strong>${new Date(order.scheduled_release+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</strong>.`;
    }
    return `<div class="order-status-note ${message[0]}">${message[1]}${extra}</div>`;
}

function buildPickupStatusNote(order) {
    if (order.status !== 'Ready for Pickup' || order.delivery_method === 'Delivery') return '';
    const releaseText = order.scheduled_release
        ? ` Pickup date: <strong>${new Date(order.scheduled_release + 'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</strong>.`
        : '';
    return `<div class="order-status-note ready-note order-footer-status"><strong>Ready for Pickup:</strong> Your order is finished and ready at AgriFeeds Digital. Please bring your order code when claiming it.${releaseText}</div>`;
}

function hasAssignedRider(order) {
    return order.delivery_method === 'Delivery'
        && Number(order.driver_id) > 0
        && (order.status === 'Ready for Pickup' || ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery', 'delivered'].includes(order.delivery_status));
}

function buildRiderProfile(order, expanded = false) {
    if (!hasAssignedRider(order)) return '';
    const riderName    = order.driver_name || 'Assigned rider';
    const riderPhone   = order.driver_phone || '';
    const vehicleType  = order.driver_vehicle_type || '';
    const initial      = riderName.charAt(0).toUpperCase();
    const vehicleEmoji = (() => {
        const v = vehicleType.toLowerCase();
        if (['motorcycle','mio','motor'].includes(v)) return '🏍️';
        if (['van','truck'].includes(v)) return '🚐';
        if (v === 'car') return '🚗';
        if (['bicycle','bike'].includes(v)) return '🚲';
        return '🛵';
    })();
    const vehicleBadge = vehicleType
        ? `<span class="rider-vehicle-badge">${vehicleEmoji} ${escHtml(vehicleType.charAt(0).toUpperCase() + vehicleType.slice(1))}</span>`
        : '';
    const showContact = !['Delivered', 'Completed', 'Cancelled'].includes(order.status)
        && !['delivered', 'cancelled'].includes(order.delivery_status);
    const callBtn = riderPhone && showContact
        ? `<a class="rider-profile-call" href="tel:${encodeURIComponent(riderPhone)}" aria-label="Call rider">
               <span class="rider-profile-call-icon">📞</span>
               <span>${expanded ? 'Call rider' : 'Call'}</span>
           </a>`
        : '';
    return `<div class="rider-profile${expanded ? ' od-rider-profile' : ''}" aria-label="Assigned rider contact">
        <div class="rider-profile-avatar" aria-hidden="true">${escHtml(initial)}</div>
        <div class="rider-profile-info">
            <div class="rider-profile-label">${expanded ? 'Your assigned rider' : 'Your rider'}</div>
            <div class="rider-profile-name">${escHtml(riderName)}</div>
            <div class="rider-profile-meta">
                ${vehicleBadge}
                ${showContact ? `<span class="rider-profile-phone">${riderPhone ? escHtml(riderPhone) : 'No number provided'}</span>` : ''}
            </div>
        </div>
        ${callBtn}
    </div>`;
}

function buildOrderCard(o) {
    // o is a batch object: { first_id, batch_id, product_name, image, status, items[], ... }
    const orderId  = String(o.first_id).padStart(3, '0');
    const dateStr  = new Date(o.created_at).toLocaleDateString('en-US', { month:'short', day:'numeric', year:'numeric' }) + ' ' + new Date(o.created_at).toLocaleTimeString('en-US', { hour:'numeric', minute:'2-digit', hour12:true });
    const updStr   = new Date(o.updated_at || o.created_at).toLocaleDateString('en-US', { month:'short', day:'numeric', year:'numeric' });
    const progress = getOrderProgress(o);
    const sc       = STATUS_CLASS[progress.label] || 'status-incart';
    const cancelled = o.status === 'Cancelled';
    const isMulti  = o.items && o.items.length > 1;

    // Photos
    const productImage = (items[0] && items[0].variant_img) || o.product_img || '';
    const photosHtml = productImage
        ? `<div class="order-ref-photos product-order-image"><img src="../${escHtml(productImage)}" alt="${escHtml(o.product_name)}" onerror="showProductImagePlaceholder(this)"></div>`
        : `<div class="order-ref-photos product-order-image image-unavailable"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></div>`;

    // Items list
    const items = o.items || [];
    let itemsHtml = '';
    let totalPrice = 0;
    let totalQty = 0;
    items.forEach(it => {
        const p = parseFloat(it.price) || 0;
        const q = parseInt(it.quantity) || 1;
        totalPrice += p * q;
        totalQty += q;
        itemsHtml += `<div style="display:flex;align-items:baseline;gap:0.4rem;flex-wrap:wrap;margin-top:3px;">`;
        if (it.variant_name) {
            itemsHtml += `<span class="variant-label" style="margin-top:0;">${escHtml(it.variant_name)}${it.size ? `<span style="color:hsl(215 16% 47%);font-weight:500;"> \u2014 ${escHtml(it.size)}</span>` : ''}</span>`;
        }
        itemsHtml += `<span class="qty-price" style="margin-top:0;">\u00d7${q}${p > 0 ? ` @ \u20b1${p.toFixed(2)} = <strong style="color:#ff6b35;">\u20b1${(p*q).toFixed(2)}</strong>` : ''}</span>`;
        itemsHtml += `</div>`;
    });
    const deliveryFee = parseFloat(o.delivery_fee) || 0;
    const orderTotal = totalPrice + deliveryFee;
    const deliveryFeePending = o.delivery_method === 'Delivery'
        && deliveryFee <= 0
        && totalPrice < 3000
        && (!o.delivery_latitude || !o.delivery_longitude);
    const isCashOnDeliverySplit = false;
    if ((isMulti || deliveryFee > 0 || deliveryFeePending) && (totalPrice > 0 || deliveryFee > 0)) {
        itemsHtml += `<div style="margin-top:6px;font-size:0.78rem;color:hsl(222 47% 11%);border-top:1px solid hsl(214 32% 91%);padding-top:4px;">
            <div>Product subtotal: \u20b1${totalPrice.toFixed(2)}${isMulti ? ` (${totalQty} pcs)` : ''}</div>
            ${deliveryFee > 0 ? `<div>Delivery fee: \u20b1${deliveryFee.toFixed(2)}</div>` : deliveryFeePending ? '<div>Delivery fee: To be confirmed by dispatch</div>' : ''}
            <div style="font-weight:700;">Order total${deliveryFeePending ? ' (delivery fee pending)' : ''}: \u20b1${orderTotal.toFixed(2)}</div>
        </div>`;
    }

    const paymentAmount = parseFloat(o.down_payment_amount) || 0;
    const paymentLabel = orderTotal > 0 && paymentAmount >= orderTotal - 0.005 ? 'Full Payment' : 'Down Payment';

    // Pills
    let pillsHtml = '';
    if (parseFloat(o.down_payment_amount) > 0) {
        pillsHtml += `<div class="info-pill payment">\uD83D\uDCF1 ${paymentLabel}: <strong>\u20b1${paymentAmount.toFixed(2)}</strong>${o.gcash_reference ? ` &bull; Ref: ${escHtml(o.gcash_reference)}` : ''}</div>`;
    }
    if (o.payment_mode === 'Bank Transfer' && o.bank_transfer_reference) {
        pillsHtml += `<div class="info-pill payment">Bank transfer reference: ${escHtml(o.bank_transfer_reference)}</div>`;
    }
    if (o.scheduled_release) {
        pillsHtml += `<div class="info-pill release">\uD83D\uDCC5 Release: ${new Date(o.scheduled_release+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}</div>`;
    }
    if (!['Delivered', 'Completed'].includes(o.status) && o.estimated_finish_date) {
        const days = o.estimated_working_days ? ` (${o.estimated_working_days} working day${Number(o.estimated_working_days) === 1 ? '' : 's'})` : '';
        pillsHtml += `<div class="info-pill">\u23F1 Estimated finish: ${new Date(o.estimated_finish_date+'T00:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})}${days}</div>`;
    }
    if (o.order_notes) {
        pillsHtml += `<div class="info-pill notes">\uD83D\uDCAC ${escHtml(o.order_notes)}</div>`;
    }
    if (o.status === 'Cancelled' && o.cancellation_reason) {
        pillsHtml += `<div class="info-pill notes">Cancellation reason: ${escHtml(o.cancellation_reason)}</div>`;
    }
    pillsHtml += `<div class="info-pill">\uD83C\uDFEA ${escHtml(o.merchant_name || 'AgriFeeds inventory')}</div>`;
    pillsHtml += `<div class="info-pill">\uD83D\uDCE6 ${escHtml(o.delivery_method || 'Pickup')} · ${escHtml((o.delivery_status || 'pending').replaceAll('_', ' '))}</div>`;
    pillsHtml += `<div class="info-pill">\uD83D\uDCB3 Payment: ${escHtml(getPaymentStatusLabel(o))}</div>`;
    pillsHtml += buildRiderProfile(o);
    if (o.delivery_address) pillsHtml += `<div class="info-pill notes">\uD83D\uDCCD ${escHtml(o.delivery_address)}</div>`;
    if (o.delivery_latitude && o.delivery_longitude) {
        const mapUrl = 'https://maps.google.com/?q=' + encodeURIComponent(o.delivery_latitude + ',' + o.delivery_longitude);
        pillsHtml += `<a class="info-pill" target="_blank" rel="noopener" href="${mapUrl}">Delivery map</a>`;
    }
    if (o.tracking && o.tracking.length) {
        const latest = o.tracking[0];
        const actor = latest.actor_name || (latest.actor_type === 'system' && latest.driver_id
            ? 'Rider'
            : ({driver:'Rider',store:'Store',dispatch:'Dispatch',admin:'Admin',customer:'Customer',system:'System'}[latest.actor_type] || (latest.driver_id ? 'Rider' : 'System')));
        pillsHtml += `<div class="info-pill">Latest tracking: ${escHtml((latest.status || '').replaceAll('_', ' '))} · ${formatOrderTimestamp(latest.recorded_at)} · Updated by ${escHtml(actor)}${latest.notes ? ` — ${escHtml(latest.notes)}` : ''}</div>`;
    }
    const bankTransferStatusNote = o.payment_mode !== 'Bank Transfer'
        ? ''
        : o.bank_transfer_status === 'pending'
            ? `<div class="order-status-note processing-note"><strong>Awaiting payment verification:</strong> We received your bank transfer details.${o.bank_transfer_deadline ? ` Pay before ${new Date(o.bank_transfer_deadline.replace(' ', 'T')).toLocaleString('en-PH', {dateStyle:'medium',timeStyle:'short'})}.` : ''}</div>`
            : o.bank_transfer_status === 'rejected'
                ? `<div class="order-status-note cancelled-note"><strong>Bank transfer rejected:</strong> ${escHtml(o.bank_transfer_rejection_reason || 'Please contact support for details.')}</div>`
                : '';

    const batchParam = o.batch_id ? `,'${escHtml(o.batch_id)}'` : ',""';
    const cancelBtn = ['In Cart','Order Placed','Order Confirmed','Processing'].includes(o.status) ? `<button class="btn-cancel" onclick="cancelOrder(${o.first_id}${batchParam})">Cancel Order</button>` : '';
    const multiTag  = isMulti ? `<span style="font-size:0.65rem;background:hsl(214 32% 91%);color:hsl(222 47% 25%);padding:2px 8px;border-radius:10px;font-weight:700;">${items.length} variants</span>` : '';
    const isDelivered = o.delivery_method === 'Delivery' && ['Delivered', 'Completed'].includes(o.status) && o.delivery_status === 'delivered';
    const isRateable = o.delivery_method === 'Delivery'
        ? ['Delivered', 'Completed'].includes(o.status) && o.delivery_status === 'delivered'
        : o.status === 'Completed';
    const confirmReceiptBtn = o.delivery_method === 'Delivery' && o.status === 'Delivered' && o.delivery_status === 'delivered'
        ? `<button type="button" class="btn-confirm-receipt" onclick="confirmReceipt(${Number(o.first_id)})">Confirm receipt</button>`
        : '';
    const reviewActions = isRateable ? items.map(item => {
        if (!item.review_status) {
            const itemImg = item.variant_img || o.product_img || '';
            const itemVar = item.size || item.variant_name || '';
            const driverName = o.driver_name || '';
            const delivMethod = o.delivery_method || 'Pickup';
            return `<button type="button" class="btn-rate-order" data-review-order-id="${Number(item.id)}" onclick='openReviewModal(${Number(item.id)}, ${JSON.stringify(o.product_name).replace(/'/g, "&#39;")}, ${JSON.stringify(itemImg).replace(/'/g, "&#39;")}, ${JSON.stringify(itemVar).replace(/'/g, "&#39;")}, ${JSON.stringify(driverName).replace(/'/g, "&#39;")}, ${JSON.stringify(delivMethod).replace(/'/g, "&#39;")})'>⭐ Rate Product & Rider</button>`;
        }
        const itemImg = item.variant_img || o.product_img || '';
        const itemVar = item.size || item.variant_name || '';
        const driverName = o.driver_name || '';
        const delivMethod = o.delivery_method || 'Pickup';
        return `<button type="button" class="btn-rate-order" data-review-order-id="${Number(item.id)}" onclick='openReviewModal(${Number(item.id)}, ${JSON.stringify(o.product_name).replace(/'/g, "&#39;")}, ${JSON.stringify(itemImg).replace(/'/g, "&#39;")}, ${JSON.stringify(itemVar).replace(/'/g, "&#39;")}, ${JSON.stringify(driverName).replace(/'/g, "&#39;")}, ${JSON.stringify(delivMethod).replace(/'/g, "&#39;")}, true)'>⭐ View/Edit Rating</button>`;
    }).join('') : '';
    const viewBtn = `<button class="btn-view-details" type="button" data-order-details="${encodeURIComponent(JSON.stringify(o))}">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        View Details
    </button>`;

    return `<div class="order-card" id="order-${o.first_id}">
        <div class="order-card-header">
            <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
                <span class="order-id-badge">ORD-${orderId}</span>
                <span class="status-badge ${sc}">${escHtml(progress.label)}</span>
                ${multiTag}
            </div>
            <span class="order-date">${dateStr}</span>
        </div>
        ${buildTimeline(o)}
        ${bankTransferStatusNote}
        ${buildStatusNote(o)}
        <div class="order-body-grid">
            ${photosHtml}
            <div class="order-product-info">
                <div class="product-name">${escHtml(o.product_name)}</div>
                ${itemsHtml}
            </div>
        </div>
        ${pillsHtml ? `<div class="info-row">${pillsHtml}</div>` : ''}
        <div class="order-footer">
            <div style="font-size:0.72rem;color:hsl(215 16% 55%);">Updated ${updStr}</div>
            <div style="display:flex;gap:8px;align-items:center;">
                ${viewBtn}
                ${confirmReceiptBtn}
                ${reviewActions}
                ${cancelBtn}
            </div>
            ${buildPickupStatusNote(o)}
            ${(o.status === 'Completed' || isDelivered)
                ? `<div class="order-status-note completed-note order-footer-status"><strong>${o.status === 'Completed' ? 'Completed' : 'Delivered'}:</strong> ${o.status === 'Completed' ? 'You confirmed receipt of this order.' : 'Your order has been delivered.'}</div>`
                : o.status === 'Cancelled'
                    ? '<div class="order-status-note cancelled-note order-footer-status"><strong>Cancelled:</strong> This order was cancelled and is no longer in the production pipeline.</div>'
                    : ''}
        </div>
    </div>`;
}

function pollCustomerOrders() {
    fetch('poll_api.php?action=orders&status=' + encodeURIComponent(_currentFilter))
        .then(r => r.json())
        .then(data => {
            const newOrders = data.orders; // array of batch objects
            const newMap = newOrders.map(o => [o.first_id, o.status, o.delivery_status, o.driver_id, o.driver_name, o.driver_phone, o.driver_vehicle_type, o.bank_transfer_status, o.bank_transfer_rejection_reason].join(':')).join(',');
            const oldMap = _lastCustOrderData.map(o => [o.first_id, o.status, o.delivery_status, o.driver_id, o.driver_name, o.driver_phone, o.driver_vehicle_type, o.bank_transfer_status, o.bank_transfer_rejection_reason].join(':')).join(',');

            if (newMap !== oldMap) {
                // Detect status changes for toasts
                const oldStatusMap = {};
                _lastCustOrderData.forEach(o => oldStatusMap[o.first_id] = o.status);
                newOrders.forEach(o => {
                    if (oldStatusMap[o.first_id] && oldStatusMap[o.first_id] !== o.status) {
                        showToast('Order Updated', 'ORD-' + String(o.first_id).padStart(3,'0') + ' is now \u201c' + o.status + '\u201d', 'info');
                    }
                });

                // Rebuild list
                const container = document.querySelector('.orders-list');
                const emptyState = document.querySelector('.empty-state');
                if (newOrders.length === 0) {
                    if (container) container.remove();
                    if (!emptyState) {
                        document.querySelector('.main-content').insertAdjacentHTML('beforeend', '<div class="empty-state"><h3>No orders found</h3><p>You don\'t have any orders matching this filter.</p></div>');
                    }
                } else {
                    if (emptyState) emptyState.remove();
                    if (container) {
                        container.innerHTML = newOrders.map(buildOrderCard).join('');
                    } else {
                        document.querySelector('.main-content').insertAdjacentHTML('beforeend', '<div class="orders-list">' + newOrders.map(buildOrderCard).join('') + '</div>');
                    }
                }

                // Update filter counts
                const counts = data.counts;
                const filterBtns = document.querySelectorAll('.filter-btn .filter-count');
                if (filterBtns[0]) filterBtns[0].textContent = '(' + counts.all + ')';
                if (filterBtns[1]) filterBtns[1].textContent = '(' + counts.in_cart + ')';
                if (filterBtns[2]) filterBtns[2].textContent = '(' + counts.order_placed + ')';
                if (filterBtns[3]) filterBtns[3].textContent = '(' + counts.order_confirmed + ')';
                if (filterBtns[4]) filterBtns[4].textContent = '(' + counts.preparing_order + ')';
                if (filterBtns[5]) filterBtns[5].textContent = '(' + counts.ready_for_pickup + ')';
                if (filterBtns[6]) filterBtns[6].textContent = '(' + counts.completed + ')';

                _lastCustOrderData = newOrders.map(o => ({ first_id: o.first_id, status: o.status, delivery_status: o.delivery_status, driver_id: o.driver_id, driver_name: o.driver_name, driver_phone: o.driver_phone, driver_vehicle_type: o.driver_vehicle_type, bank_transfer_status: o.bank_transfer_status, bank_transfer_rejection_reason: o.bank_transfer_rejection_reason }));
            }
        })
        .catch(() => {});
}

setInterval(pollCustomerOrders, 5000);
</script>
<?php include 'chatbot_widget.php'; ?>
</body>
</html>
