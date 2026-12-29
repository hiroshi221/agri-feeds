<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once '../checkout_pricing_helper.php';
require_once 'check_customer.php';
require_once __DIR__ . '/../delivery_status_helper.php';
header('Content-Type: application/json');

$customerId = (int)$_SESSION['user_id'];
$action = $_GET['action'] ?? '';

// ── Sidebar badge counts ──
if ($action === 'sidebar_badges') {
    require_once __DIR__ . '/../seen_helper.php';
    $badges = getCustomerBadgeCounts($conn, $customerId);
    $badges['cart_count'] = (int)$conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status = 'In Cart'")->fetch_assoc()['c'];
    echo json_encode($badges);
    exit;
}

// ── Orders: return customer's orders grouped by batch ──
if ($action === 'orders') {
    $deliveryConfig = loadCheckoutDeliveryConfig();
    autoCompleteDeliveredOrders($conn, (int)($deliveryConfig['delivered_auto_complete_days'] ?? 7));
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
    $res = $conn->query("SELECT co.*, bt.reference_number AS bank_transfer_reference, bt.deadline_at AS bank_transfer_deadline, bt.status AS bank_transfer_status, bt.rejection_reason AS bank_transfer_rejection_reason, ps.business_name AS merchant_name, d.full_name AS driver_name, d.phone AS driver_phone, d.vehicle_type AS driver_vehicle_type FROM customer_orders co LEFT JOIN bank_transfer_payments bt ON bt.order_id=co.id OR (bt.batch_id IS NOT NULL AND bt.batch_id=co.batch_id) LEFT JOIN partner_stores ps ON ps.merchant_id=co.merchant_id LEFT JOIN drivers d ON d.driver_id=co.driver_id $where ORDER BY co.created_at DESC");
    $rawOrders = [];
    while ($r = $res->fetch_assoc()) $rawOrders[] = $r;
    $orderIds = array_map('intval', array_column($rawOrders, 'id'));
    $reviewedOrders = [];
    $trackingByOrder = [];
    if ($orderIds) {
        $orderIdList = implode(',', $orderIds);
        $reviewResult = $conn->query("SELECT order_id, product_id, status FROM product_reviews WHERE customer_id = $customerId AND order_id IN ($orderIdList)");
        while ($review = $reviewResult->fetch_assoc()) {
            $reviewedOrders[(int)$review['order_id'] . ':' . (int)$review['product_id']] = $review['status'];
        }
        $trackingActorColumns = getDeliveryTrackingActorSelect($conn);
        $trackingResult = $conn->query("SELECT order_id, driver_id, $trackingActorColumns, status, latitude, longitude, notes, recorded_at FROM delivery_tracking WHERE order_id IN ($orderIdList) AND status NOT IN ('location_update', 'admin_override') ORDER BY recorded_at DESC LIMIT 500");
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

    // Group by batch_id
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
                'down_payment_amount' => $o['down_payment_amount'],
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
                'delivery_type'       => $o['delivery_type'] ?? $o['delivery_method'] ?? 'Delivery',
                'delivery_barangay'   => $o['delivery_barangay'] ?? '',
                'street_purok'        => $o['street_purok'] ?? '',
                'delivery_landmark'   => $o['delivery_landmark'] ?? '',
                'contact_name'        => $o['contact_name'] ?? '',
                'contact_phone'       => $o['contact_phone'] ?? '',
                'distance_km'         => $o['distance_km'] ?? null,
                'delivery_fee'        => $o['delivery_fee'] ?? 0,
                'delivery_discount'   => $o['delivery_discount'] ?? 0,
                'weight_kg'           => $o['weight_kg'] ?? 0,
                'store_id'            => array_key_exists('store_id', $o) ? $o['store_id'] : ($o['merchant_id'] ?? null),
                'scheduled_date'      => $o['scheduled_date'] ?? null,
                'scheduled_slot'      => $o['scheduled_slot'] ?? null,
                'rider_notes'         => $o['rider_notes'] ?? '',
                'driver_id'           => $o['driver_id'] ?? null,
                'driver_name'         => $o['driver_name'] ?? '',
                'driver_phone'        => shouldHideRiderContact($o) ? '' : ($o['driver_phone'] ?? ''),
                'driver_vehicle_type' => $o['driver_vehicle_type'] ?? '',
                'payment_status'      => $o['payment_status'] ?? 'pending',
                'tracking'            => [],
                'items'               => [],
            ];
        }
        foreach ($trackingByOrder[(int)$o['id']] ?? [] as $trackingEvent) {
            $batchMap[$key]['tracking'][] = $trackingEvent;
        }
        if (!empty($o['delivery_proof_image'])) {
            $batchMap[$key]['delivery_proof_image'] = true;
            $batchMap[$key]['proof_order_id'] = (int)$o['id'];
            $batchMap[$key]['delivered_at'] = $o['delivered_at'] ?? $batchMap[$key]['delivered_at'];
            $batchMap[$key]['driver_id'] = $o['driver_id'] ?? $batchMap[$key]['driver_id'];
            $batchMap[$key]['driver_name'] = $o['driver_name'] ?? $batchMap[$key]['driver_name'];
        }
        $vid = $o['variant_id'] ?? 0;
        $batchMap[$key]['items'][] = [
            'id'           => $o['id'],
            'product_id'   => $o['product_id'],
            'review_status' => $reviewedOrders[(int)$o['id'] . ':' . (int)$o['product_id']] ?? '',
            'variant_name' => $o['variant_name'] ?? '',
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

    // Counts
    $allCount         = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId")->fetch_assoc()['c'];
    $cartCount        = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status = 'In Cart'")->fetch_assoc()['c'];
    $placedCount      = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Order Placed','Awaiting payment verification','Payment rejected')")->fetch_assoc()['c'];
    $confirmedCount   = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Order Confirmed','Processing')")->fetch_assoc()['c'];
    $preparingCount   = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status IN ('Preparing Order','Production')")->fetch_assoc()['c'];
    $readyCount       = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND status = 'Ready for Pickup'")->fetch_assoc()['c'];
    $completedCount   = $conn->query("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = $customerId AND (status IN ('Delivered','Completed') OR (delivery_method = 'Delivery' AND delivery_status = 'delivered'))")->fetch_assoc()['c'];

    echo json_encode([
        'orders' => $orders,
        'counts' => [
            'all'              => (int)$allCount,
            'in_cart'          => (int)$cartCount,
            'order_placed'     => (int)$placedCount,
            'order_confirmed'  => (int)$confirmedCount,
            'preparing_order'  => (int)$preparingCount,
            'ready_for_pickup' => (int)$readyCount,
            'completed'        => (int)$completedCount,
        ]
    ]);
    exit;
}

// ── Products: return active products for dashboard ──
if ($action === 'products') {
    $res = $conn->query("SELECT p.*, pc.category_name, ps.business_name AS merchant_name, ps.latitude AS merchant_latitude, ps.longitude AS merchant_longitude, (SELECT CASE WHEN COUNT(NULLIF(pv.image, '')) > 0 THEN COUNT(DISTINCT NULLIF(pv.image, '')) ELSE COUNT(*) END FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1) as variant_count, (SELECT COUNT(*) FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1 AND pv.quantity > 0) as available_variant_count, (SELECT COUNT(*) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS review_count, (SELECT AVG(rating) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS average_rating FROM product p LEFT JOIN product_category pc ON pc.category_id = p.category_id LEFT JOIN partner_stores ps ON ps.merchant_id=p.merchant_id WHERE p.is_active = 1 AND (p.merchant_id IS NULL OR ps.status='active') ORDER BY p.product_id DESC");
    $products = [];
    while ($r = $res->fetch_assoc()) $products[] = $r;
    echo json_encode(['products' => $products, 'count' => count($products)]);
    exit;
}

echo json_encode(['error' => 'Unknown action']);
