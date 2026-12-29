<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../security_headers.php';
require_once '../db_conn.php';
require_once '../checkout_pricing_helper.php';
require_once '../bank_transfer_payment_helper.php';
require_once 'check_customer.php';
require_once '../inventory_helper.php';
require_once '../csrf_helper.php';
require_once '../schedule_helper.php';
require_once '../admin_notification_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
}

$customerId = $_SESSION['user_id'];
$customerName = $_SESSION['username'] ?? 'Customer';
$isEmbeddedShopCheckout = ($_GET['checkout_embed'] ?? '') === '1';
$checkoutPricingConfig = loadCheckoutPricingConfig($conn);
$checkoutDeliveryConfig = loadCheckoutDeliveryConfig();
$bankTransferConfig = bankTransferConfig($conn);
$bankTransferDetailsConfigured = $bankTransferConfig['bank_name'] !== ''
    && $bankTransferConfig['account_name'] !== ''
    && $bankTransferConfig['account_number'] !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    header('Content-Type: application/json');
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $hasDeliveryProfileFields = isset($_POST['delivery_barangay'], $_POST['delivery_street_purok'])
        && array_key_exists('delivery_latitude', $_POST)
        && array_key_exists('delivery_longitude', $_POST);
    $deliveryBarangay = trim($_POST['delivery_barangay'] ?? '');
    $deliveryStreet = trim($_POST['delivery_street_purok'] ?? '');
    $deliveryLandmark = trim($_POST['delivery_landmark'] ?? '');
    $deliveryLatitude = filter_var($_POST['delivery_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $deliveryLongitude = filter_var($_POST['delivery_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($hasDeliveryProfileFields) {
        $address = implode(', ', array_filter([
            $deliveryStreet,
            $deliveryBarangay,
            $deliveryLandmark,
            $checkoutDeliveryConfig['city_label'],
        ]));
    }

    if ($firstName === '' || (!$hasDeliveryProfileFields && $lastName === '') || $email === '') {
        echo json_encode(['success' => false, 'message' => 'First name, last name and email are required.']);
        exit;
    }
    if ($password !== '' && strlen($password) < 6) {
        echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters.']);
        exit;
    }
    if ($password !== $confirmPassword) {
        echo json_encode(['success' => false, 'message' => 'Passwords do not match.']);
        exit;
    }
    if ($hasDeliveryProfileFields) {
        $normalizedPhone = preg_replace('/[\s()+-]+/', '', $phone);
        if (!in_array($deliveryBarangay, $checkoutDeliveryConfig['barangays'], true)
            || $deliveryStreet === ''
            || !preg_match('/^(?:63|0)?9\d{9}$/', $normalizedPhone)
            || $deliveryLatitude === false || $deliveryLongitude === false
            || $deliveryLatitude < -90 || $deliveryLatitude > 90
            || $deliveryLongitude < -180 || $deliveryLongitude > 180) {
            echo json_encode(['success' => false, 'message' => 'Enter a valid service-area address, Philippine mobile number, and map pin.']);
            exit;
        }
        if (!checkoutLocationIsInServiceArea((float)$deliveryLatitude, (float)$deliveryLongitude, $checkoutDeliveryConfig)) {
            echo json_encode(['success' => false, 'message' => 'Your delivery pin must be inside the service area.']);
            exit;
        }
    }

    $emailCheck = $conn->prepare('SELECT customer_id FROM customer WHERE email = ? AND customer_id <> ? LIMIT 1');
    $emailCheck->bind_param('si', $email, $customerId);
    $emailCheck->execute();
    if ($emailCheck->get_result()->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => 'That email is already registered.']);
        exit;
    }

    if ($hasDeliveryProfileFields && $password !== '') {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $profileStmt = $conn->prepare('UPDATE customer SET first_name=?, last_name=?, email=?, phone=?, address=?, delivery_barangay=?, delivery_street_purok=?, delivery_landmark=?, delivery_latitude=?, delivery_longitude=?, password=? WHERE customer_id=?');
        $profileStmt->bind_param('ssssssssddsi', $firstName, $lastName, $email, $phone, $address, $deliveryBarangay, $deliveryStreet, $deliveryLandmark, $deliveryLatitude, $deliveryLongitude, $hashedPassword, $customerId);
    } elseif ($hasDeliveryProfileFields) {
        $profileStmt = $conn->prepare('UPDATE customer SET first_name=?, last_name=?, email=?, phone=?, address=?, delivery_barangay=?, delivery_street_purok=?, delivery_landmark=?, delivery_latitude=?, delivery_longitude=? WHERE customer_id=?');
        $profileStmt->bind_param('ssssssssddi', $firstName, $lastName, $email, $phone, $address, $deliveryBarangay, $deliveryStreet, $deliveryLandmark, $deliveryLatitude, $deliveryLongitude, $customerId);
    } elseif ($password !== '') {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $profileStmt = $conn->prepare('UPDATE customer SET first_name = ?, last_name = ?, email = ?, phone = ?, address = ?, password = ? WHERE customer_id = ?');
        $profileStmt->bind_param('ssssssi', $firstName, $lastName, $email, $phone, $address, $hashedPassword, $customerId);
    } else {
        $profileStmt = $conn->prepare('UPDATE customer SET first_name = ?, last_name = ?, email = ?, phone = ?, address = ? WHERE customer_id = ?');
        $profileStmt->bind_param('sssssi', $firstName, $lastName, $email, $phone, $address, $customerId);
    }

    if (!$profileStmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Unable to update your profile. Please try again.']);
        exit;
    }

    $_SESSION['email'] = $email;
    echo json_encode(['success' => true, 'message' => 'Profile updated successfully.']);
    exit;
}

$profile = [
    'username' => $customerName,
    'first_name' => '',
    'last_name' => '',
    'email' => $_SESSION['email'] ?? '',
    'phone' => '',
    'address' => '',
    'delivery_barangay' => '',
    'delivery_street_purok' => '',
    'delivery_landmark' => '',
    'delivery_latitude' => null,
    'delivery_longitude' => null,
];
$profileStmt = $conn->prepare('SELECT username, first_name, last_name, email, phone, address, delivery_barangay, delivery_street_purok, delivery_landmark, delivery_latitude, delivery_longitude FROM customer WHERE customer_id = ? LIMIT 1');
$profileStmt->bind_param('i', $customerId);
$profileStmt->execute();
$profileResult = $profileStmt->get_result();
if ($profileResult && ($profileRow = $profileResult->fetch_assoc())) {
    $profile = array_merge($profile, $profileRow);
}
$checkoutAccountProfile = [
    'first_name' => (string)$profile['first_name'],
    'last_name' => (string)$profile['last_name'],
    'email' => (string)$profile['email'],
    'phone' => (string)$profile['phone'],
    'barangay' => (string)$profile['delivery_barangay'],
    'street' => (string)$profile['delivery_street_purok'],
    'landmark' => (string)$profile['delivery_landmark'],
    'latitude' => is_numeric($profile['delivery_latitude']) ? (float)$profile['delivery_latitude'] : null,
    'longitude' => is_numeric($profile['delivery_longitude']) ? (float)$profile['delivery_longitude'] : null,
];

if (isset($_GET['get_variants'])) {
    header('Content-Type: application/json');
    $pid = (int)$_GET['get_variants'];
    $res = $conn->query("SELECT * FROM product_variants WHERE product_id = $pid AND is_active = 1 ORDER BY variant_id ASC");
    $variants = [];
    while ($r = $res->fetch_assoc()) $variants[] = $r;
    echo json_encode($variants);
    exit;
}

if (isset($_GET['get_reviews'])) {
    header('Content-Type: application/json');
    $pid = (int)$_GET['get_reviews'];
    $page = max(1, (int)($_GET['review_page'] ?? 1));
    $pageSize = 10;
    $offset = ($page - 1) * $pageSize;
    $summaryStmt = $conn->prepare("
        SELECT COUNT(*) AS review_count, COALESCE(AVG(rating), 0) AS average_rating
        FROM product_reviews
        WHERE product_id = ? AND status = 'published'
    ");
    if (!$summaryStmt) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load product reviews.']);
        exit;
    }
    $summaryStmt->bind_param('i', $pid);
    if (!$summaryStmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load product reviews.']);
        exit;
    }
    $summary = $summaryStmt->get_result()->fetch_assoc();

    $stmt = $conn->prepare("
        SELECT pr.review_id, pr.rating, pr.driver_rating, pr.seller_rating, pr.delivery_speed_rating,
               pr.delivery_tags, pr.driver_comment, pr.review_image, pr.is_anonymous, pr.review_text, pr.created_at,
               c.username, c.first_name, c.last_name
        FROM product_reviews pr
        LEFT JOIN customer c ON c.customer_id = pr.customer_id
        WHERE pr.product_id = ? AND pr.status = 'published'
        ORDER BY pr.created_at DESC
        LIMIT ? OFFSET ?
    ");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load product reviews.']);
        exit;
    }
    $stmt->bind_param('iii', $pid, $pageSize, $offset);
    if (!$stmt->execute()) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load product reviews.']);
        exit;
    }
    $res = $stmt->get_result();
    $reviews = [];
    while ($r = $res->fetch_assoc()) {
        $isAnon = !empty($r['is_anonymous']);
        if ($isAnon) {
            $name = 'Anonymous Buyer';
        } else {
            $first = trim($r['first_name'] ?? '');
            $last  = trim($r['last_name'] ?? '');
            if ($first !== '' || $last !== '') {
                $name = trim($first . ' ' . ($last !== '' ? mb_substr($last, 0, 1) . '.' : ''));
            } else {
                $name = $r['username'] ?: 'Customer';
            }
        }
        $rating = max(1, min(5, (int)$r['rating']));
        $reviews[] = [
            'review_id'     => (int)$r['review_id'],
            'name'          => $name,
            'is_anonymous'  => $isAnon,
            'rating'        => $rating,
            'driver_rating' => $r['driver_rating'] !== null ? (int)$r['driver_rating'] : null,
            'seller_rating' => $r['seller_rating'] !== null ? (int)$r['seller_rating'] : null,
            'delivery_tags' => $r['delivery_tags'] ?? '',
            'image'         => !empty($r['review_image']) ? $r['review_image'] : null,
            'text'          => $r['review_text'] ?? '',
            'date'          => !empty($r['created_at']) ? date('M d, Y', strtotime($r['created_at'])) : '',
        ];
    }
    $count = (int)($summary['review_count'] ?? 0);
    echo json_encode([
        'success'        => true,
        'reviews'        => $reviews,
        'count'          => $count,
        'average_rating' => round((float)($summary['average_rating'] ?? 0), 1),
        'page'           => $page,
        'has_more'       => $offset + count($reviews) < $count,
    ]);
    exit;
}

// Handle multi-variant order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_to_cart_multi') {
    header('Content-Type: application/json');
    $pid   = (int)$_POST['product_id'];
    $pname = trim($_POST['product_name'] ?? '');
    $variantItems = json_decode($_POST['variant_items'] ?? '[]', true);
    if (!is_array($variantItems) || empty($variantItems)) {
        echo json_encode(['success' => false, 'error' => 'No items selected']);
        exit;
    }
    $productStmt = $conn->prepare("SELECT p.product_name, p.price, p.working_days, p.merchant_id, p.weight_kg, ps.business_name AS merchant_name, ps.latitude AS merchant_latitude, ps.longitude AS merchant_longitude FROM product p INNER JOIN product_category pc ON pc.category_id = p.category_id LEFT JOIN partner_stores ps ON ps.merchant_id = p.merchant_id WHERE p.product_id = ? AND p.is_active = 1 AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') LIMIT 1");
    $productStmt->bind_param('i', $pid);
    $productStmt->execute();
    $product = $productStmt->get_result()->fetch_assoc();
    if (!$product) {
        echo json_encode(['success' => false, 'error' => 'The selected product is no longer available.']);
        exit;
    }
    $pname = $product['product_name'];
    $estimatedFinishDate = calculateEstimatedFinishDate($conn, date('Y-m-d'), (int)($product['working_days'] ?? 3));
    $paymentMode = trim($_POST['payment_mode'] ?? 'Cash on Delivery (COD)');
    $gcashRef    = trim($_POST['gcash_reference'] ?? '');
    $bankTransferReference = trim($_POST['bank_transfer_reference'] ?? '');
    $bankTransferProof = $_FILES['bank_transfer_proof'] ?? null;
    $downPayment = (float)($_POST['down_payment_amount'] ?? 0);
    $orderNotes  = trim($_POST['order_notes'] ?? '');
    $deliveryType = strtolower(trim($_POST['delivery_type'] ?? 'delivery'));
    if ($deliveryType !== 'delivery') {
        echo json_encode(['success' => false, 'error' => 'Delivery by AgriFeeds is the only available fulfilment method.']);
        exit;
    }
    $deliveryMethod = 'Delivery';
    $deliveryBarangay = trim($_POST['delivery_barangay'] ?? '');
    $streetPurok = trim($_POST['street_purok'] ?? '');
    $deliveryLandmark = trim($_POST['delivery_landmark'] ?? '');
    $contactName = trim($_POST['contact_name'] ?? '');
    $contactPhone = preg_replace('/[\s()-]+/', '', trim($_POST['contact_phone'] ?? ''));
    $deliveryDate = trim($_POST['scheduled_date'] ?? '');
    $scheduledSlot = trim($_POST['scheduled_slot'] ?? '');
    $riderNotes = trim($_POST['rider_notes'] ?? '');
    $deliveryLatitude = filter_var($_POST['delivery_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $deliveryLongitude = filter_var($_POST['delivery_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $hasDeliveryCoordinates = $deliveryLatitude !== false && $deliveryLongitude !== false;
    $deliveryAddress = implode(', ', array_filter([$streetPurok, $deliveryBarangay, $deliveryLandmark, $checkoutDeliveryConfig['city_label']]));
    $barangayIsValid = in_array($deliveryBarangay, $checkoutDeliveryConfig['barangays'], true);
    $phoneIsValid = preg_match('/^(?:\\+63|63|0)?9\\d{9}$/', $contactPhone) === 1;
    $dateObject = DateTime::createFromFormat('!Y-m-d', $deliveryDate);
    $scheduleIsValid = $dateObject
        && $dateObject->format('Y-m-d') === $deliveryDate
        && $deliveryDate >= date('Y-m-d')
        && in_array($scheduledSlot, $checkoutDeliveryConfig['delivery_time_slots'], true);
    if (!$barangayIsValid
        || $streetPurok === ''
        || $contactName === ''
        || !$phoneIsValid
        || !$scheduleIsValid
        || (($deliveryLatitude !== false) !== ($deliveryLongitude !== false))
        || ($hasDeliveryCoordinates && ($deliveryLatitude < -90 || $deliveryLatitude > 90 || $deliveryLongitude < -180 || $deliveryLongitude > 180))
        || !$hasDeliveryCoordinates) {
        echo json_encode(['success' => false, 'error' => 'Complete the required address, contact, schedule, and delivery details before placing your order.']);
        exit;
    }
    if (!checkoutLocationIsInServiceArea((float)$deliveryLatitude, (float)$deliveryLongitude, $checkoutDeliveryConfig)) {
        echo json_encode(['success' => false, 'error' => 'The confirmed map pin is outside the configured service area.']);
        exit;
    }
    $hasValidStoreCoordinates = is_numeric($product['merchant_latitude'])
        && is_numeric($product['merchant_longitude'])
        && abs((float)$product['merchant_latitude']) <= 90
        && abs((float)$product['merchant_longitude']) <= 180;
    if ((int)($product['merchant_id'] ?? 0) > 0
        && !$hasValidStoreCoordinates) {
        echo json_encode(['success' => false, 'error' => 'This partner store has no verified delivery coordinates yet. Please contact AgriFeeds.']);
        exit;
    }
    $validPaymentModes = ['GCash', CHECKOUT_BANK_TRANSFER_MODE, CHECKOUT_COD_MODE];
    if (!in_array($paymentMode, $validPaymentModes, true)
        || ($paymentMode === 'GCash' && isManualVerificationPayment($paymentMode) && $downPayment > 0 && $gcashRef === '')) {
        echo json_encode(['success' => false, 'error' => 'Choose a valid payment method and enter the required reference for the selected option.']);
        exit;
    }
    if ($paymentMode === CHECKOUT_BANK_TRANSFER_MODE) {
        $referenceError = validateBankTransferReference($bankTransferReference);
        if ($referenceError !== null) {
            echo json_encode(['success' => false, 'error' => $referenceError]);
            exit;
        }
        if ($bankTransferConfig['bank_name'] === ''
            || $bankTransferConfig['account_name'] === ''
            || $bankTransferConfig['account_number'] === '') {
            echo json_encode(['success' => false, 'error' => 'Bank transfer details are not configured. Please choose another payment method or contact support.']);
            exit;
        }
        $proofMime = null;
        if ($bankTransferProof !== null && (int)($bankTransferProof['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $proofMime = $fileInfo->file((string)$bankTransferProof['tmp_name']) ?: null;
        }
        $proofError = validateBankTransferProof($bankTransferProof, $proofMime);
        if ($proofError !== null) {
            echo json_encode(['success' => false, 'error' => $proofError]);
            exit;
        }
        $referenceCheck = $conn->prepare('SELECT reference_number FROM bank_transfer_payments WHERE reference_number = ? LIMIT 1');
        if (!$referenceCheck) {
            echo json_encode(['success' => false, 'error' => 'Unable to verify the transfer reference. Please try again.']);
            exit;
        }
        $referenceCheck->bind_param('s', $bankTransferReference);
        if (!$referenceCheck->execute()) {
            echo json_encode(['success' => false, 'error' => 'Unable to verify the transfer reference. Please try again.']);
            exit;
        }
        $usedReferences = [];
        $referenceResults = $referenceCheck->get_result();
        while ($referenceRow = $referenceResults->fetch_assoc()) {
            $usedReferences[] = $referenceRow['reference_number'];
        }
        if (!bankTransferReferenceIsUnique($bankTransferReference, $usedReferences)) {
            echo json_encode(['success' => false, 'error' => 'This bank transfer reference has already been used. Enter a different reference.']);
            exit;
        }
    }
    $downPayment = max(0, $downPayment);

    $imagePath = '';

    require_once '../notifications_helper.php';
    $custName = $_SESSION['username'] ?? 'Customer';
    $batchId = bin2hex(random_bytes(8)); // unique batch ID shared across all variant rows
    $firstOrderId = 0;
    $cartTotal = 0.0;
    $cartWeightKg = 0.0;
    $conn->begin_transaction();
    $deliveryStatus = 'pending';
    $driverIdForInsert = 0;
    $stmt = $conn->prepare("INSERT INTO customer_orders (customer_id, product_id, variant_id, merchant_id, delivery_method, delivery_fee, delivery_address, delivery_latitude, delivery_longitude, delivery_status, driver_id, payment_status, product_name, variant_name, size, quantity, price, image, payment_mode, gcash_reference, down_payment_amount, order_notes, estimated_finish_date, status, batch_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NULLIF(?,0), NULLIF(?,0), ?, NULLIF(?,0), 'pending', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Order Placed', ?, NOW(), NOW())");
    foreach ($variantItems as $itemIndex => $item) {
        $variantId   = isset($item['variant_id']) && $item['variant_id'] !== null ? (int)$item['variant_id'] : null;
        $variantName = trim($item['variant_name'] ?? '');
        $size        = trim($item['size'] ?? '');
        $qty         = max(1, (int)($item['qty'] ?? 1));
        $price       = (float)($product['price'] ?? 0);
        $itemWeightKg = (float)($product['weight_kg'] ?? 0);
        if ($variantId !== null && $variantId > 0) {
            $variantPriceStmt = $conn->prepare('SELECT price, weight_kg, size, quantity FROM product_variants WHERE variant_id = ? AND product_id = ? AND is_active = 1 LIMIT 1');
            $variantPriceStmt->bind_param('ii', $variantId, $pid);
            $variantPriceStmt->execute();
            $priceRow = $variantPriceStmt->get_result()->fetch_assoc();
            if (!$priceRow) {
                $conn->rollback();
                echo json_encode(['success' => false, 'error' => 'One selected variant is no longer available.']);
                exit;
            }
            $price = (float)$priceRow['price'];
            $itemWeightKg = (float)($priceRow['weight_kg'] ?? 0);
            if ($itemWeightKg <= 0) {
                $itemWeightKg = checkoutWeightFromLabel((string)($priceRow['size'] ?? $size));
            }
        }
        if ($itemWeightKg <= 0) {
            $itemWeightKg = checkoutWeightFromLabel($size);
        }
        if ($itemWeightKg <= 0) {
            $itemWeightKg = (float)$checkoutDeliveryConfig['default_item_weight_kg'];
        }
        if ($qty < 1 || $qty > 1000) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Invalid item quantity.']);
            exit;
        }
        $cartTotal += max(0, $price) * $qty;
        $cartWeightKg += $itemWeightKg * $qty;
        if (!reserveInventory($conn, $pid, $variantId, $qty)) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Not enough stock available for one or more selected items.']);
            exit;
        }
        $itemPayment = $itemIndex === 0 ? $downPayment : 0;
        $merchantId = (int)($product['merchant_id'] ?? 0);
        $itemDeliveryFee = 0.00;
        $stmt->bind_param('iiiisdsddsisssidsssdsss', $customerId, $pid, $variantId, $merchantId, $deliveryMethod, $itemDeliveryFee, $deliveryAddress, $deliveryLatitude, $deliveryLongitude, $deliveryStatus, $driverIdForInsert, $pname, $variantName, $size, $qty, $price, $imagePath, $paymentMode, $gcashRef, $itemPayment, $orderNotes, $estimatedFinishDate, $batchId);
        if (!$stmt->execute()) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to save the order. Please try again.']);
            exit;
        }
        if ($itemIndex === 0) $firstOrderId = (int)$stmt->insert_id;
    }
    $merchantId = (int)($product['merchant_id'] ?? 0);
    $storeLatitude = $merchantId > 0
        ? (float)$product['merchant_latitude']
        : (float)$checkoutDeliveryConfig['default_store_location']['latitude'];
    $storeLongitude = $merchantId > 0
        ? (float)$product['merchant_longitude']
        : (float)$checkoutDeliveryConfig['default_store_location']['longitude'];
    $distanceKm = calculateHaversineDistanceKm($storeLatitude, $storeLongitude, (float)$deliveryLatitude, (float)$deliveryLongitude);
    $deliveryPricing = calculateConfiguredDeliveryPricing(
        $cartTotal,
        $distanceKm,
        $cartWeightKg,
        $checkoutDeliveryConfig
    );
    $deliveryFee = $deliveryPricing['delivery_fee'];
    $deliveryPricingConfig = $checkoutPricingConfig;
    $deliveryPricingConfig['delivery_fee'] = $deliveryFee;
    $checkoutPricing = calculateCheckoutPricing($cartTotal, 'Delivery', $deliveryPricingConfig);
    $storedLatitude = $hasDeliveryCoordinates ? (float)$deliveryLatitude : 0.00;
    $storedLongitude = $hasDeliveryCoordinates ? (float)$deliveryLongitude : 0.00;
    $deliveryDetailsUpdate = $conn->prepare("
        UPDATE customer_orders
        SET delivery_fee = IF(id = ?, ?, 0),
            delivery_discount = IF(id = ?, ?, 0),
            delivery_type = ?,
            delivery_address = ?,
            delivery_barangay = ?,
            street_purok = ?,
            delivery_landmark = ?,
            contact_name = ?,
            contact_phone = ?,
            delivery_latitude = NULLIF(?, 0),
            delivery_longitude = NULLIF(?, 0),
            distance_km = IF(id = ?, ?, NULL),
            weight_kg = IF(id = ?, ?, 0),
            store_id = NULLIF(?, 0),
            scheduled_date = ?,
            scheduled_slot = ?,
            rider_notes = ?
        WHERE batch_id = ? AND customer_id = ?
    ");
    if (!$deliveryDetailsUpdate) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => 'Unable to save delivery details. Please try again.']);
        exit;
    }
    $deliveryDiscount = $deliveryPricing['delivery_discount'];
    $deliveryDetailsUpdate->bind_param(
        'ididsssssssddididissssi',
        $firstOrderId,
        $deliveryFee,
        $firstOrderId,
        $deliveryDiscount,
        $deliveryType,
        $deliveryAddress,
        $deliveryBarangay,
        $streetPurok,
        $deliveryLandmark,
        $contactName,
        $contactPhone,
        $storedLatitude,
        $storedLongitude,
        $firstOrderId,
        $distanceKm,
        $firstOrderId,
        $cartWeightKg,
        $merchantId,
        $deliveryDate,
        $scheduledSlot,
        $riderNotes,
        $batchId,
        $customerId
    );
    if (!$deliveryDetailsUpdate->execute()) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => 'Unable to save delivery details. Please try again.']);
        exit;
    }
    $paymentError = validateCheckoutPayment($paymentMode, $downPayment, $checkoutPricing);
    if ($paymentError !== null) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => $paymentError]);
        exit;
    }
    if ($paymentMode === CHECKOUT_BANK_TRANSFER_MODE) {
        $bankProofPath = null;
        if ($bankTransferProof !== null && (int)($bankTransferProof['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadError = '';
            $bankProofPath = storeBankTransferProof($bankTransferProof, $uploadError);
            if ($bankProofPath === null) {
                $conn->rollback();
                echo json_encode(['success' => false, 'error' => $uploadError]);
                exit;
            }
        }
        $bankPaymentStmt = $conn->prepare("
            INSERT INTO bank_transfer_payments
                (order_id, batch_id, customer_id, amount, reference_number, proof_path, deadline_at)
            VALUES (?, ?, ?, ?, ?, ?, TIMESTAMPADD(HOUR, ?, NOW()))
        ");
        if (!$bankPaymentStmt) {
            if ($bankProofPath !== null) {
                $proofAbsolutePath = __DIR__ . '/../' . $bankProofPath;
                if (is_file($proofAbsolutePath) && !unlink($proofAbsolutePath)) {
                    error_log('Unable to remove an unassociated bank transfer proof after a database error.');
                }
            }
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to save bank transfer details. Please try again.']);
            exit;
        }
        $bankPaymentStmt->bind_param(
            'isidssi',
            $firstOrderId,
            $batchId,
            $customerId,
            $downPayment,
            $bankTransferReference,
            $bankProofPath,
            $bankTransferConfig['deadline_hours']
        );
        if (!$bankPaymentStmt->execute()) {
            $duplicateReference = $bankPaymentStmt->errno === 1062;
            if ($bankProofPath !== null) {
                $proofAbsolutePath = __DIR__ . '/../' . $bankProofPath;
                if (is_file($proofAbsolutePath) && !unlink($proofAbsolutePath)) {
                    error_log('Unable to remove an unassociated bank transfer proof after a database error.');
                }
            }
            $conn->rollback();
            echo json_encode([
                'success' => false,
                'error' => $duplicateReference
                    ? 'This bank transfer reference has already been used. Enter a different reference.'
                    : 'Unable to save bank transfer details. Please try again.',
            ]);
            exit;
        }
        $awaitingStatus = 'Awaiting payment verification';
        $awaitingStmt = $conn->prepare('UPDATE customer_orders SET status = ? WHERE batch_id = ? AND customer_id = ?');
        if (!$awaitingStmt) {
            if ($bankProofPath !== null) {
                $proofAbsolutePath = __DIR__ . '/../' . $bankProofPath;
                if (is_file($proofAbsolutePath) && !unlink($proofAbsolutePath)) {
                    error_log('Unable to remove an unassociated bank transfer proof after a database error.');
                }
            }
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to set the bank transfer verification status. Please try again.']);
            exit;
        }
        $awaitingStmt->bind_param('ssi', $awaitingStatus, $batchId, $customerId);
        if (!$awaitingStmt->execute()) {
            if ($bankProofPath !== null) {
                $proofAbsolutePath = __DIR__ . '/../' . $bankProofPath;
                if (is_file($proofAbsolutePath) && !unlink($proofAbsolutePath)) {
                    error_log('Unable to remove an unassociated bank transfer proof after a database error.');
                }
            }
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to set the bank transfer verification status. Please try again.']);
            exit;
        }
    } elseif ($downPayment > 0) {
        $paymentStmt = $conn->prepare("INSERT INTO order_payments (order_id, customer_id, payment_method, amount, reference_number, status) VALUES (?, ?, ?, ?, ?, 'pending')");
        $recordPaymentMode = isCashOnDeliverySplitPayment($paymentMode) ? 'GCash' : $paymentMode;
        $paymentStmt->bind_param('iisds', $firstOrderId, $customerId, $recordPaymentMode, $downPayment, $gcashRef);
        if (!$paymentStmt->execute()) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to record the payment for verification. Please try again.']);
            exit;
        }
    }
    $committed = $conn->commit();
    if (!$committed && $paymentMode === CHECKOUT_BANK_TRANSFER_MODE) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => 'Unable to confirm the bank transfer order. Please try again.']);
        exit;
    }

    $totalItems = count($variantItems);
    createNotification($conn, 'admin', 0, 'order', 'New Order', $custName . ' placed a bulk order for ' . $pname . ' (' . $totalItems . ' items)', 'orders.php');
    notifyAdminsOfNewOrder($conn, $custName . ' placed a bulk order for ' . $pname . ' (' . $totalItems . ' items).');

    $customerOrderNotificationTitle = $paymentMode === CHECKOUT_BANK_TRANSFER_MODE
        ? 'Awaiting payment verification'
        : 'Order Placed';
    $customerOrderNotificationMessage = $paymentMode === CHECKOUT_BANK_TRANSFER_MODE
        ? 'Your order for ' . $pname . ' is awaiting bank transfer verification. Pay within ' . $bankTransferConfig['deadline_hours'] . ' hours; the exact deadline is shown in My Orders.'
        : 'Your order for ' . $pname . ' has been placed successfully.';
    createNotification($conn, 'customer', $customerId, 'order', $customerOrderNotificationTitle, $customerOrderNotificationMessage, 'customer_orders.php');

    // Send SMS confirmation if configured
    require_once '../classes/HttpSmsGateway.php';
    $smsGateway = new HttpSmsGateway($conn);
    $smsConf = $smsGateway->getConfiguration();
    if (!empty($smsConf['gateway_type'])) {
        $cust = $conn->query("SELECT phone FROM customer WHERE customer_id = " . (int)$customerId)->fetch_assoc();
        if ($cust && !empty($cust['phone'])) {
            $smsMsg = $paymentMode === CHECKOUT_BANK_TRANSFER_MODE
                ? "Hi {$custName}! We received your order for {$pname}. It is awaiting bank transfer verification."
                : "Hi {$custName}! We received your order for {$pname}. Thank you for choosing AgriFeeds Digital! 🧡";
            $smsGateway->sendSMS($cust['phone'], $smsMsg);
        }
    }

    echo json_encode(['success' => true]);
    exit;
}

// Handle add to cart with variant info (legacy single-variant)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_to_cart') {
    header('Content-Type: application/json');
    $pid = (int)$_POST['product_id'];
    $pname = $_POST['product_name'];
    $variantId = isset($_POST['variant_id']) ? (int)$_POST['variant_id'] : null;
    $variantName = trim($_POST['variant_name'] ?? '');
    $size = trim($_POST['size'] ?? '');
    $qty = (int)$_POST['quantity'];
    $price = (float)$_POST['price'];
    $paymentMode    = trim($_POST['payment_mode'] ?? 'Cash on Delivery (COD)');
    $gcashRef       = trim($_POST['gcash_reference'] ?? '');
    $downPayment    = (float)($_POST['down_payment_amount'] ?? 0);
    $orderNotes     = trim($_POST['order_notes'] ?? '');
    $deliveryAddress = trim($_POST['delivery_address'] ?? '');
    $deliveryLatitude = filter_var($_POST['delivery_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $deliveryLongitude = filter_var($_POST['delivery_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $hasDeliveryCoordinates = $deliveryLatitude !== false && $deliveryLongitude !== false;
    if ($deliveryAddress === ''
        || (($deliveryLatitude !== false) !== ($deliveryLongitude !== false))
        || ($hasDeliveryCoordinates && ($deliveryLatitude < -90 || $deliveryLatitude > 90 || $deliveryLongitude < -180 || $deliveryLongitude > 180))) {
        echo json_encode(['success' => false, 'error' => 'Enter your registered delivery address and provide valid GPS coordinates if available.']);
        exit;
    }
    $validPaymentModes = ['GCash', CHECKOUT_BANK_TRANSFER_MODE, CHECKOUT_COD_MODE];
    if (!in_array($paymentMode, $validPaymentModes, true)
        || (isManualVerificationPayment($paymentMode) && $downPayment > 0 && $gcashRef === '')) {
        echo json_encode(['success' => false, 'error' => 'Choose a valid payment method and enter the required reference for the selected option.']);
        exit;
    }

    $productStmt = $conn->prepare("SELECT p.product_name, p.price, p.working_days, p.merchant_id FROM product p INNER JOIN product_category pc ON pc.category_id = p.category_id WHERE p.product_id = ? AND p.is_active = 1 AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') LIMIT 1");
    $productStmt->bind_param('i', $pid);
    $productStmt->execute();
    $product = $productStmt->get_result()->fetch_assoc();
    if (!$product) {
        echo json_encode(['success' => false, 'error' => 'The selected product is no longer available.']);
        exit;
    }
    $pname = $product['product_name'];
    $price = (float)$product['price'];
    if ($variantId !== null && $variantId > 0) {
        $variantStmt = $conn->prepare('SELECT variant_name, size, price FROM product_variants WHERE variant_id=? AND product_id=? AND is_active=1 LIMIT 1');
        $variantStmt->bind_param('ii', $variantId, $pid);
        $variantStmt->execute();
        $variant = $variantStmt->get_result()->fetch_assoc();
        if (!$variant) {
            echo json_encode(['success' => false, 'error' => 'The selected variant is no longer available.']);
            exit;
        }
        $variantName = $variant['variant_name'];
        $size = $variant['size'] ?? '';
        $price = (float)$variant['price'];
    }
    if ($qty < 1 || $qty > 1000) {
        echo json_encode(['success' => false, 'error' => 'Invalid quantity.']);
        exit;
    }
    $gpsPricing = $hasDeliveryCoordinates
        ? calculateGpsDeliveryPricing($price * $qty, (float)$deliveryLatitude, (float)$deliveryLongitude)
        : ['delivery_fee' => 0.00];
    $deliveryPricingConfig = $checkoutPricingConfig;
    $deliveryPricingConfig['delivery_fee'] = $gpsPricing['delivery_fee'];
    $checkoutPricing = calculateCheckoutPricing($price * $qty, $deliveryMethod, $deliveryPricingConfig);
    $paymentError = validateCheckoutPayment($paymentMode, $downPayment, $checkoutPricing);
    if ($paymentError !== null) {
        echo json_encode(['success' => false, 'error' => $paymentError]);
        exit;
    }
    $estimatedFinishDate = calculateEstimatedFinishDate($conn, date('Y-m-d'), (int)($product['working_days'] ?? 3));
    
    // Keep the legacy order image column empty for schema compatibility.
    $imagePath = '';

    $conn->begin_transaction();
    $deliveryStatus = 'pending';
    $driverIdForInsert = 0;
    if (!reserveInventory($conn, $pid, $variantId, $qty)) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => 'Not enough stock available for this item.']);
        exit;
    }
    
    $merchantId = (int)($product['merchant_id'] ?? 0);
    $deliveryFee = $checkoutPricing['delivery_fee'];
    $stmt = $conn->prepare("INSERT INTO customer_orders (customer_id, product_id, variant_id, merchant_id, delivery_method, delivery_fee, delivery_address, delivery_latitude, delivery_longitude, delivery_status, driver_id, payment_status, product_name, variant_name, size, quantity, price, image, payment_mode, gcash_reference, down_payment_amount, order_notes, estimated_finish_date, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NULLIF(?,0), NULLIF(?,0), ?, NULLIF(?,0), 'pending', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Order Placed', NOW(), NOW())");
    $stmt->bind_param('iiiisdsddsisssidsssdss', $customerId, $pid, $variantId, $merchantId, $deliveryMethod, $deliveryFee, $deliveryAddress, $deliveryLatitude, $deliveryLongitude, $deliveryStatus, $driverIdForInsert, $pname, $variantName, $size, $qty, $price, $imagePath, $paymentMode, $gcashRef, $downPayment, $orderNotes, $estimatedFinishDate);
    if (!$stmt->execute()) {
        $conn->rollback();
        echo json_encode(['success' => false, 'error' => 'Unable to save the order. Please try again.']);
        exit;
    }
    $orderId = (int)$stmt->insert_id;
    if ($downPayment > 0) {
        $paymentStmt = $conn->prepare("INSERT INTO order_payments (order_id, customer_id, payment_method, amount, reference_number, status) VALUES (?, ?, ?, ?, ?, 'pending')");
        $recordPaymentMode = isCashOnDeliverySplitPayment($paymentMode) ? 'GCash' : $paymentMode;
        $paymentStmt->bind_param('iisds', $orderId, $customerId, $recordPaymentMode, $downPayment, $gcashRef);
        if (!$paymentStmt->execute()) {
            $conn->rollback();
            echo json_encode(['success' => false, 'error' => 'Unable to record the payment for verification. Please try again.']);
            exit;
        }
    }
    $conn->commit();

    // Notify admin of new order
    require_once '../notifications_helper.php';
    $custName = $_SESSION['username'] ?? 'Customer';
    $varLabel = $variantName ? " ($variantName)" : '';
    createNotification($conn, 'admin', 0, 'order', 'New Order', $custName . ' ordered ' . $pname . $varLabel . ' x' . $qty, 'orders.php');
    notifyAdminsOfNewOrder($conn, $custName . ' ordered ' . $pname . $varLabel . ' x' . $qty . '.');
    createNotification($conn, 'customer', $customerId, 'order', 'Order Placed', 'Your order for ' . $pname . ' has been placed successfully.', 'customer_orders.php');
    
    // Send SMS confirmation if configured
    require_once '../classes/HttpSmsGateway.php';
    $smsGateway = new HttpSmsGateway($conn);
    $smsConf = $smsGateway->getConfiguration();
    if (!empty($smsConf['gateway_type'])) {
        $cust = $conn->query("SELECT phone FROM customer WHERE customer_id = " . (int)$customerId)->fetch_assoc();
        if ($cust && !empty($cust['phone'])) {
            $smsMsg = "Hi {$custName}! We received your order for {$pname}. Thank you for choosing AgriFeeds Digital! 🧡";
            $smsGateway->sendSMS($cust['phone'], $smsMsg);
        }
    }

    echo json_encode(['success' => true]);
    exit;
}

// Fetch products with variant counts
$products = [];
$productsRes = $conn->query("SELECT p.*, pc.category_name, ps.business_name AS merchant_name, ps.latitude AS merchant_latitude, ps.longitude AS merchant_longitude, (SELECT CASE WHEN COUNT(NULLIF(pv.image, '')) > 0 THEN COUNT(DISTINCT NULLIF(pv.image, '')) ELSE COUNT(*) END FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1) as variant_count, (SELECT COUNT(*) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS review_count, (SELECT AVG(rating) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS average_rating FROM product p INNER JOIN product_category pc ON pc.category_id = p.category_id LEFT JOIN partner_stores ps ON ps.merchant_id=p.merchant_id WHERE p.is_active = 1 AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') AND (p.merchant_id IS NULL OR ps.status='active') ORDER BY p.product_id DESC");
while ($r = $productsRes->fetch_assoc()) $products[] = $r;
$dashboardProductPreviewLimit = 4;
$dashboardProducts = array_slice($products, 0, $dashboardProductPreviewLimit);

// Products this customer has ordered before, newest order first.
$favoriteProducts = [];
$favoriteRes = $conn->query("SELECT p.*, pc.category_name, ps.business_name AS merchant_name,
        ps.latitude AS merchant_latitude, ps.longitude AS merchant_longitude,
        (SELECT CASE WHEN COUNT(NULLIF(pv.image, '')) > 0 THEN COUNT(DISTINCT NULLIF(pv.image, '')) ELSE COUNT(*) END
         FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1) AS variant_count,
        (SELECT COUNT(*) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS review_count,
        (SELECT AVG(rating) FROM product_reviews pr WHERE pr.product_id=p.product_id AND pr.status='published') AS average_rating
        FROM product p
        INNER JOIN product_category pc ON pc.category_id = p.category_id
        LEFT JOIN partner_stores ps ON ps.merchant_id=p.merchant_id
        WHERE p.is_active = 1 AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') AND (p.merchant_id IS NULL OR ps.status='active')
            AND EXISTS (SELECT 1 FROM customer_orders co WHERE co.product_id = p.product_id AND co.customer_id = " . (int)$customerId . " AND co.status <> 'Cancelled')
        ORDER BY (SELECT MAX(co2.created_at) FROM customer_orders co2 WHERE co2.product_id = p.product_id AND co2.customer_id = " . (int)$customerId . " AND co2.status <> 'Cancelled') DESC
        LIMIT 4");
if ($favoriteRes) {
        while ($r = $favoriteRes->fetch_assoc()) $favoriteProducts[] = $r;
}
$favoriteProductIds = array_map('intval', array_column($favoriteProducts, 'product_id'));

// Fetch categories with product counts
$categories = [];
$catRes = $conn->query("SELECT pc.*, (SELECT COUNT(*) FROM product p WHERE p.category_id = pc.category_id AND p.is_active = 1) as product_count FROM product_category pc WHERE pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') ORDER BY pc.category_id ASC");
if ($catRes) { while ($r = $catRes->fetch_assoc()) $categories[] = $r; }

$promoImageFiles = ['../img/agrifeeds-marketplace.png', '../img/agrifeeds-delivery-tracker.png'];

$promoSlides = [
    [
        'tag' => 'Commercial feeds',
        'title' => 'Feed for poultry and swine',
        'subtitle' => 'Browse bulk sack feeds and confirm formulation, supplier, stock, and price before ordering.',
        'image' => $promoImageFiles[0],
    ],
    [
        'tag' => 'Farm delivery',
        'title' => 'Feed supply from local merchants',
        'subtitle' => 'Coordinate pickup or delivery with a registered supplier and follow your order status.',
        'image' => $promoImageFiles[1] ?? $promoImageFiles[0],
    ],
    [
        'tag' => 'Farm essentials',
        'title' => 'Feeds, supplements, and farm supplies',
        'subtitle' => 'Find feed premixes, vitamins, veterinary products, feeders, drinkers, and more.',
        'image' => $promoImageFiles[2] ?? $promoImageFiles[0],
    ],
];

$topSellerRes = $conn->query("SELECT p.product_id, p.product_name, p.img, SUM(co.quantity) AS units_sold, COUNT(DISTINCT co.customer_id) AS customer_count
    FROM customer_orders co
    INNER JOIN product p ON co.product_id = CAST(p.product_id AS CHAR)
    INNER JOIN product_category pc ON pc.category_id = p.category_id
    LEFT JOIN partner_stores ps ON ps.merchant_id = p.merchant_id
    WHERE co.status NOT IN ('In Cart', 'Cancelled')
        AND p.is_active = 1
        AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products')
        AND (p.merchant_id IS NULL OR ps.status = 'active')
    GROUP BY p.product_id, p.product_name, p.img
    ORDER BY units_sold DESC, customer_count DESC, p.product_name ASC
    LIMIT 3");
if (!$topSellerRes) {
    throw new RuntimeException('Unable to load best-selling products: ' . $conn->error);
}

$topSellerSlides = [];
while ($topSeller = $topSellerRes->fetch_assoc()) {
    $sellerImage = trim((string)($topSeller['img'] ?? ''));
    if (strpos($sellerImage, '../') === 0) {
        $sellerImage = substr($sellerImage, 3);
    }
    $unitsSold = (int)$topSeller['units_sold'];
    $customerCount = (int)$topSeller['customer_count'];
    $topSellerSlides[] = [
        'tag' => number_format($unitsSold) . ' units bought by ' . number_format($customerCount) . ' customer' . ($customerCount === 1 ? '' : 's'),
        'title' => $topSeller['product_name'],
        'subtitle' => 'One of the most purchased products by Agrifeeds customers, based on all-time orders.',
        'image' => $sellerImage !== '' ? '../' . $sellerImage : $promoImageFiles[0],
        'product_image' => $sellerImage !== '',
        'best_seller' => true,
    ];
}
if (!empty($topSellerSlides)) {
    $promoSlides = $topSellerSlides;
}

// Category emoji + color mapping
$catEmojis = [
    'Commercial Feeds' => ['🌾', '#EFF7E9'],
    'Retail Feeds' => ['🌽', '#FFF7E5'],
    'Veterinary' => ['💊', '#EEF5FF'],
    'Other Agricultural Products' => ['🌱', '#F1F5F0'],
];
function getCatStyle($name, $map) {
    foreach ($map as $key => $val) {
        if (stripos($name, $key) !== false) return $val;
    }
    return ['📦', '#F9F9F9'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - AgriFeeds Digital</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/customer.css?v=<?= time() ?>">
    <link rel="stylesheet" href="../js/leaflet/leaflet.css">
    <?php if ($isEmbeddedShopCheckout): ?>
    <style>
        html, body { background: transparent !important; margin: 0 !important; overflow: hidden !important; }
        body.shop-checkout-embed > :not(#checkoutModal) { display: none !important; }
        body.shop-checkout-embed #checkoutModal { z-index: 1; }
    </style>
    <?php endif; ?>
</head>
<body class="<?= $isEmbeddedShopCheckout ? 'shop-checkout-embed' : '' ?>">

<?php include 'sidebar.php'; ?>

<div class="main-content">

<!-- ══════ HERO ══════ -->
<section class="hero">
    <div class="hero-main">
        <?php foreach ($promoSlides as $slideIndex => $slide): ?>
            <div class="promo-copy <?= $slideIndex === 0 ? 'active' : '' ?>" data-promo-copy="<?= (int)$slideIndex ?>">
                <div class="hero-eyebrow"><?= htmlspecialchars($slide['tag'], ENT_QUOTES) ?></div>
                <h1 class="hero-h1"><?= htmlspecialchars($slide['title'], ENT_QUOTES) ?></h1>
                <p class="hero-sub"><?= htmlspecialchars($slide['subtitle'], ENT_QUOTES) ?></p>
                <div class="hero-btns" style="margin-top: 16px;">
                    <a class="btn-white" href="customer_shop.php">Shop now</a>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="promo-dots" aria-label="Featured slides">
            <?php foreach ($promoSlides as $slideIndex => $slide): ?>
                <button type="button" class="promo-dot <?= $slideIndex === 0 ? 'active' : '' ?>" data-promo-dot="<?= (int)$slideIndex ?>" aria-label="View slide <?= (int)($slideIndex + 1) ?>"></button>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="hero-img-side">
        <div class="promo-slider" aria-live="polite">
            <?php foreach ($promoSlides as $slideIndex => $slide): ?>
                <div class="promo-visual <?= $slideIndex === 0 ? 'active' : '' ?> <?= !empty($slide['product_image']) ? 'product-promo' : '' ?>" data-promo-visual="<?= (int)$slideIndex ?>" <?= empty($slide['product_image']) ? 'style="background-image:url(\'' . htmlspecialchars($slide['image'], ENT_QUOTES) . '\');"' : '' ?>>
                    <?php if (!empty($slide['product_image'])): ?>
                        <img class="promo-product-image" src="<?= htmlspecialchars($slide['image'], ENT_QUOTES) ?>" alt="<?= htmlspecialchars($slide['title'], ENT_QUOTES) ?>">
                    <?php endif; ?>
                    <div class="promo-visual-badge"><?= !empty($slide['best_seller']) ? 'Best seller' : 'New arrivals' ?></div>
                    <div class="promo-visual-caption">
                        <strong><?= htmlspecialchars($slide['title'], ENT_QUOTES) ?></strong>
                        <span><?= htmlspecialchars($slide['tag'], ENT_QUOTES) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>



<!-- ══════ FEATURED PRODUCTS ══════ -->
<div class="section" id="productsSection" style="padding: 10px 40px 60px;">

    <div class="shop-toolbar">
        <div>
            <span class="shop-toolbar-kicker">Browse the collection</span>
            <h2 class="shop-toolbar-title">Find something worth making</h2>
        </div>
        <div class="shop-category-rail" role="list" aria-label="Product categories">
            <button type="button" class="shop-category-pill active" onclick="filterCategory('all', this)">All products</button>
            <?php foreach ($categories as $category): ?>
                <?php if ((int)$category['product_count'] > 0): ?>
                    <button type="button" class="shop-category-pill" onclick="filterCategory(<?= htmlspecialchars(json_encode($category['category_name']), ENT_QUOTES) ?>, this)">
                        <?= htmlspecialchars($category['category_name']) ?>
                        <span><?= (int)$category['product_count'] ?></span>
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (!empty($favoriteProducts)): ?>
        <section class="favorites-section" aria-labelledby="favoritesTitle">
            <div class="favorites-heading">
                <div>
                    <span class="shop-toolbar-kicker">Made for you</span>
                    <h2 class="shop-toolbar-title" id="favoritesTitle">Your Favorites</h2>
                </div>
                <span class="favorites-note">Based on your recent orders</span>
            </div>
            <div class="products-grid favorites-grid">
                <?php foreach ($favoriteProducts as $p):
                    $_favoriteImg = $p['img'] ?? '';
                    if (strpos($_favoriteImg, '../') === 0) $_favoriteImg = substr($_favoriteImg, 3);
                    $_favoriteName = str_replace(["\r\n", "\r", "\n"], ' ', htmlspecialchars($p['product_name'], ENT_QUOTES));
                    $_favoriteDesc = str_replace(["\r\n", "\r", "\n"], ' ', htmlspecialchars($p['description'] ?? '', ENT_QUOTES));
                    $_favoriteCategory = htmlspecialchars($p['category_name'] ?? '', ENT_QUOTES);
                    $favoriteCatStyle = getCatStyle($p['category_name'] ?? '', $catEmojis);
                ?>
                    <div class="product-card" onclick="openAlbum(<?= $p['product_id'] ?>, '<?= $_favoriteName ?>', '<?= $_favoriteDesc ?>', <?= $p['variant_count'] ?>, '<?= $_favoriteCategory ?>', <?= (float)($p['price'] ?? 0) ?>, '<?= htmlspecialchars($_favoriteImg, ENT_QUOTES) ?>', <?= max(0, (int)($p['quantity'] ?? 0)) ?>)">
                        <div class="product-img" style="background:<?= $favoriteCatStyle[1] ?>;">
                            <?php if (!empty($_favoriteImg)): ?>
                                <img src="../<?= htmlspecialchars($_favoriteImg) ?>" alt="<?= htmlspecialchars($p['product_name']) ?>">
                            <?php else: ?>
                                <span style="font-size:64px;"><?= $favoriteCatStyle[0] ?></span>
                            <?php endif; ?>
                            <span class="product-variant-badge">Favorite</span>
                        </div>
                        <div class="product-info">
                            <span class="product-category-tag" style="display:none;"><?= $_favoriteCategory ?></span>
                            <p class="product-service-type" style="display:none;"><?= htmlspecialchars($p['description'] ?? '') ?></p>
                            <h3><?= htmlspecialchars($p['product_name']) ?></h3>
                            <div class="product-lead-time"><?= htmlspecialchars(trim($p['unit'] ?? '') ?: 'unit') ?></div>
                            <?php if ((int)($p['review_count'] ?? 0) > 0): ?><div class="product-lead-time">★ <?= number_format((float)$p['average_rating'], 1) ?> · <?= (int)$p['review_count'] ?> published reviews</div><?php endif; ?>
                            <?php if (!empty($p['price']) && $p['price'] > 0): ?>
                                <div class="product-price-tag">₱<?= number_format((float)$p['price'], 2) ?> PHP</div>
                            <?php else: ?>
                                <div class="product-price-tag">Inquire for price</div>
                            <?php endif; ?>
                            <div class="product-lead-time"><?= (int)($p['quantity'] ?? 0) > 0 ? 'Available stock: ' . (int)$p['quantity'] : 'Check availability with the seller' ?></div>
                            <div class="product-actions">
                                <button class="btn-add-cart" <?= (int)($p['quantity'] ?? 0) < 1 ? 'disabled title="Check availability with the seller"' : '' ?> onclick="event.stopPropagation(); openAlbum(<?= $p['product_id'] ?>, '<?= $_favoriteName ?>', '<?= $_favoriteDesc ?>', <?= $p['variant_count'] ?>, '<?= $_favoriteCategory ?>', <?= (float)($p['price'] ?? 0) ?>, '<?= htmlspecialchars($_favoriteImg, ENT_QUOTES) ?>', <?= max(0, (int)($p['quantity'] ?? 0)) ?>)">Order again</button>
                                <a href="customer_messages.php?inquire=<?= urlencode($p['product_name']) ?>" class="btn-inquire" onclick="event.stopPropagation();">Inquire</a>
                                <button class="btn-heart is-favorite" aria-label="Favorite product" onclick="event.stopPropagation();">♥</button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if (empty($dashboardProducts)): ?>
        <div class="empty-state" id="productsPreviewEmpty">
            <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="2" width="20" height="20" rx="2"/><path d="M12 8v8m-4-4h8"/></svg>
            <h3>No feed products available yet</h3>
            <p>Check back soon for feed, veterinary, and farm supply listings.</p>
        </div>
    <?php else: ?>
        <div class="products-grid" id="productsPreviewGrid">
            <?php foreach ($dashboardProducts as $p):
                $_pImg = $p['img'] ?? '';
                if (strpos($_pImg, '../') === 0) $_pImg = substr($_pImg, 3);
                $_jsName = str_replace(["\r\n","\r","\n"], ' ', htmlspecialchars($p['product_name'], ENT_QUOTES));
                $_jsDesc = str_replace(["\r\n","\r","\n"], ' ', htmlspecialchars($p['description'] ?? '', ENT_QUOTES));
                $_jsCategory = htmlspecialchars($p['category_name'] ?? '', ENT_QUOTES);
                $_catLabel = htmlspecialchars($p['category_name'] ?? '');
                $_price = !empty($p['price']) ? '₱' . number_format((float)$p['price'], 2) : '';
                $catStyle = getCatStyle($p['category_name'] ?? '', $catEmojis);
            ?>
            <div class="product-card" onclick="openAlbum(<?= $p['product_id'] ?>, '<?= $_jsName ?>', '<?= $_jsDesc ?>', <?= $p['variant_count'] ?>, '<?= $_jsCategory ?>', <?= (float)($p['price'] ?? 0) ?>, '<?= htmlspecialchars($_pImg, ENT_QUOTES) ?>', <?= max(0, (int)($p['quantity'] ?? 0)) ?>)">
                <div class="product-img" style="background:<?= $catStyle[1] ?>;">
                    <?php if (!empty($_pImg)): ?>
                        <img src="../<?= htmlspecialchars($_pImg) ?>" alt="<?= htmlspecialchars($p['product_name']) ?>">
                    <?php else: ?>
                        <span style="font-size:64px;"><?= $catStyle[0] ?></span>
                    <?php endif; ?>
                    <?php if ($p['variant_count'] > 0): ?>
                        <span class="product-variant-badge"><?= $p['variant_count'] ?> variant<?= $p['variant_count'] > 1 ? 's' : '' ?></span>
                    <?php endif; ?>
                </div>
                <div class="product-info">
                    <span class="product-category-tag" style="display:none;"><?= $_catLabel ?></span>
                    <p class="product-service-type" style="display:none;"><?= htmlspecialchars($p['description'] ?? '') ?></p>
                    <h3><?= htmlspecialchars($p['product_name']) ?></h3>
                    <div class="product-lead-time"><?= htmlspecialchars(trim($p['unit'] ?? '') ?: 'unit') ?></div>
                    <?php if ((int)($p['review_count'] ?? 0) > 0): ?><div class="product-lead-time">★ <?= number_format((float)$p['average_rating'], 1) ?> · <?= (int)$p['review_count'] ?> published reviews</div><?php endif; ?>
                    <?php if (!empty($p['price']) && $p['price'] > 0): ?>
                        <div class="product-price-tag">₱<?= number_format((float)$p['price'], 2) ?> PHP</div>
                    <?php else: ?>
                        <div class="product-price-tag">Inquire for price</div>
                    <?php endif; ?>
                    <div class="product-lead-time"><?= (int)($p['quantity'] ?? 0) > 0 ? 'Available stock: ' . (int)$p['quantity'] : 'Check availability with the seller' ?></div>
                    <div class="product-actions">
                        <button class="btn-add-cart" <?= (int)($p['quantity'] ?? 0) < 1 ? 'disabled title="Check availability with the seller"' : '' ?> onclick="event.stopPropagation(); openAlbum(<?= $p['product_id'] ?>, '<?= $_jsName ?>', '<?= $_jsDesc ?>', <?= $p['variant_count'] ?>, '<?= $_jsCategory ?>', <?= (float)($p['price'] ?? 0) ?>, '<?= htmlspecialchars($_pImg, ENT_QUOTES) ?>', <?= max(0, (int)($p['quantity'] ?? 0)) ?>)">Order now</button>
                        <a href="customer_messages.php?inquire=<?= urlencode($p['product_name']) ?>" class="btn-inquire" onclick="event.stopPropagation();">Inquire</a>
                        <button class="btn-heart<?= in_array((int)$p['product_id'], $favoriteProductIds, true) ? ' is-favorite' : '' ?>" onclick="event.stopPropagation(); this.innerHTML=this.innerHTML==='♡'?'♥':'♡'; this.style.color=this.innerHTML==='♥'?'#ff6b35':'#999';" aria-label="Favorite product"><?= in_array((int)$p['product_id'], $favoriteProductIds, true) ? '♥' : '♡' ?></button>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="dashboard-shop-more">
        <a href="customer_shop.php" class="dashboard-shop-more-link">Shop more</a>
    </div>
</div>

<!-- ══════ FOOTER ══════ -->
<footer class="site-footer dashboard-site-footer">
    <div class="dashboard-footer-inner">
        <div class="dashboard-footer-brand">
            <a class="dashboard-footer-brand-name" href="customer_dashboard.php">AgriFeeds <span>Digital</span></a>
            <p>Your local marketplace for farm, livestock, and pet essentials from registered merchant partners.</p>
            <p class="dashboard-footer-location">Serving Toril and nearby areas in Davao City</p>
            <a class="dashboard-footer-cta" href="customer_shop.php">Browse products <span aria-hidden="true">&rarr;</span></a>
        </div>

        <nav class="dashboard-footer-column" aria-label="Shop links">
            <h2>Shop</h2>
            <a href="customer_shop.php">Browse all products</a>
            <a href="customer_shop.php">Farm and pet essentials</a>
        </nav>

        <nav class="dashboard-footer-column" aria-label="Customer account links">
            <h2>Your account</h2>
            <a href="customer_dashboard.php">Dashboard</a>
            <a href="customer_orders.php">My orders</a>
            <a href="customer_messages.php">Messages</a>
        </nav>

        <nav class="dashboard-footer-column" aria-label="Help and information">
            <h2>Help &amp; information</h2>
            <a href="customer_messages.php">Contact a seller</a>
            <a href="customer_orders.php">Order updates</a>
        </nav>
    </div>
    <div class="dashboard-footer-bottom">
        <span>&copy; <?= date('Y') ?> AgriFeeds Digital. All rights reserved.</span>
        <span>Toril, Davao City, Philippines</span>
    </div>
</footer>

</div><!-- /.main-content -->

<div id="profileSettingsModal" class="profile-settings-modal" aria-hidden="true">
    <div class="profile-settings-card" role="dialog" aria-modal="true" aria-labelledby="profileSettingsTitle">
        <button type="button" class="profile-settings-close" onclick="closeProfileSettings()" aria-label="Close profile settings">&times;</button>
        <div class="profile-settings-heading">
            <span class="profile-settings-kicker">Your account</span>
            <h2 id="profileSettingsTitle">Profile Settings</h2>
            <p>Keep your contact details up to date for easier ordering.</p>
        </div>
        <form id="profileSettingsForm" class="profile-settings-form" onsubmit="saveProfileSettings(event)">
            <div class="profile-settings-grid">
                <label>First Name<input type="text" name="first_name" value="<?= htmlspecialchars($profile['first_name'], ENT_QUOTES) ?>" required></label>
                <label>Last Name<input type="text" name="last_name" value="<?= htmlspecialchars($profile['last_name'], ENT_QUOTES) ?>" required></label>
                <label>Email<input type="email" name="email" value="<?= htmlspecialchars($profile['email'], ENT_QUOTES) ?>" required></label>
                <label>Phone<input type="text" name="phone" value="<?= htmlspecialchars($profile['phone'] ?? '', ENT_QUOTES) ?>" placeholder="09XX-XXX-XXXX"></label>
                <label>Address<input type="text" name="address" value="<?= htmlspecialchars($profile['address'] ?? '', ENT_QUOTES) ?>" readonly aria-describedby="profileAddressHelp"></label>
            </div>
            <p id="profileAddressHelp" class="co-payment-help">Edit your full delivery address and map pin in checkout so the delivery details stay together.</p>
            <div class="profile-settings-password">
                <div class="profile-settings-section-label">Change password <span>Optional</span></div>
                <div class="profile-settings-grid">
                    <label>New Password<input type="password" name="password" minlength="6" placeholder="Leave blank to keep current"></label>
                    <label>Confirm Password<input type="password" name="confirm_password" minlength="6" placeholder="Re-enter new password"></label>
                </div>
            </div>
            <div class="profile-settings-actions">
                <button type="button" class="profile-settings-cancel" onclick="closeProfileSettings()">Cancel</button>
                <button type="submit" class="profile-settings-save">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- 3-Step Checkout Modal -->
<div id="checkoutModal" aria-hidden="true" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:1000; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="co-modal" role="dialog" aria-modal="true" aria-label="Checkout details and payment">
        
        <!-- Modal Header -->
        <div class="co-header">
            <div class="co-header-top">
                <span class="co-product-meta" id="modalProductMeta"></span>
                <button onclick="closeCheckout()" class="co-close-btn" title="Close">&times;</button>
            </div>
            
            <!-- Step Indicator -->
            <div class="co-steps">
                <div class="checkout-step active" id="si-1">
                    <div class="checkout-step-num">1</div>
                    <div class="checkout-step-label">Cart</div>
                </div>
                <div class="checkout-step-line" id="sl-12"></div>
                <div class="checkout-step" id="si-2">
                    <div class="checkout-step-num">2</div>
                    <div class="checkout-step-label">Details</div>
                </div>
                <div class="checkout-step-line" id="sl-23"></div>
                <div class="checkout-step" id="si-3">
                    <div class="checkout-step-num">3</div>
                    <div class="checkout-step-label">Payment</div>
                </div>
            </div>
        </div>

        <div class="co-body">

        <!-- ═══ STEP 1: CART ═══ -->
        <div id="checkout-step1">
            <h3 id="step1ProductName" class="co-title"></h3>
            <p id="step1ProductDesc" class="co-desc"></p>
            
            <!-- Variant Grid -->
            <div id="variantGrid"></div>

            <!-- Cart List (multi-variant order) -->
            <div id="cartListSection" class="co-cart-section">
                <div class="co-section-label">YOUR ORDER</div>
                <div id="cartList"></div>
            </div>

            <div class="co-btn-row">
                <button onclick="backToProductDetail()" class="co-btn co-btn-secondary">← Back</button>
                <button onclick="goToStep(2)" id="s1ContinueBtn" class="co-btn co-btn-primary">Continue &rarr;</button>
            </div>
        </div>

        <!-- ═══ STEP 2: INFORMATION ═══ -->
        <div id="checkout-step2" style="display:none;">
            <div class="co-summary-card">
                <div class="co-section-label">Order summary by partner store</div>
                <div id="checkoutOrderSummary" aria-live="polite"></div>
                <div class="co-weight-row">Estimated order weight <strong id="checkoutOrderWeight">0.00 kg</strong></div>
                <p class="co-payment-help">Uses catalog weights where available; missing weights use the configured estimate.</p>
                <p id="checkoutCapacityWarning" class="co-inline-warning" role="status" style="display:none;"></p>
            </div>

            <div class="co-payment-label">Fulfilment</div>
            <div id="checkoutDeliveryType" class="co-textarea co-input" role="status">Delivery by AgriFeeds</div>
            <p class="co-payment-help">Delivery is available inside the configured Toril service area.</p>

            <div id="checkoutDeliveryFields">
                <section class="co-summary-card" aria-labelledby="checkoutDeliveryCardTitle">
                    <div class="co-delivery-card-heading">
                        <div>
                            <h3 id="checkoutDeliveryCardTitle" class="co-section-label">Delivery details</h3>
                            <p class="co-payment-help">Using the address saved in your account. Edit it if this order needs a different delivery point.</p>
                        </div>
                        <button type="button" id="checkoutEditDelivery" class="co-btn co-btn-secondary" onclick="toggleCheckoutAddressEditor(true)">Edit</button>
                    </div>
                    <p id="checkoutProfileWarning" class="co-inline-warning" role="status" style="display:none;"></p>
                    <div id="checkoutProfileSummary" class="co-profile-summary"></div>
                    <div id="checkoutDeliveryMap" role="img" aria-label="Map preview of your saved delivery pin" tabindex="-1"></div>
                </section>

                <div id="checkoutDeliveryEditor" class="co-summary-card" style="display:none;" aria-label="Edit delivery details">
                    <div class="co-form-grid">
                        <div>
                            <label class="co-payment-label" for="checkoutContactName">Contact name</label>
                            <input id="checkoutContactName" class="co-textarea co-input" maxlength="120" required autocomplete="name">
                        </div>
                        <div>
                            <label class="co-payment-label" for="checkoutContactPhone">Contact phone</label>
                            <input id="checkoutContactPhone" class="co-textarea co-input" type="tel" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" required>
                        </div>
                        <div>
                            <label class="co-payment-label" for="checkoutDeliveryBarangay">Barangay</label>
                            <select id="checkoutDeliveryBarangay" class="co-textarea co-input" required>
                                <option value="">Choose barangay</option>
                                <?php foreach ($checkoutDeliveryConfig['barangays'] as $barangay): ?>
                                    <option value="<?= htmlspecialchars($barangay, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($barangay, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="co-payment-label" for="checkoutStreetPurok">Street / purok</label>
                            <input id="checkoutStreetPurok" class="co-textarea co-input" maxlength="180" required autocomplete="street-address">
                        </div>
                        <div class="co-form-grid-full">
                            <label class="co-payment-label" for="checkoutDeliveryLandmark">Landmark (optional)</label>
                            <input id="checkoutDeliveryLandmark" class="co-textarea co-input" maxlength="180">
                        </div>
                    </div>
                    <div id="checkoutMapFields">
                        <input type="hidden" id="checkoutDeliveryLatitude">
                        <input type="hidden" id="checkoutDeliveryLongitude">
                        <div class="co-map-actions">
                            <button type="button" class="co-btn co-btn-secondary" onclick="useDashboardCurrentLocation()">Use my current location</button>
                            <button type="button" class="co-btn co-btn-secondary" onclick="geocodeDashboardAddress()">Find typed address</button>
                        </div>
                        <div class="co-map-actions">
                            <button type="button" id="confirmDeliveryPin" class="co-btn co-btn-secondary" onclick="confirmDashboardDeliveryPin()" disabled>Confirm map pin</button>
                        </div>
                        <p id="checkoutLocationStatus" class="co-payment-help" role="status" aria-live="polite">Set and confirm a map pin inside Toril and nearby service areas.</p>
                    </div>
                    <p id="checkoutAddressEditError" class="co-inline-error" role="alert" aria-live="polite"></p>
                    <div class="co-btn-row">
                        <button type="button" class="co-btn co-btn-secondary" onclick="toggleCheckoutAddressEditor(false)">Use for this order only</button>
                        <button type="button" id="checkoutSaveAccountAddress" class="co-btn co-btn-primary" onclick="saveCheckoutDeliveryDetailsToAccount()">Save to my account</button>
                    </div>
                </div>
            </div>

            <div class="co-form-grid">
                <div>
                    <label class="co-payment-label" for="checkoutScheduledDate">Preferred date</label>
                    <input type="date" id="checkoutScheduledDate" class="co-textarea co-input" required>
                </div>
                <div>
                    <label class="co-payment-label" for="checkoutScheduledSlot">Preferred time slot</label>
                    <select id="checkoutScheduledSlot" class="co-textarea co-input" required>
                        <option value="">Choose a time</option>
                        <?php foreach ($checkoutDeliveryConfig['delivery_time_slots'] as $timeSlot): ?>
                            <option value="<?= htmlspecialchars($timeSlot, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(str_replace('-', ' – ', $timeSlot), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <label class="co-payment-label" for="checkoutRiderNotes">Notes for rider</label>
            <textarea id="checkoutRiderNotes" class="co-textarea co-input" maxlength="1000" placeholder="Gate, access, or delivery instructions"></textarea>
            <p id="checkoutInlineError" class="co-inline-error" role="alert" aria-live="polite"></p>
            <div class="co-summary-card co-price-breakdown">
                <div class="co-section-label">Price breakdown</div>
                <div class="co-gcash-total-row"><span class="co-gcash-total-label">Subtotal</span><strong id="checkoutSubtotal">₱0.00</strong></div>
                <div class="co-gcash-total-row"><span class="co-gcash-total-label">Delivery fee</span><strong id="checkoutDeliveryFee">—</strong></div>
                <div class="co-gcash-total-row"><span class="co-gcash-total-label">Discount</span><strong id="checkoutDiscount">₱0.00</strong></div>
                <div class="co-gcash-total-row"><span class="co-gcash-total-label">Total</span><strong id="checkoutGrandTotal">₱0.00</strong></div>
                <p id="checkoutDeliveryEstimate" class="co-payment-help" aria-live="polite"></p>
                <p id="checkoutFreeDeliveryProgress" class="co-payment-help" aria-live="polite"></p>
            </div>

            <div class="co-btn-row">
                <button type="button" onclick="goToStep(1)" class="co-btn co-btn-secondary">&larr; Back</button>
                <button type="button" id="checkoutDetailsContinue" onclick="goToStep(3)" class="co-btn co-btn-primary" disabled>Continue &rarr;</button>
            </div>
        </div>

        <!-- ═══ STEP 3: PAYMENT ═══ -->
        <div id="checkout-step3" style="display:none;">
            <input type="hidden" id="checkoutGcashRef" value="">
            <input type="hidden" id="checkoutAmount" value="0">

            <div class="co-gcash-card">
                <div class="co-payment-field">
                    <label class="co-payment-label">Delivery service</label>
                    <div id="checkoutFulfillmentSummary" class="co-fixed-select">Delivery by AgriFeeds</div>
                </div>

                <div class="co-payment-field">
                    <label class="co-payment-label">Payment Method</label>
                    <select id="checkoutPaymentMode" class="co-textarea co-payment-select" onchange="updatePaymentMethodOptions()">
                        <option value="GCash">GCash</option>
                        <option value="Bank Transfer" <?= $bankTransferDetailsConfigured ? '' : 'disabled' ?>>Bank Transfer<?= $bankTransferDetailsConfigured ? '' : ' (not configured)' ?></option>
                        <option value="Cash on Delivery (COD)">Cash on Delivery (COD)</option>
                    </select>
                </div>

                <div class="co-down-payment" id="gcashPaymentFields">
                    <div class="co-gcash-logo-wrap">
                        <img src="../img/gcash.png" alt="GCash" class="co-gcash-svg">
                        <span class="co-gcash-coming">Manual payment verification</span>
                    </div>
                    <label class="co-payment-label" for="checkoutDownPayment">Amount to pay now</label>
                    <div class="co-amount-input">
                        <span>&#8369;</span>
                        <input type="number" id="checkoutDownPayment" min="0" step="0.01" value="0" inputmode="decimal" readonly>
                    </div>
                    <label class="co-payment-label" for="checkoutGcashRefInput">Reference number</label>
                    <input type="text" id="checkoutGcashRefInput" maxlength="120" class="co-textarea" placeholder="Enter the payment reference after completing the transfer">
                    <div class="co-payment-help" id="paymentOptionHelp">Enter the full payment amount and reference number. Staff will verify the payment before order confirmation.</div>
                </div>

                <div class="co-down-payment" id="bankTransferPaymentFields" style="display:none;">
                    <div class="co-gcash-logo-wrap">
                        <svg class="co-bank-icon" viewBox="0 0 24 24" role="img" aria-label="Bank">
                            <path d="M3 9h18M5 9v9m4-9v9m6-9v9m4-9v9M3 21h18M12 3 2 8h20L12 3Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <strong class="co-bank-transfer-title">Bank Transfer</strong>
                        <span class="co-gcash-coming">Manual payment verification</span>
                    </div>
                    <section class="co-bank-recipient" aria-labelledby="bankTransferRecipientTitle">
                        <h3 id="bankTransferRecipientTitle" class="co-payment-label">Send payment to</h3>
                        <div><span>Bank name</span><strong><?= htmlspecialchars($bankTransferConfig['bank_name'] ?: 'Not configured', ENT_QUOTES, 'UTF-8') ?></strong></div>
                        <div><span>Account name</span><strong><?= htmlspecialchars($bankTransferConfig['account_name'] ?: 'Not configured', ENT_QUOTES, 'UTF-8') ?></strong></div>
                        <div class="co-bank-account-row">
                            <span>Account number</span>
                            <strong id="bankTransferAccountNumber"><?= htmlspecialchars($bankTransferConfig['account_number'] ?: 'Not configured', ENT_QUOTES, 'UTF-8') ?></strong>
                            <button type="button" class="co-btn co-btn-secondary" onclick="copyBankTransferAccount()">Copy</button>
                        </div>
                        <?php if (!$bankTransferDetailsConfigured): ?>
                            <p class="co-inline-error" role="alert">Bank transfer is not available yet because the receiving account details have not been configured. Please choose another payment method or contact AgriFeeds support. Do not send money until account details are shown here.</p>
                        <?php endif; ?>
                        <?php if ($bankTransferConfig['qr_image'] !== ''): ?>
                            <img class="co-bank-qr" src="../<?= htmlspecialchars(ltrim($bankTransferConfig['qr_image'], '/\\'), ENT_QUOTES, 'UTF-8') ?>" alt="Bank transfer QR code">
                        <?php endif; ?>
                    </section>
                    <label class="co-payment-label" for="bankTransferAmount">Amount to pay now</label>
                    <div class="co-amount-input">
                        <span>&#8369;</span>
                        <input type="text" id="bankTransferAmount" value="0.00" readonly aria-readonly="true">
                    </div>
                    <label class="co-payment-label" for="bankTransferReference">Reference number</label>
                    <input type="text" id="bankTransferReference" maxlength="120" class="co-textarea" autocomplete="off" placeholder="Enter the reference shown on your bank receipt" aria-describedby="bankTransferReferenceHelp bankTransferReferenceError" required <?= $bankTransferDetailsConfigured ? '' : 'disabled' ?>>
                    <div class="co-payment-help" id="bankTransferReferenceHelp">After sending the payment, enter the transaction/reference number shown on your bank receipt or transfer confirmation. Do not use your order number or make up a reference.</div>
                    <div id="bankTransferReferenceError" class="co-inline-error" role="alert" aria-live="polite"></div>
                    <label class="co-payment-label" for="bankTransferProof">Upload proof of payment (optional)</label>
                    <input type="file" id="bankTransferProof" class="co-textarea" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="bankTransferProofError" <?= $bankTransferDetailsConfigured ? '' : 'disabled' ?>>
                    <div id="bankTransferProofError" class="co-inline-error" role="alert" aria-live="polite"></div>
                    <div id="bankTransferProofPreview" class="co-payment-help" aria-live="polite"></div>
                    <div id="bankTransferDeadline" class="co-bank-deadline" role="status"></div>
                    <div class="co-payment-help">Your order will be reviewed manually after you submit it. Bank transfers that remain unpaid past the deadline will be cancelled.</div>
                </div>

                <div class="co-gcash-total-row">
                    <span class="co-gcash-total-label">Product Subtotal</span>
                    <span class="co-gcash-total-val" id="step3ProductSubtotal">&#8369;0.00</span>
                </div>
                <div class="co-gcash-total-row">
                    <span class="co-gcash-total-label">Delivery Fee</span>
                    <span class="co-gcash-total-val" id="step3DeliveryFee">&#8369;0.00</span>
                </div>
                <div class="co-gcash-total-row">
                    <span class="co-gcash-total-label">Discount</span>
                    <span class="co-gcash-total-val" id="step3Discount">&#8369;0.00</span>
                </div>
                <div class="co-gcash-total-row">
                    <span class="co-gcash-total-label">Total Order Cost</span>
                    <span class="co-gcash-total-val" id="step3Total">&#8369;0.00</span>
                </div>
                <div class="co-gcash-total-row">
                    <span class="co-gcash-total-label">Down Payment Rate</span>
                    <span class="co-gcash-total-val" id="step3PaymentRate">Not applicable</span>
                </div>
                <div class="co-gcash-total-row co-gcash-subtotal-row">
                    <span class="co-gcash-total-label" id="step3PaymentDueLabel">Amount to Pay Now</span>
                    <span class="co-gcash-total-val" id="step3PaymentDue">&#8369;0.00</span>
                </div>
                <div class="co-gcash-total-row co-gcash-balance-row">
                    <span class="co-gcash-total-label" id="step3BalanceLabel">Remaining Balance</span>
                    <span class="co-gcash-total-val" id="step3Balance">&#8369;0.00</span>
                </div>

                <div class="co-gcash-note" id="checkoutPaymentNote">Cash is due upon delivery. GCash payments remain pending until staff verification.</div>
            </div>

            <div class="co-btn-row">
                <button onclick="goToStep(2)" class="co-btn co-btn-secondary">&larr; Back</button>
                <button type="button" onclick="placeOrder()" id="placeOrderBtn" class="co-btn co-btn-accent">Place Order &#10003;</button>
            </div>
        </div>

        <!-- ═══ SUCCESS STATE ═══ -->
        <div id="checkout-success" style="display:none; text-align:center; padding:1.5rem 1rem;">
            <div style="width:52px; height:52px; background:linear-gradient(135deg,#22c55e,#16a34a); border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 0.75rem;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3"><polyline points="20,6 9,17 4,12"/></svg>
            </div>
            <h3 id="checkoutSuccessTitle" style="font-size:1.05rem; font-weight:800; color:#fff; margin-bottom:0.35rem;">Order Placed!</h3>
            <p style="color:rgba(255,255,255,0.5); font-size:0.78rem; margin-bottom:1rem; line-height:1.5;">Your order has been received. Redirecting to My Orders...</p>
            <div style="height:3px; background:rgba(255,255,255,0.06); border-radius:3px; overflow:hidden; margin-bottom:1rem;">
                <div id="successProgress" style="height:100%; background:linear-gradient(90deg,#ff6b35,#22c55e); width:0%; transition:width 2s linear;"></div>
            </div>
            <a href="customer_orders.php" class="co-btn co-btn-primary" style="display:inline-block; text-decoration:none; padding:8px 20px;">View My Orders &rarr;</a>
        </div>
    </div> <!-- /.co-body -->
    </div> <!-- /.co-modal -->
</div> <!-- /#checkoutModal -->
<script>
window.checkoutPricingConfig = <?= json_encode($checkoutPricingConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
window.bankTransferCheckoutConfig = <?= json_encode([
    'deadlineHours' => $bankTransferConfig['deadline_hours'],
    'accountNumberConfigured' => $bankTransferConfig['account_number'] !== '',
    'bankDetailsConfigured' => $bankTransferDetailsConfigured,
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
window.gpsDeliveryPricingRules = <?= json_encode(gpsDeliveryPricingRules(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
</script>

   <!-- ═══ Nike/Shopee Style Product Detail Modal (Redesigned) ═══ -->
<div id="productDetailModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:1000; align-items:center; justify-content:center; backdrop-filter:blur(6px);" onclick="if(event.target===this)closeProductDetail()">
    <div class="pd-modal-content" style="background:#ffffff; border-radius:24px; width:94%; max-width:820px; overflow-y:auto; position:relative; border:1px solid rgba(0,0,0,0.06); box-shadow:0 20px 60px rgba(0,0,0,0.25);">
        <!-- Close button (black text on light gray) -->
        <button onclick="closeProductDetail()" style="position:absolute; top:1.2rem; right:1.2rem; background:rgba(0,0,0,0.04); border:none; color:#111111; font-size:1.3rem; cursor:pointer; z-index:10; width:36px; height:36px; border-radius:50%; display:flex; align-items:center; justify-content:center; transition:all 0.2s;" onmouseover="this.style.background='rgba(0,0,0,0.08)'" onmouseout="this.style.background='rgba(0,0,0,0.04)'">&times;</button>

        <!-- Two-column layout: Image | Info -->
        <div id="pdModalBody" style="display:flex; flex-direction:row; width:100%; min-height:520px;">

            <!-- LEFT: Image panel -->
            <div id="pdImgPanel" style="flex:1; position:relative; display:flex; flex-direction:column; align-items:center; justify-content:center; padding:2rem 1.5rem 1.5rem; box-sizing:border-box; background:#fdf5f5; border-radius:20px 0 0 20px; border-right:1px solid rgba(0,0,0,0.06); min-width:0;">

                <!-- Image Wrapper -->
                <div id="pdMainImgWrap" onclick="openDetailImgFull()" style="width:100%; max-width:340px; aspect-ratio:1; border-radius:16px; overflow:hidden; background:#ffffff; display:flex; align-items:center; justify-content:center; cursor:zoom-in; position:relative; border:1px solid rgba(0,0,0,0.06); box-shadow:0 12px 32px rgba(0,0,0,0.06);">
                    <button id="pdNavPrev" class="pd-nav-btn" onclick="event.stopPropagation();prevDetailVariant()" style="display:none; left:10px;" title="Previous">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                    </button>
                    <button id="pdNavNext" class="pd-nav-btn" onclick="event.stopPropagation();nextDetailVariant()" style="display:none; right:10px;" title="Next">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
                    </button>
                    <img id="pdMainImg" src="" alt="" style="width:88%; height:88%; object-fit:contain; display:none; transition:transform 0.4s ease;" onmouseover="this.style.transform='scale(1.04)'" onmouseout="this.style.transform='scale(1)'">
                    <div id="pdMainImgPlaceholder" style="display:flex; flex-direction:column; align-items:center; justify-content:center; color:rgba(255,255,255,0.2); gap:0.5rem; padding:2rem;">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                        <span style="font-size:0.7rem;">No image</span>
                    </div>
                    <div id="pdDotsWrap" style="position:absolute; bottom:10px; left:50%; transform:translateX(-50%); z-index:3; display:flex; gap:5px; background:rgba(0,0,0,0.4); padding:4px 8px; border-radius:100px; backdrop-filter:blur(6px); align-items:center;"></div>
                    <div id="pdZoomHint" class="pd-zoom-hint-badge" style="display:none;">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        <span>Click to zoom</span>
                    </div>
                </div>

                <!-- Thumbnail strip -->
                <div id="pdThumbStrip" style="display:flex; gap:8px; flex-wrap:wrap; justify-content:center; max-width:340px; margin-top:1rem;"></div>
            </div>

            <!-- RIGHT: Info panel -->
            <div id="pdInfoCard" class="pd-info-card-overlay">
                <!-- Category tag -->
                <div id="pdCategory" style="font-size:0.6rem; font-weight:700; color:#ff6b35; text-transform:uppercase; letter-spacing:2px; margin-bottom:0.6rem;"></div>

                <!-- Product name -->
                <h2 id="pdProductName" style="font-size:1.4rem; font-weight:900; color:#111111; margin:0 0 0.2rem; line-height:1.15; letter-spacing:-0.4px;"></h2>

                <!-- hidden desc helper -->
                <div id="pdProductDesc" style="display:none;"></div>

                <!-- Price -->
                <div id="pdBasePrice" style="font-size:1.55rem; font-weight:800; color:#111111; margin-bottom:0.7rem; letter-spacing:-0.5px;"></div>

                <div id="pdInfoSummary" style="margin-bottom:1rem; background:#f7f7f7; border:1px solid rgba(0,0,0,0.06); border-radius:14px; padding:0.85rem 0.9rem;">
                    <div style="font-size:0.62rem; font-weight:800; color:#111111; text-transform:uppercase; letter-spacing:1.5px; margin-bottom:0.55rem;">What You're Getting</div>
                    <ul id="pdKeyFacts" style="margin:0; padding-left:1.1rem; color:#4b5563; font-size:0.76rem; line-height:1.6;"></ul>
                </div>

                <div id="pdReviewsBox" style="margin-bottom:1.1rem; background:#fffaf7; border:1px solid rgba(255,107,53,0.12); border-radius:14px; padding:0.85rem 0.9rem;">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:0.5rem; margin-bottom:0.45rem;">
                        <div style="font-size:0.62rem; font-weight:800; color:#111111; text-transform:uppercase; letter-spacing:1.5px;">Customer reviews</div>
                        <div id="pdReviewStars" style="color:#ff9b2f; font-size:0.8rem; letter-spacing:0.1em;"></div>
                    </div>
                    <div id="pdReviewsList" style="display:flex; flex-direction:column; gap:0.55rem; color:#374151; font-size:0.73rem; line-height:1.5; max-height:180px; overflow-y:auto;"></div>
                    <button type="button" id="pdReviewsMore" style="display:none; margin-top:0.55rem; border:0; background:none; color:#c2410c; font-weight:700; font-size:0.72rem; cursor:pointer;">View more reviews</button>
                </div>

                <!-- Sizes -->
                <div id="pdSizesContainer" style="margin-bottom:1rem; display:none;">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-bottom:0.45rem;">
                        <div style="font-size:0.6rem;font-weight:800;color:#111111;text-transform:uppercase;letter-spacing:1.5px;">Package type</div>
                        <label class="pd-select-all"><input type="checkbox" id="pdSelectAllSizes" onchange="toggleSelectAllSizes(this.checked)"> Select all</label>
                    </div>
                    <div id="pdSizesGrid" style="display:flex; flex-wrap:wrap; gap:6px;"></div>
                    <button type="button" id="pdAddToOrderBtn" class="pd-add-order-btn" onclick="addSelectedSizesToOrder()">Add to Order</button>
                </div>

                <!-- Design swatches -->
                <div id="pdVariantSwatches" style="display:none; margin-bottom:1rem;"></div>

                <!-- Selected variant label -->
                <div id="pdVariantInfo" style="display:none; font-size:0.72rem; color:#666666; margin-top:-0.5rem; margin-bottom:1rem;"></div>

                <!-- Divider -->
                <div class="pd-divider" style="margin:0 0 1rem;"></div>

                <!-- Inline cart -->
                <div id="pdCartSection" style="display:none; margin-bottom:1rem;">
                    <div style="font-size:0.6rem; font-weight:800; color:#111111; text-transform:uppercase; letter-spacing:1.5px; margin-bottom:0.45rem;">Your Order</div>
                    <div id="pdInlineCart" style="max-height:130px; overflow-y:auto;"></div>
                </div>

                <!-- Buttons -->
                <div style="display:flex; flex-direction:column; gap:0.5rem; margin-top:auto;">
                    <button onclick="addToBag()" id="pdOrderNowBtn" style="padding:13px 20px; background:#000000; color:#ffffff; border:none; border-radius:50px; font-size:0.85rem; font-weight:700; cursor:pointer; font-family:inherit; transition:all 0.2s ease; box-shadow:0 4px 12px rgba(0,0,0,0.15); letter-spacing:0.3px;">Order Now</button>
                    <button onclick="inquireProduct()" style="padding:11px 20px; background:transparent; color:#111111; border:1.5px solid #111111; border-radius:50px; font-size:0.8rem; font-weight:600; cursor:pointer; font-family:inherit; transition:all 0.2s; display:flex; align-items:center; justify-content:center; gap:0.4rem;" onmouseover="this.style.borderColor='#ff6b35';this.style.color='#ff6b35'" onmouseout="this.style.borderColor='#111111';this.style.color='#111111'">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                        Ask seller
                    </button>
                </div>
            </div>

        </div><!-- /pdModalBody -->
    </div>
</div>

<!-- Full-size image viewer -->
<div id="pdImgViewer" onclick="this.style.display='none'" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.93); z-index:1100; align-items:center; justify-content:center; cursor:zoom-out;">
    <img id="pdViewerImg" src="" alt="" style="max-width:92vw; max-height:92vh; object-fit:contain; border-radius:8px;">
    <button onclick="document.getElementById('pdImgViewer').style.display='none'" style="position:absolute; top:1rem; right:1.5rem; background:none; border:none; color:#fff; font-size:2rem; cursor:pointer; opacity:0.8;">&times;</button>
</div>

<style>
/* ══════════════════════════════════
   CHECKOUT MODAL — Premium Dark Theme
   ══════════════════════════════════ */
.co-modal {
    background: #0e0e10;
    border-radius: 20px;
    width: 94%;
    max-width: 680px;
    position: relative;
    max-height: 92vh;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    border: 1px solid rgba(255,255,255,0.06);
    box-shadow: 0 30px 80px rgba(0,0,0,0.8);
    color: #fff;
}
.co-header {
    padding: 0.85rem 1rem 0;
    position: sticky;
    top: 0;
    background: #0e0e10;
    z-index: 5;
    border-radius: 20px 20px 0 0;
    border-bottom: 1px solid rgba(255,255,255,0.06);
    padding-bottom: 0.7rem;
}
.co-header-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.6rem;
}
.co-product-meta {
    font-size: 0.68rem;
    color: rgba(255,255,255,0.4);
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.co-close-btn {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    border: none;
    background: rgba(255,255,255,0.08);
    color: #fff;
    font-size: 1.15rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
    line-height: 1;
    padding: 0;
}
.co-close-btn:hover {
    background: rgba(255,255,255,0.2);
}
.co-steps {
    display: flex;
    align-items: center;
}
.co-body {
    padding: 0.75rem 1rem 1rem;
}
.co-title {
    font-size: 0.95rem;
    font-weight: 800;
    color: #fff;
    margin-bottom: 0.15rem;
    line-height: 1.3;
}
.co-desc {
    color: rgba(255,255,255,0.5);
    font-size: 0.72rem;
    margin-bottom: 0.75rem;
    line-height: 1.45;
}
.co-section-label {
    font-size: 0.62rem;
    font-weight: 700;
    color: rgba(255,255,255,0.4);
    text-transform: uppercase;
    letter-spacing: 0.8px;
    margin-bottom: 0.4rem;
}
.co-cart-section {
    margin-top: 0.5rem;
    border-top: 1px solid rgba(255,255,255,0.06);
    padding-top: 0.5rem;
}
.co-btn-row {
    display: flex;
    gap: 0.5rem;
    margin-top: 0.65rem;
    padding-top: 0.65rem;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.co-btn {
    padding: 10px 16px;
    border-radius: 50px;
    font-size: 0.78rem;
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.2s;
    border: none;
    text-align: center;
}
.co-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}
.co-btn-secondary {
    flex: 1;
    background: transparent;
    border: 1.5px solid rgba(255,255,255,0.15);
    color: #fff;
}
.co-btn-secondary:hover {
    border-color: #fff;
    background: rgba(255,255,255,0.05);
}
.co-btn-primary {
    flex: 2;
    background: #fff;
    color: #0e0e10;
}
.co-btn-primary:hover {
    background: #ff6b35;
    color: #fff;
}
.co-btn-accent {
    flex: 2;
    background: #fff;
    color: #0e0e10;
}
.co-btn-accent:hover {
    background: #ff6b35;
    color: #fff;
}

/* Summary card */
.co-summary-card {
    background: #121214;
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: 10px;
    padding: 0.7rem;
    margin-bottom: 0.75rem;
}
.co-summary-img {
    width: 48px;
    height: 48px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid rgba(255,255,255,0.06);
    flex-shrink: 0;
    display: none;
}
.co-summary-name {
    font-size: 0.82rem;
    font-weight: 700;
    color: #fff;
    margin-bottom: 2px;
}
.co-summary-variants {
    font-size: 0.72rem;
    color: rgba(255,255,255,0.5);
    margin-bottom: 2px;
}
.co-summary-total {
    font-size: 0.75rem;
    color: #ff6b35;
    font-weight: 700;
}
.co-label {
    display: block;
    color: rgba(255,255,255,0.7);
    font-size: 0.72rem;
    font-weight: 600;
    margin-bottom: 0.3rem;
}
.co-textarea {
    width: 100%;
    padding: 8px 10px;
    background: rgba(255,255,255,0.04);
    border: 1px solid rgba(255,255,255,0.08);
    border-radius: 8px;
    color: #fff;
    font-size: 0.78rem;
    margin-bottom: 0.75rem;
    outline: none;
    resize: vertical;
    min-height: 64px;
    box-sizing: border-box;
    font-family: inherit;
    line-height: 1.5;
    transition: border-color 0.2s;
}
.co-textarea.focused { border-color: #ff6b35; }
#checkoutModal select {
    color-scheme: dark;
    cursor: pointer;
}
#checkoutModal select option {
    background-color: #18181c;
    color: #fff;
}
.co-payment-select {
    min-height: 48px;
    background-color: #001a4d;
    border-color: rgba(0,125,254,0.45);
}
.co-payment-select option {
    background-color: #002b80;
    color: #fff;
}
.co-delivery-service {
    min-height: 48px;
    height: auto;
    padding: 0.5rem 0.7rem;
    line-height: 1.35;
}

/* GCash card */
.co-gcash-card {
    background: linear-gradient(135deg, #001a4d, #002b80);
    border: 1px solid rgba(0,125,254,0.35);
    border-radius: 12px;
    padding: 1.1rem;
    margin-bottom: 0.75rem;
}
.co-payment-field { margin-bottom: 0.7rem; }
.co-payment-label {
    display: block;
    color: rgba(255,255,255,0.72);
    font-size: 0.76rem;
    font-weight: 700;
    margin-bottom: 0.3rem;
}
.co-fixed-select {
    min-height: 34px;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    padding: 0 0.7rem;
    background: #18181c;
    border: 1px solid rgba(255,255,255,0.12);
    border-radius: 7px;
    color: #fff;
    font-size: 0.76rem;
    font-weight: 600;
}
.co-payment-help {
    color: #b7bec8;
    font-size: 0.8rem;
    line-height: 1.5;
    margin: 0.3rem 0 0.65rem;
}
.co-bank-icon {
    width: 25px;
    height: 25px;
    color: #ff9a63;
    flex: 0 0 auto;
}
.co-bank-transfer-title {
    color: #fff;
    font-size: 0.88rem;
}
.co-bank-recipient {
    padding: 0.7rem;
    margin-bottom: 0.7rem;
    border: 1px solid rgba(255,255,255,0.12);
    border-radius: 8px;
    background: rgba(0,0,0,0.16);
}
.co-bank-recipient h3 {
    margin-top: 0;
}
.co-bank-recipient > div {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.7rem;
    color: #c9cdd4;
    font-size: 0.78rem;
    padding: 0.25rem 0;
}
.co-bank-recipient strong {
    color: #fff;
    text-align: right;
    overflow-wrap: anywhere;
}
.co-bank-account-row button {
    min-height: 30px;
    padding: 0 0.55rem;
    flex: 0 0 auto;
}
.co-bank-qr {
    display: block;
    max-width: 180px;
    max-height: 180px;
    margin: 0.65rem auto 0;
    border-radius: 6px;
    background: #fff;
}
.co-bank-deadline {
    color: #ffd1b4;
    font-size: 0.83rem;
    font-weight: 700;
    margin: 0.55rem 0;
}
.co-input {
    display: block;
    min-height: 42px;
    margin-bottom: 0.5rem;
    resize: vertical;
}
.co-form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.3rem 0.7rem;
}
.co-map-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    margin: 0.4rem 0;
}
.co-delivery-card-heading {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 0.75rem;
}
.co-profile-summary {
    color: #e4e7eb;
    font-size: 0.88rem;
    line-height: 1.55;
    margin: 0.35rem 0 0.65rem;
    white-space: pre-line;
}
.co-form-grid-full {
    grid-column: 1 / -1;
}
.co-map-actions .co-btn {
    flex: 1 1 180px;
}
#checkoutDeliveryMap {
    height: 150px;
    margin-top: 0.5rem;
    overflow: hidden;
    border: 1px solid rgba(255,255,255,0.18);
    border-radius: 10px;
    background: #17191c;
}
#checkoutDeliveryMap:focus-visible {
    outline: 2px solid #ff9a63;
    outline-offset: 2px;
}
.co-weight-row,
.co-gcash-total-row {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
}
.co-inline-error {
    color: #ff9a8b;
    font-size: 0.82rem;
    min-height: 1.2em;
}
.co-inline-warning {
    color: #ffd27b;
    font-size: 0.82rem;
    margin: 0.5rem 0 0;
}
.co-order-store {
    color: #ffd0bd;
    font-size: 0.82rem;
    font-weight: 800;
    margin: 0.5rem 0 0.2rem;
}
.co-order-item {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 0.5rem;
    padding: 0.45rem 0;
    border-top: 1px solid rgba(255,255,255,0.08);
}
.co-quantity-control {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.co-quantity-control button {
    min-width: 32px;
    min-height: 32px;
    border: 1px solid rgba(255,255,255,0.25);
    border-radius: 6px;
    background: #222328;
    color: #fff;
    cursor: pointer;
}
.co-quantity-control input {
    width: 44px;
    min-height: 32px;
    border: 1px solid rgba(255,255,255,0.2);
    border-radius: 6px;
    background: #18181c;
    color: #fff;
    text-align: center;
}
.co-weight-row {
    color: #d7dce2;
    font-size: 0.85rem;
    margin-top: 0.5rem;
}
.co-save-address {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-height: 36px;
    color: #d7dce2;
    font-size: 0.82rem;
}
.co-save-address input {
    width: 18px;
    height: 18px;
    accent-color: #ff6b35;
}
.co-price-breakdown strong {
    color: #fff;
}
.co-input:focus,
.co-quantity-control button:focus-visible,
.co-quantity-control input:focus-visible,
.co-btn:focus-visible,
.co-close-btn:focus-visible {
    outline: 2px solid #ff9a63;
    outline-offset: 2px;
}
.co-btn:disabled {
    opacity: 0.48;
    cursor: not-allowed;
}
.co-down-payment {
    background: rgba(255,255,255,0.04);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 9px;
    padding: 0.65rem;
    margin: 0.25rem 0 0.85rem;
}
.co-payment-choice {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.4rem;
    margin-bottom: 0.65rem;
}
.co-choice-option {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    min-height: 32px;
    padding: 0 0.55rem;
    box-sizing: border-box;
    border: 1px solid rgba(255,255,255,0.12);
    border-radius: 7px;
    color: rgba(255,255,255,0.72);
    font-size: 0.65rem;
    font-weight: 600;
    cursor: pointer;
}
.co-choice-option:has(input:checked) {
    border-color: #ff6b35;
    background: rgba(255,107,53,0.12);
    color: #fff;
}
.co-choice-option input {
    accent-color: #ff6b35;
    margin: 0;
}
.co-amount-input {
    display: flex;
    align-items: center;
    gap: 0.4rem;
    height: 36px;
    padding: 0 0.65rem;
    background: rgba(255,255,255,0.06);
    border: 1px solid rgba(255,255,255,0.14);
    border-radius: 7px;
    color: #ffb08f;
    font-size: 0.82rem;
    font-weight: 700;
}
.co-amount-input:focus-within { border-color: #ff6b35; }
.co-amount-input input {
    width: 100%;
    border: 0;
    outline: 0;
    background: transparent;
    color: #fff;
    font: inherit;
}
.co-amount-input input::-webkit-inner-spin-button,
.co-amount-input input::-webkit-outer-spin-button { opacity: 0.7; }
.co-subtotal-row { margin-bottom: 0.25rem; }
.co-balance-row {
    border-top: 1px solid rgba(255,255,255,0.12);
    padding-top: 0.7rem;
    margin-top: 0.2rem;
}
.co-balance-row .co-gcash-total-val { color: #ffb08f; }
.co-gcash-logo-wrap {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 1rem;
    padding-bottom: 0.85rem;
    border-bottom: 1px solid rgba(0,125,254,0.2);
}
.co-gcash-svg {
    height: 36px;
    width: auto;
    object-fit: contain;
}
.co-gcash-coming {
    font-size: 0.62rem;
    color: rgba(255,255,255,0.4);
    font-weight: 500;
    letter-spacing: 0.03em;
}
.co-gcash-total-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 0.85rem;
}
.co-gcash-total-label {
    font-size: 0.72rem;
    font-weight: 600;
    color: rgba(255,255,255,0.55);
    text-transform: uppercase;
    letter-spacing: 0.05em;
}
.co-gcash-total-val {
    font-size: 1.25rem;
    font-weight: 800;
    color: #fff;
    letter-spacing: -0.02em;
}
.co-gcash-note {
    font-size: 0.68rem;
    color: rgba(255,255,255,0.38);
    line-height: 1.5;
    text-align: center;
}
.co-tip {
    background: #121214;
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: 8px;
    padding: 0.6rem 0.7rem;
    margin-bottom: 0.75rem;
    font-size: 0.68rem;
    color: rgba(255,255,255,0.5);
    line-height: 1.5;
}
.co-tip strong { color: #fff; }

/* ── Checkout Step Indicator ── */
.checkout-step {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    flex-shrink: 0;
}
.checkout-step-num {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: rgba(255,255,255,0.05);
    border: 2px solid rgba(255,255,255,0.1);
    color: rgba(255,255,255,0.4);
    font-size: 0.68rem;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.3s;
}
.checkout-step.active .checkout-step-num {
    background: #ff6b35;
    border-color: #ff6b35;
    color: #fff;
    box-shadow: 0 0 0 3px rgba(255,107,53,0.15);
}
.checkout-step.done .checkout-step-num {
    background: #22c55e;
    border-color: #22c55e;
    color: #fff;
}
.checkout-step-label {
    font-size: 0.58rem;
    font-weight: 600;
    color: rgba(255,255,255,0.4);
    transition: color 0.3s;
    white-space: nowrap;
}
.checkout-step.active .checkout-step-label { color: #ff6b35; }
.checkout-step.done .checkout-step-label { color: #22c55e; }
.checkout-step-line {
    flex: 1;
    height: 2px;
    background: rgba(255,255,255,0.08);
    margin: 0 6px;
    margin-bottom: 14px;
    transition: background 0.3s;
}
.checkout-step-line.done { background: #22c55e; }

/* ── Variant Album Grid ── */
.album-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(90px, 1fr));
    gap: 6px;
    max-height: 230px;
    overflow-y: auto;
    padding-right: 2px;
}
.album-grid::-webkit-scrollbar { width: 4px; }
.album-grid::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 4px; }
.variant-card {
    background: #121214;
    border: 1.5px solid rgba(255,255,255,0.06);
    border-radius: 8px;
    overflow: hidden;
    cursor: pointer;
    transition: all 0.18s;
}
.variant-card:hover { border-color: rgba(255,107,53,0.45); }
.variant-card.selected { border-color: #ff6b35; background: rgba(255,107,53,0.04); box-shadow: 0 0 0 1px rgba(255,107,53,0.15); }
.v-img {
    height: 60px;
    background: #18181c;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    position: relative;
}
.v-img img { width:100%; height:100%; object-fit:cover; }
.v-check {
    position: absolute;
    top: 3px;
    right: 3px;
    width: 16px;
    height: 16px;
    background: #ff6b35;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    transition: opacity 0.15s;
}
.variant-card.selected .v-check { opacity: 1; }
.v-info { padding: 4px 5px 5px; }
.v-name { font-size: 0.62rem; font-weight: 700; color: #fff; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.v-size { font-size: 0.55rem; color: rgba(255,255,255,0.5); margin-top: 1px; }
.v-price { font-size: 0.62rem; color: #ff6b35; font-weight: 700; margin-top: 1px; }

/* ── Photo preview grid ── */
.photo-preview-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    justify-content: flex-start;
}
.photo-thumb {
    position: relative;
    width: 50px;
    height: 50px;
}
.photo-thumb img { width:100%; height:100%; object-fit:cover; border-radius:6px; border:1.5px solid hsl(214 32% 88%); }
.photo-thumb button {
    position: absolute;
    top: -3px;
    right: -3px;
    width: 14px;
    height: 14px;
    background: #ff4444;
    border: none;
    border-radius: 50%;
    color: #fff;
    font-size: 0.55rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
}

/* ── Product Detail Modal ── */
#productDetailModal {
    --pd-accent: #ff6b35;
    --pd-accent-rgb: 255, 107, 53;
}

.pd-modal-content {
    background: #0e0e10;
    border-radius: 20px;
    width: 94%;
    max-width: 860px;
    overflow: hidden;
    position: relative;
    border: 1px solid rgba(255,255,255,0.07);
    box-shadow: 0 30px 80px rgba(0,0,0,0.85);
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}

/* Info panel (right column) details style */

/* Glowing orange divider line */
.pd-divider {
    width: 100%;
    height: 1px;
    background: linear-gradient(90deg, transparent, rgba(255,107,53,0.6) 30%, rgba(255,107,53,0.9) 50%, rgba(255,107,53,0.6) 70%, transparent);
    box-shadow: 0 0 8px rgba(255,107,53,0.35);
    border-radius: 1px;
    margin: 0.75rem 0;
}

/* Thumbnail strip */
.pd-thumb {
    width: 50px; height: 50px; border-radius: 8px; overflow: hidden;
    border: 2px solid rgba(255,255,255,0.07); transition: all 0.2s ease;
    cursor: pointer; flex-shrink: 0;
    background: #121214;
    display: flex; align-items: center; justify-content: center;
}
.pd-thumb img { width:100%; height:100%; object-fit:cover; }
.pd-thumb.active {
    border-color: #ff6b35;
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(255,107,53,0.3);
}
.pd-thumb:hover { border-color: rgba(255,107,53,0.4); }

/* Slideshow nav buttons */
.pd-nav-btn {
    position: absolute; top: 50%; transform: translateY(-50%);
    z-index: 4; background: rgba(0,0,0,0.45); backdrop-filter: blur(8px);
    border: 1px solid rgba(255,255,255,0.08); border-radius: 50%;
    width: 34px; height: 34px;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; color: #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,0.3);
    transition: all 0.22s; opacity: 0; padding: 0; outline: none;
}
#pdMainImgWrap:hover .pd-nav-btn { opacity: 1; }
.pd-nav-btn:hover {
    background: #ff6b35; border-color: transparent;
    box-shadow: 0 4px 14px rgba(255,107,53,0.5);
}

/* Zoom hint */
.pd-zoom-hint-badge {
    position: absolute; top: 10px; right: 10px;
    background: rgba(0,0,0,0.55); backdrop-filter: blur(8px);
    color: rgba(255,255,255,0.8); font-size: 0.6rem; font-weight: 700;
    padding: 4px 8px; border-radius: 6px; pointer-events: none;
    border: 1px solid rgba(255,255,255,0.07); z-index: 3;
    display: flex; align-items: center; gap: 4px;
}

/* Size buttons — white border, black text; active = solid orange */
.pd-size-btn {
    background: transparent;
    border: 1.5px solid rgba(0,0,0,0.18);
    border-radius: 6px;
    color: #111111;
    padding: 5px 13px; font-size: 0.68rem; font-weight: 700;
    cursor: pointer; transition: all 0.18s; min-width: 36px;
    text-align: center; font-family: inherit;
}
.pd-size-btn:hover {
    border-color: #ff6b35;
    color: #ff6b35;
    background: rgba(255,107,53,0.06);
}
.pd-size-btn.active {
    border-color: #ff6b35;
    background: #ff6b35;
    color: #ffffff;
    box-shadow: 0 2px 10px rgba(255,107,53,0.35);
    transform: scale(1.05);
}
.pd-size-btn.disabled,
.pd-size-btn:disabled {
    color: #b8b8b8;
    background: #f2f2f2;
    border-color: #e5e5e5;
    cursor: not-allowed;
    opacity: 0.7;
}
.pd-select-all { color:#666; font-size:0.62rem; font-weight:700; cursor:pointer; text-transform:none; letter-spacing:0; }
.pd-select-all input { accent-color:#ff6b35; vertical-align:middle; margin:0 2px 0 0; }
.pd-add-order-btn { width:100%; margin-top:0.65rem; padding:8px 12px; border:1.5px solid #111; border-radius:999px; background:#fff; color:#111; font:700 0.72rem inherit; cursor:pointer; transition:all .18s; }
.pd-add-order-btn:hover { background:#ff6b35; border-color:#ff6b35; color:#fff; }

/* Design swatches — black border default, orange on active */
.pd-color-swatch-wrap { display: flex; flex-wrap: wrap; gap: 7px; }
.pd-color-swatch {
    width: 32px; height: 32px; border-radius: 50%;
    border: 2px solid rgba(0,0,0,0.15); padding: 2px;
    cursor: pointer; transition: all 0.2s; background: transparent;
    position: relative;
}
.pd-color-swatch-inner {
    width: 100%; height: 100%; border-radius: 50%; overflow: hidden;
    background: #fdf5f5; border: 1px solid rgba(0,0,0,0.06);
}
.pd-color-swatch-inner img { width:100%; height:100%; object-fit:cover; }
.pd-color-swatch:hover { border-color: #111111; transform: scale(1.08); }
.pd-color-swatch.active {
    border-color: #ff6b35;
    box-shadow: 0 0 10px rgba(255,107,53,0.4);
    transform: scale(1.15);
}
.pd-color-swatch.active::after {
    content: ''; position: absolute; inset: -4px; border-radius: 50%;
    border: 1.5px solid rgba(255,107,53,0.3); pointer-events: none;
}

/* Info panel — clean white */
.pd-info-card-overlay {
    width: 300px;
    flex-shrink: 0;
    background: #ffffff;
    border-left: 1px solid rgba(0,0,0,0.06);
    padding: 1.75rem 1.5rem;
    box-sizing: border-box;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    border-radius: 0 20px 20px 0;
}

/* Light divider */
.pd-divider {
    width: 100%;
    height: 1px;
    background: #e5e5e5;
    margin: 0.75rem 0;
}

/* Thumbnail strip */
.pd-thumb {
    width: 50px; height: 50px; border-radius: 8px; overflow: hidden;
    border: 2px solid rgba(0,0,0,0.06); transition: all 0.2s ease;
    cursor: pointer; flex-shrink: 0;
    background: #fdf5f5;
    display: flex; align-items: center; justify-content: center;
}
.pd-thumb img { width:100%; height:100%; object-fit:cover; }
.pd-thumb.active {
    border-color: #ff6b35;
    transform: translateY(-3px);
    box-shadow: 0 4px 10px rgba(255,107,53,0.25);
}
.pd-thumb:hover { border-color: #111111; }

/* Order Now button — solid black, hover orange */
#pdOrderNowBtn {
    background: #000000 !important;
    color: #ffffff !important;
    box-shadow: 0 4px 12px rgba(0,0,0,0.15);
    font-weight: 700 !important;
    letter-spacing: 0.3px;
    border: none;
}
#pdOrderNowBtn:hover {
    background: #ff6b35 !important;
    box-shadow: 0 6px 18px rgba(255,107,53,0.45) !important;
    transform: translateY(-1px);
}

@media (max-width: 768px) {
    #pdImgPanel { border-radius: 20px 20px 0 0 !important; }
    #pdMainImgWrap { max-width: 100% !important; }
    .pd-nav-btn { opacity: 0.95; }
    .pd-info-card-overlay {
        width: 100%;
        margin-top: 1.5rem;
    }
}
@media (max-width: 600px) {
    .co-modal {
        width: 100%;
        max-width: none;
        max-height: 96vh;
        border-radius: 14px;
    }
    .co-form-grid {
        grid-template-columns: 1fr;
    }
    #checkoutDeliveryMap { height: 160px; }
    .co-body {
        padding: 0.65rem 0.8rem 0.85rem;
    }
}
</style>

<script src="../js/leaflet/leaflet.js"></script>
<script>
// ── State ──
let currentProductId = '';
let currentProductName = '';
let currentProductCategory = '';
let currentProductBaseImg = '';
let currentProductBasePrice = 0;
let currentProductWeightKg = 0;
let currentProductStock = null;
let currentStore = { id: null, name: 'AgriFeeds inventory', latitude: null, longitude: null };
let checkoutMap = null;
let checkoutPinMarker = null;
let checkoutPinCandidate = null;
let checkoutPinConfirmed = false;
let checkoutPinInServiceArea = false;
let checkoutLastFocusedElement = null;
const isEmbeddedShopCheckout = <?= json_encode($isEmbeddedShopCheckout) ?>;
const checkoutDeliveryRules = <?= json_encode($checkoutDeliveryConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let bankTransferProofPreviewUrl = null;
let selectedVariant = null;
let cartItems = [];          // [{variant, qty}, ...] for multi-variant ordering
let _detailCurrentIdx = 0;   // current index in _detailVariants for prev/next nav
let currentStep = 1;
let currentPaymentType = 'down';
let _detailVariants = [];
let _detailDesigns = [];
let currentDesignKey = '';
let checkoutAccountProfile = <?= json_encode(
    $checkoutAccountProfile,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

document.addEventListener('DOMContentLoaded', function () {
    const promoCopies = Array.from(document.querySelectorAll('.promo-copy'));
    const promoVisuals = Array.from(document.querySelectorAll('.promo-visual'));
    const promoDots = Array.from(document.querySelectorAll('.promo-dot'));

    if (!promoCopies.length || !promoVisuals.length) return;

    let promoIndex = 0;
    let promoTimer = null;

    function showPromoSlide(nextIndex) {
        promoIndex = (nextIndex + promoCopies.length) % promoCopies.length;

        promoCopies.forEach((copy, index) => {
            copy.classList.toggle('active', index === promoIndex);
        });

        promoVisuals.forEach((visual, index) => {
            visual.classList.toggle('active', index === promoIndex);
        });

        promoDots.forEach((dot, index) => {
            dot.classList.toggle('active', index === promoIndex);
        });
    }

    function startPromoLoop() {
        clearInterval(promoTimer);
        promoTimer = setInterval(() => showPromoSlide(promoIndex + 1), 4200);
    }

    promoDots.forEach((dot) => {
        dot.addEventListener('click', () => {
            const nextIndex = Number(dot.dataset.promoDot || 0);
            showPromoSlide(nextIndex);
            startPromoLoop();
        });
    });

    startPromoLoop();
});

// ── Utilities ──
function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str || '';
    return d.innerHTML;
}
function escAttr(str) {
    return (str || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
}
function getVariantPrice(variant) {
    return variant ? (parseFloat(variant.price) || 0) : 0;
}
function parseWeightKg(value) {
    const match = String(value || '').match(/(\d+(?:\.\d+)?)\s*(?:kg|kilograms?)\b/i);
    return match ? Number(match[1]) : 0;
}
function getVariantWeightKg(variant) {
    return Number(variant?.weight_kg) > 0 ? Number(variant.weight_kg) : parseWeightKg(variant?.size);
}
function getItemStock(item) {
    const stock = item?.variant?.stock;
    return stock === null || stock === undefined || stock === '' ? null : Number(stock);
}
function getStockDisplay(quantity, unknownLabel = 'Check availability in the app') {
    const stock = Number(quantity);
    if (quantity === null || quantity === undefined || quantity === '' || !Number.isFinite(stock)) {
        return { label: unknownLabel, color: '#6b7280' };
    }
    if (stock <= 0) return { label: 'Out of stock', color: '#b91c1c' };
    if (stock <= Number(checkoutDeliveryRules.low_stock_threshold)) return { label: 'Low stock', color: '#c2410c' };
    if (stock > 50) return { label: 'In stock', color: '#15803d' };
    return { label: `${stock} in stock`, color: '#15803d' };
}
function populateProductDetailExtras(productId, productName, category, productDesc, baseQuantity = -1) {
    // Backward compatibility if called with (productName, category)
    if (typeof productId === 'string' && isNaN(productId)) {
        productDesc = '';
        category = productName || '';
        productName = productId;
        productId = currentProductId;
    }

    const keyFacts = document.getElementById('pdKeyFacts');
    const reviewsList = document.getElementById('pdReviewsList');
    const reviewStars = document.getElementById('pdReviewStars');
    const reviewsMoreButton = document.getElementById('pdReviewsMore');

    const pData = (typeof _productsMap !== 'undefined' && _productsMap && _productsMap[productId]) ? _productsMap[productId] : null;

    // ── 1. Dynamic Product Details ──
    if (keyFacts) {
        const rawDesc = ((pData && pData.description) ? pData.description : (productDesc || '')).trim();
        const merchant = (pData && pData.merchant_name) ? pData.merchant_name : 'AgriFeeds inventory';
        const unit = (pData && pData.unit) ? pData.unit.trim() : '';
        const workingDays = Math.max(1, parseInt((pData && pData.working_days) ? pData.working_days : 3));
        const stock = (pData && pData.quantity !== undefined && pData.quantity !== null && pData.quantity !== '')
            ? parseInt(pData.quantity)
            : (baseQuantity >= 0 ? baseQuantity : null);

        let factsHtml = '';

        if (rawDesc && rawDesc !== 'Product details will be confirmed by AgriFeeds.') {
            factsHtml += `<li><strong>Description:</strong> ${escHtml(rawDesc)}</li>`;
        }
        if (unit) {
            factsHtml += `<li><strong>Packaging / Unit:</strong> ${escHtml(unit)}</li>`;
        }

        const stockDisplay = getStockDisplay(stock);
        factsHtml += `<li><strong>Availability:</strong> <span id="pdAvailability" style="color:${stockDisplay.color}; font-weight:600;">${stockDisplay.label}</span></li>`;
        if (pData && Number(pData.merchant_id) > 0 && pData.merchant_name) {
            factsHtml += `<li>Sold by ${escHtml(pData.merchant_name)}</li>`;
        }
        factsHtml += '<li>Order reviewed by staff before dispatch</li>';

        keyFacts.innerHTML = factsHtml;
    }

    // ── 2. Dynamic Customer Reviews from Database ──
    if (reviewsList && reviewStars) {
        let reviewPage = 1;
        let isLoadingMoreReviews = false;
        let displayedReviewIds = new Set();
        if (reviewsMoreButton) {
            reviewsMoreButton.style.display = 'none';
            reviewsMoreButton.onclick = null;
        }
        const initialAvg = pData && pData.average_rating ? parseFloat(pData.average_rating) : 0;
        const initialCount = pData && pData.review_count ? parseInt(pData.review_count) : 0;
        if (initialCount > 0 && initialAvg > 0) {
            const filled = Math.round(initialAvg);
            reviewStars.innerHTML = `<span title="${initialAvg.toFixed(1)} out of 5 stars">${'★'.repeat(filled)}${'☆'.repeat(5 - filled)}</span> <span style="font-size:0.68rem; color:#6b7280; font-weight:600;">(${initialCount})</span>`;
        } else {
            reviewStars.innerHTML = '<span style="color:#9ca3af; font-size:0.68rem; font-weight:500;">No ratings yet</span>';
        }

        reviewsList.innerHTML = '<div style="color:#6b7280; font-size:0.73rem; padding:0.4rem 0;">Loading reviews...</div>';

        const requestPid = productId;
        const renderReview = r => `
            <div style="display:flex; align-items:flex-start; gap:0.5rem; background:rgba(255,255,255,0.7); border:1px solid rgba(17,17,17,0.06); border-radius:10px; padding:0.55rem 0.65rem;">
                <div style="min-width:28px; height:28px; background:${r.is_anonymous ? '#64748b' : '#111111'}; color:#fff; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:0.63rem; font-weight:700;">${r.is_anonymous ? '👤' : escHtml((r.name || 'C').charAt(0).toUpperCase())}</div>
                <div style="flex:1; min-width:0;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; margin-bottom:0.15rem;">
                        <strong style="font-size:0.72rem; color:#111111;">${escHtml(r.name || 'Customer')}</strong>
                        <span style="color:#ff9b2f; letter-spacing:0.12em; font-size:0.65rem;">${'★'.repeat(r.rating || 5)}${'☆'.repeat(Math.max(0, 5 - (r.rating || 5)))}</span>
                    </div>
                    <div style="font-size:0.72rem; color:#374151; word-break:break-word; white-space:pre-line;">${escHtml(r.text || '')}</div>
                    ${r.image ? `
                        <div style="margin-top:0.35rem;">
                            <img src="../${escHtml(r.image)}" alt="Review photo" style="width:54px; height:54px; object-fit:cover; border-radius:6px; border:1px solid rgba(0,0,0,0.1); cursor:pointer;" onclick="viewPhoto('../${escHtml(r.image)}')">
                        </div>
                    ` : ''}
                    ${r.driver_rating || r.delivery_tags ? `
                        <div style="font-size:0.65rem; color:#0f766e; background:#f0fdfa; border:1px solid #ccfbf1; border-radius:4px; padding:2px 6px; display:inline-flex; align-items:center; gap:4px; margin-top:4px;">
                            🛵 Rider Service: ${r.driver_rating ? '★ ' + r.driver_rating + '/5' : ''}${r.delivery_tags ? ' • ' + escHtml(r.delivery_tags) : ''}
                        </div>
                    ` : ''}
                    ${r.date ? `<div style="font-size:0.62rem; color:#9ca3af; margin-top:0.25rem;">${escHtml(r.date)}</div>` : ''}
                </div>
            </div>
        `;
        const loadProductReviews = page => {
            if (isLoadingMoreReviews) return;
            isLoadingMoreReviews = true;
            if (reviewsMoreButton) {
                reviewsMoreButton.disabled = true;
                reviewsMoreButton.textContent = page === 1 ? 'Loading reviews...' : 'Loading more reviews...';
            }
            fetch('customer_dashboard.php?get_reviews=' + encodeURIComponent(productId) + '&review_page=' + page)
            .then(res => res.json())
            .then(data => {
                if (currentProductId != requestPid) return; // avoid race conditions

                const count = (data && data.count) ? parseInt(data.count) : 0;
                const avg = (data && data.average_rating) ? parseFloat(data.average_rating) : 0;
                const reviews = (data && Array.isArray(data.reviews)) ? data.reviews : [];

                if (count > 0) {
                    const filled = Math.round(avg);
                    reviewStars.innerHTML = `<span title="${avg.toFixed(1)} out of 5 stars">${'★'.repeat(filled)}${'☆'.repeat(5 - filled)}</span> <span style="font-size:0.68rem; color:#6b7280; font-weight:600;">(${count})</span>`;
                    const newReviews = reviews.filter(review => !displayedReviewIds.has(review.review_id));
                    newReviews.forEach(review => displayedReviewIds.add(review.review_id));
                    if (page === 1) reviewsList.innerHTML = '';
                    reviewsList.insertAdjacentHTML('beforeend', newReviews.map(renderReview).join(''));
                    reviewPage = page;
                    if (reviewsMoreButton) {
                        const hasMore = Boolean(data.has_more);
                        reviewsMoreButton.style.display = hasMore ? 'inline-block' : 'none';
                        reviewsMoreButton.textContent = 'View more reviews';
                        reviewsMoreButton.disabled = false;
                        reviewsMoreButton.onclick = () => loadProductReviews(reviewPage + 1);
                    }
                } else {
                    reviewStars.innerHTML = '<span style="color:#9ca3af; font-size:0.68rem; font-weight:500;">No ratings yet</span>';
                    reviewsList.innerHTML = '<div style="color:#6b7280; font-size:0.74rem; font-style:italic; padding:0.4rem 0;">No reviews yet for this product.</div>';
                    if (reviewsMoreButton) reviewsMoreButton.style.display = 'none';
                }
            })
            .catch(() => {
                if (currentProductId != requestPid) return;
                if (page === 1) reviewsList.innerHTML = '<div style="color:#9ca3af; font-size:0.72rem;">Unable to load reviews. Please try again.</div>';
                if (reviewsMoreButton) {
                    reviewsMoreButton.textContent = 'Retry loading reviews';
                    reviewsMoreButton.style.display = 'inline-block';
                    reviewsMoreButton.disabled = false;
                    reviewsMoreButton.onclick = () => loadProductReviews(page);
                }
            })
            .finally(() => {
                isLoadingMoreReviews = false;
                if (reviewsMoreButton && reviewsMoreButton.textContent.startsWith('Loading')) {
                    reviewsMoreButton.disabled = false;
                    reviewsMoreButton.textContent = 'View more reviews';
                }
            });
        };
        loadProductReviews(1);
    }
}

const catModalBgs = {
    'Commercial Feeds': 'radial-gradient(circle at center, #2c5139 0%, #102519 100%)',
    'Retail Feeds': 'radial-gradient(circle at center, #506b32 0%, #1d2a18 100%)',
    'Veterinary': 'radial-gradient(circle at center, #1d4357 0%, #101d2a 100%)',
    'Other Agricultural Products': 'radial-gradient(circle at center, #5a4e2d 0%, #201e16 100%)',
};
function getModalBg(name) {
    return '#fdf5f5'; // Light warm-pink matching the card image background
}

// ── Open Nike-style Product Detail Modal ──
function openAlbum(productId, productName, productDesc, variantCount, category, basePrice, baseImg, baseQuantity = -1) {
    currentProductId = productId;
    currentProductName = productName;
    currentProductCategory = category || '';
    currentProductBaseImg = baseImg || '';
    currentProductBasePrice = parseFloat(basePrice) || 0;
    const productData = _productsMap[productId] || {};
    currentProductWeightKg = Number(productData.weight_kg) || parseWeightKg(productData.unit);
    currentProductStock = Number.isFinite(Number(productData.quantity)) ? Number(productData.quantity) : baseQuantity;
    currentStore = {
        id: productData.merchant_id ? Number(productData.merchant_id) : null,
        name: productData.merchant_name || 'AgriFeeds inventory',
        latitude: productData.merchant_id
            ? (productData.merchant_latitude === null ? null : Number(productData.merchant_latitude))
            : Number(checkoutDeliveryRules.default_store_location.latitude),
        longitude: productData.merchant_id
            ? (productData.merchant_longitude === null ? null : Number(productData.merchant_longitude))
            : Number(checkoutDeliveryRules.default_store_location.longitude),
    };
    selectedVariant = null;
    cartItems = [];
    _detailCurrentIdx = 0;
    _detailVariants = [];
    _detailDesigns = [];
    document.getElementById('pdCategory').textContent = category || 'Feed product';
    document.getElementById('pdProductName').textContent = productName;
    document.getElementById('pdProductDesc').textContent = productDesc || 'Product details will be confirmed by AgriFeeds.';
    populateProductDetailExtras(productId, productName, category, productDesc, baseQuantity);
    if (variantCount > 0) {
        const availability = document.getElementById('pdAvailability');
        if (availability) {
            availability.textContent = 'Checking available options';
            availability.style.color = '#6b7280';
        }
    }
    const priceNum = parseFloat(basePrice || 0);
    document.getElementById('pdBasePrice').textContent = priceNum > 0
        ? '\u20B1' + priceNum.toLocaleString('en-PH', {minimumFractionDigits:2})
        : 'Price on inquiry';

    setDetailMainImage('');
    document.getElementById('pdThumbStrip').innerHTML = '';
    document.getElementById('pdVariantSwatches').style.display = 'none';
    document.getElementById('pdVariantSwatches').innerHTML = '';
    document.getElementById('pdVariantInfo').style.display = 'none';
    document.getElementById('pdZoomHint').style.display = 'none';
    document.getElementById('pdSizesContainer').style.display = 'none';
    document.getElementById('pdSizesGrid').innerHTML = '';
    document.getElementById('pdSelectAllSizes').checked = false;
    updateAddToOrderLabel();
    document.getElementById('pdCartSection').style.display = 'none';
    renderPdInlineCart();
    const orderBtn = document.getElementById('pdOrderNowBtn');
    if (orderBtn) {
        orderBtn.disabled = baseQuantity >= 0 && baseQuantity < 1;
        orderBtn.textContent = orderBtn.disabled ? 'Out of Stock' : 'Order Now';
    }

    document.getElementById('pdImgPanel').style.background = getModalBg(category);
    document.getElementById('productDetailModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    const cb = document.getElementById('chatbot');
    if (cb) cb.style.display = 'none';

    if (variantCount > 0) {
        document.getElementById('pdThumbStrip').innerHTML = '<div style="color:hsl(215 16% 47%);font-size:0.78rem;padding:0.4rem 0;">Loading designs...</div>';
        fetch('customer_dashboard.php?get_variants=' + productId)
            .then(r => r.json())
            .then(variants => {
                renderDetailVariants(variants);
            })
            .catch(() => { document.getElementById('pdThumbStrip').innerHTML = ''; });
    } else if (currentProductBaseImg) {
        // No variants but has a base image — show it as the main image
        setDetailMainImage('../' + currentProductBaseImg);
    }
}

function setDetailMainImage(src) {
    const img = document.getElementById('pdMainImg');
    const ph  = document.getElementById('pdMainImgPlaceholder');
    const zh  = document.getElementById('pdZoomHint');
    if (src) {
        img.src = src; img.style.display = 'block';
        ph.style.display = 'none'; zh.style.display = 'block';
    } else {
        img.style.display = 'none'; img.src = '';
        ph.style.display = 'flex'; zh.style.display = 'none';
    }
}

function openDetailImgFull() {
    const src = document.getElementById('pdMainImg').src;
    if (!src) return;
    document.getElementById('pdViewerImg').src = src;
    document.getElementById('pdImgViewer').style.display = 'flex';
}

function prevDetailVariant() {
    if (_detailDesigns.length < 2) return;
    const currentIndex = _detailDesigns.findIndex(v => getVariantDesignKey(v) === currentDesignKey);
    const previousIndex = (currentIndex - 1 + _detailDesigns.length) % _detailDesigns.length;
    selectDetailVariant(_detailDesigns[previousIndex].variant_id);
}

function nextDetailVariant() {
    if (_detailDesigns.length < 2) return;
    const currentIndex = _detailDesigns.findIndex(v => getVariantDesignKey(v) === currentDesignKey);
    const nextIndex = (currentIndex + 1) % _detailDesigns.length;
    selectDetailVariant(_detailDesigns[nextIndex].variant_id);
}

function getVariantDesignKey(variant) {
    return (variant && variant.image ? variant.image : '') + '|' + (variant && variant.variant_name ? variant.variant_name : '');
}

function renderDetailVariants(variants) {
    _detailVariants = variants;
    const designMap = new Map();
    variants.forEach(v => {
        const designKey = (v.image || '') + '|' + (v.variant_name || '');
        if (!designMap.has(designKey)) designMap.set(designKey, v);
    });
    const designs = Array.from(designMap.values());
    _detailDesigns = designs;
    _detailCurrentIdx = 0;
    currentDesignKey = variants.length ? getVariantDesignKey(variants[0]) : '';
    document.getElementById('pdThumbStrip').style.display = 'flex';
    document.getElementById('pdVariantSwatches').style.display = 'none';
    const prevBtn = document.getElementById('pdNavPrev');
    const nextBtn = document.getElementById('pdNavNext');
    if (!variants.length) {
        document.getElementById('pdThumbStrip').innerHTML = '';
        const availability = document.getElementById('pdAvailability');
        if (availability) {
            const stockDisplay = getStockDisplay(currentProductStock);
            availability.textContent = stockDisplay.label;
            availability.style.color = stockDisplay.color;
        }
        if (prevBtn) prevBtn.style.display = 'none';
        if (nextBtn) nextBtn.style.display = 'none';
        const dotsWrap = document.getElementById('pdDotsWrap');
        if (dotsWrap) { dotsWrap.style.display = 'none'; dotsWrap.innerHTML = ''; }
        return;
    }
    if (prevBtn) prevBtn.style.display = designs.length > 1 ? 'flex' : 'none';
    if (nextBtn) nextBtn.style.display = designs.length > 1 ? 'flex' : 'none';

    // Render slideshow dots
    const dotsWrap = document.getElementById('pdDotsWrap');
    if (dotsWrap) {
        dotsWrap.style.display = designs.length > 1 ? 'flex' : 'none';
        dotsWrap.innerHTML = '';
    }

    // Render thumbnail strip
    let thumbHtml = '';
    designs.forEach(v => {
        const imgSrc = v.image ? '../' + v.image : '';
        const isBase = v.variant_id === 'base';
        const vidAttr = isBase ? "'base'" : v.variant_id;
        const hasSizesForDesign = variants.some(item => getVariantDesignKey(item) === getVariantDesignKey(v) && item.size);
        const thumbAction = hasSizesForDesign ? `selectDetailVariant(${vidAttr})` : `togglePdCartItem(${vidAttr})`;
        thumbHtml += `<div class="pd-thumb" id="pdt-${v.variant_id}" onclick="${thumbAction}" title="${escHtml(v.variant_name)}">`
            + (imgSrc ? `<img src="${escHtml(imgSrc)}" alt="${escHtml(v.variant_name)}">` : '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="hsl(214 32% 40%)" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>')
            + '</div>';
    });
    document.getElementById('pdThumbStrip').innerHTML = thumbHtml;

    // Render Size Buttons outline selectors (if sizes are present in variants)
    const sizesContainer = document.getElementById('pdSizesContainer');
    const sizesGrid = document.getElementById('pdSizesGrid');
    renderAvailableSizes();

    // Render Color / Design Swatches (Mockup Style circle thumbnails)
    const swatchEl = document.getElementById('pdVariantSwatches');
    let sw = '<div style="font-size:0.68rem; font-weight:700; color:rgba(255,255,255,0.5); text-transform:uppercase; letter-spacing:0.5px; margin-bottom:0.5rem;">Select Design</div><div class="pd-color-swatch-wrap">';
    designs.forEach(v => {
        const imgSrc = v.image ? '../' + v.image : '';
        const isBase = v.variant_id === 'base';
        const vidAttr = isBase ? "'base'" : v.variant_id;
        sw += `<div class="pd-color-swatch" id="pds-${v.variant_id}" onclick="togglePdCartItem(${vidAttr})" title="${escHtml(v.variant_name)}"><div class="pd-color-swatch-inner">`
            + (imgSrc ? `<img src="${escHtml(imgSrc)}" alt="${escHtml(v.variant_name)}">` : '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="hsl(214 32% 40%)" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>')
            + `</div>`
            + '</div>';
    });
    sw += '</div>';
    swatchEl.innerHTML = '';
    swatchEl.style.display = 'none';

    // Show inline cart section
    const pdCart = document.getElementById('pdCartSection');
    if (pdCart) pdCart.style.display = 'block';

    // Reset inline cart for this product
    cartItems = [];
    renderPdInlineCart();

    const initialVariant = variants.find(v => parseInt(v.quantity) > 0) || variants[0];
    selectDetailVariant(initialVariant.variant_id);
}

function renderAvailableSizes() {
    const sizesContainer = document.getElementById('pdSizesContainer');
    const sizesGrid = document.getElementById('pdSizesGrid');
    const designVariants = _detailVariants.filter(v => getVariantDesignKey(v) === currentDesignKey);
    const uniqueSizes = [...new Set(designVariants.map(v => v.size).filter(Boolean))];
    if (!uniqueSizes.length) {
        sizesContainer.style.display = 'none';
        sizesGrid.innerHTML = '';
        return;
    }
    sizesContainer.style.display = 'block';
    sizesGrid.innerHTML = uniqueSizes.map(size => {
        const match = designVariants.find(v => v.size === size);
        const stock = parseInt(match.quantity);
        const unavailable = Number.isFinite(stock) && stock <= 0;
        const vidAttr = match.variant_id === 'base' ? "'base'" : match.variant_id;
        return `<button class="pd-size-btn${unavailable ? ' disabled' : ''}" id="pdsz-${size}" ${unavailable ? 'disabled' : `onclick="event.stopPropagation();selectDetailVariant(${vidAttr});document.getElementById('pdSelectAllSizes').checked=false"`}>${size.toUpperCase()}</button>`;
    }).join('');
    updateAddToOrderLabel();
}

function updateAddToOrderLabel() {
    const button = document.getElementById('pdAddToOrderBtn');
    if (!button) return;
    button.textContent = document.getElementById('pdSelectAllSizes')?.checked ? 'Add All Sizes to Order' : 'Add to Order';
}

function toggleSelectAllSizes(checked) {
    document.querySelectorAll('#pdSizesGrid .pd-size-btn:not(:disabled)').forEach(button => button.classList.toggle('active', checked));
    updateAddToOrderLabel();
}

function addSelectedSizesToOrder() {
    const selectAll = document.getElementById('pdSelectAllSizes')?.checked;
    const designVariants = _detailVariants.filter(v => getVariantDesignKey(v) === currentDesignKey && parseInt(v.quantity) > 0);
    const variantsToAdd = selectAll ? designVariants : (selectedVariant ? [_detailVariants.find(v => v.variant_id == selectedVariant.id)] : []);
    variantsToAdd.filter(Boolean).forEach(v => {
        const existing = cartItems.find(item => item.variant && item.variant.id == v.variant_id);
        if (!existing) {
            cartItems.push({ variant: { id: v.variant_id, name: v.variant_name, size: v.size || '', price: getVariantPrice(v), img: v.image ? '../' + v.image : '', designKey: getVariantDesignKey(v), weightKg: getVariantWeightKg(v), stock: Number(v.quantity) }, qty: 1 });
        }
    });
    renderPdInlineCart();
    const button = document.getElementById('pdOrderNowBtn');
    if (button) button.textContent = cartItems.length ? `Order Now (${cartItems.length} item${cartItems.length > 1 ? 's' : ''})` : 'Order Now';
}

function selectDetailVariant(variantId) {
    const v = _detailVariants.find(x => x.variant_id == variantId);
    if (!v) return;
    const idx = _detailVariants.indexOf(v);
    if (idx >= 0) _detailCurrentIdx = idx;
    const imgSrc = v.image ? '../' + v.image : '';
    const isBase = v.variant_id === 'base';
    currentDesignKey = getVariantDesignKey(v);
    selectedVariant = { id: isBase ? null : v.variant_id, name: v.variant_name, size: v.size || '', price: getVariantPrice(v), img: imgSrc, designKey: getVariantDesignKey(v) };
    const availability = document.getElementById('pdAvailability');
    if (availability && v.quantity !== null && v.quantity !== undefined) {
        const stockDisplay = getStockDisplay(v.quantity);
        availability.textContent = stockDisplay.label;
        availability.style.color = stockDisplay.color;
    }

    renderAvailableSizes();
    setDetailMainImage(imgSrc);

    // Determine accent color dynamically based on variant name
    let accentHex = '#ff6b35';
    let accentRgb = '255, 107, 53';
    const colorMap = {
        'white':  { hex: '#ffffff', rgb: '255, 255, 255' },
        'black':  { hex: '#333333', rgb: '51, 51, 51' },
        'violet': { hex: '#a78bfa', rgb: '167, 139, 250' }, // brighter violet for dark background readability
        'purple': { hex: '#c084fc', rgb: '192, 132, 252' },
        'blue':   { hex: '#60a5fa', rgb: '96, 165, 250' },
        'red':    { hex: '#f87171', rgb: '248, 113, 113' },
        'orange': { hex: '#ff6b35', rgb: '255, 107, 53' },
        'green':  { hex: '#34d399', rgb: '52, 211, 153' },
        'yellow': { hex: '#fbbf24', rgb: '251, 191, 36' },
        'grey':   { hex: '#9ca3af', rgb: '156, 163, 175' },
        'gray':   { hex: '#9ca3af', rgb: '156, 163, 175' }
    };
    const nameLower = v.variant_name.toLowerCase();
    for (const [key, colors] of Object.entries(colorMap)) {
        if (nameLower.includes(key)) {
            accentHex = colors.hex;
            accentRgb = colors.rgb;
            break;
        }
    }
    const modalEl = document.getElementById('productDetailModal');
    if (modalEl) {
        modalEl.style.setProperty('--pd-accent', accentHex);
        modalEl.style.setProperty('--pd-accent-rgb', accentRgb);
    }

    // Update dots styling dynamically
    document.querySelectorAll('.pd-dot').forEach(el => {
        el.style.background = 'rgba(255,255,255,0.3)';
        el.style.width = '6px';
        el.style.borderRadius = '50%';
    });
    const activeDot = document.getElementById('pdd-' + variantId);
    if (activeDot) {
        activeDot.style.background = 'var(--pd-accent)';
        activeDot.style.width = '14px'; // Stretched pill look
        activeDot.style.borderRadius = '10px';
    }

    // Update thumbs
    document.querySelectorAll('.pd-thumb').forEach(el => el.classList.remove('active'));
    const th = document.getElementById('pdt-' + variantId);
    if (th) th.classList.add('active');

    // Update swatches
    document.querySelectorAll('.pd-color-swatch').forEach(el => el.classList.remove('active'));
    const sw = document.getElementById('pds-' + variantId);
    if (sw) sw.classList.add('active');

    // Update size buttons
    document.querySelectorAll('.pd-size-btn').forEach(el => el.classList.remove('active'));
    if (v.size) {
        const sz = document.getElementById('pdsz-' + v.size);
        if (sz) sz.classList.add('active');
    }

    // Update metadata info label
    const infoEl = document.getElementById('pdVariantInfo');
    const pn = getVariantPrice(v);
    const qty = v.quantity !== null && v.quantity !== undefined ? parseInt(v.quantity) : null;
    let info = `<strong style="color:#fff">${escHtml(v.variant_name)}</strong>`;
    if (v.size) info += `<span style="color:rgba(255,255,255,0.4)"> &middot; Size: ${escHtml(v.size.toUpperCase())}</span>`;
    if (qty !== null) {
        const stockDisplay = getStockDisplay(qty);
        info += `<span style="color:${stockDisplay.color}; font-weight:600;"> &middot; ${stockDisplay.label}</span>`;
    }
    infoEl.innerHTML = info;
    infoEl.style.display = 'block';

    // Update base price
    if (pn > 0) {
        document.getElementById('pdBasePrice').textContent = '\u20B1' + pn.toLocaleString('en-PH',{minimumFractionDigits:2});
    }
}

// Toggle a variant in/out of the inline cart inside the detail modal
function togglePdCartItem(variantId) {
    const isBase = variantId === 'base';
    const matchId = isBase ? null : variantId;
    const idx = cartItems.findIndex(ci => ci.variant && ci.variant.id == matchId);
    if (idx >= 0) {
        cartItems.splice(idx, 1);
        const sw = document.getElementById('pds-' + variantId);
        if (sw) sw.classList.remove('active');
    } else {
        const v = _detailVariants.find(x => x.variant_id == variantId);
        if (!v) return;
        const imgSrc = v.image ? '../' + v.image : '';
        cartItems.push({ variant: { id: isBase ? null : v.variant_id, name: v.variant_name, size: v.size || '', price: getVariantPrice(v), img: imgSrc, designKey: getVariantDesignKey(v), weightKg: getVariantWeightKg(v), stock: Number(v.quantity) }, qty: 1 });
        const sw = document.getElementById('pds-' + variantId);
        if (sw) sw.classList.add('active');
    }
    renderPdInlineCart();
    const btn = document.getElementById('pdOrderNowBtn');
    if (btn) btn.textContent = cartItems.length > 0
        ? `Order Now (${cartItems.length} item${cartItems.length > 1 ? 's' : ''})`
        : 'Order Now';
}

function renderPdInlineCart() {
    const el = document.getElementById('pdInlineCart');
    if (!el) return;
    if (!cartItems.length) {
        el.innerHTML = '<div style="color:#888888;font-size:0.72rem;padding:0.25rem 0;">Tap a design above to add to order</div>';
        return;
    }
    let html = '';
    cartItems.forEach((ci, idx) => {
        const v = ci.variant;
        const imgHtml = v && v.img
            ? `<img src="${escHtml(v.img)}" style="width:30px;height:30px;object-fit:cover;border-radius:5px;flex-shrink:0;border:1px solid rgba(0,0,0,0.08);">`
            : `<div style="width:30px;height:30px;border-radius:5px;background:#f5f5f5;flex-shrink:0;"></div>`;
        const pn = parseFloat(v ? v.price : 0);
        const meta = [v && v.size ? v.size.toUpperCase() : '', pn > 0 ? '\u20b1'+pn.toLocaleString('en-PH',{minimumFractionDigits:2}) : ''].filter(Boolean).join(' \u00b7 ');
        html += `<div style="display:flex;align-items:center;gap:0.45rem;padding:0.3rem 0;border-bottom:1px solid rgba(0,0,0,0.06);">
            ${imgHtml}
            <div style="flex:1;min-width:0;">
                <div style="font-size:0.72rem;font-weight:700;color:#111111;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escHtml(v ? v.name : 'Item')}</div>
                ${meta ? `<div style="font-size:0.6rem;color:#666666;">${meta}</div>` : ''}
            </div>
            <div style="display:flex;align-items:center;gap:2px;flex-shrink:0;">
                <button onclick="pdCartQty(${idx},-1)" style="width:18px;height:18px;border-radius:3px;border:1px solid rgba(0,0,0,0.15);background:transparent;color:#111111;font-size:0.75rem;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0;line-height:1;">-</button>
                <input type="number" id="pdc-qty-${idx}" value="${ci.qty}" min="1" onchange="pdCartSetQty(${idx},this.value)" oninput="pdCartSetQty(${idx},this.value)" style="width:36px;height:20px;border:1px solid rgba(0,0,0,0.15);border-radius:3px;text-align:center;font-size:0.65rem;font-weight:700;color:#111111;background:transparent;outline:none;padding:0;">
                <button onclick="pdCartQty(${idx},1)" style="width:18px;height:18px;border-radius:3px;border:1px solid rgba(0,0,0,0.15);background:transparent;color:#111111;font-size:0.75rem;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0;line-height:1;">+</button>
            </div>
            <button onclick="pdCartRemove(${idx})" style="background:none;border:none;color:#999999;font-size:0.9rem;cursor:pointer;flex-shrink:0;padding:1px;" onmouseover="this.style.color='#ef4444'" onmouseout="this.style.color='#999999'">&times;</button>
        </div>`;
    });
    el.innerHTML = html;
}

function pdCartQty(idx, delta) {
    if (!cartItems[idx]) return;
    const el = document.getElementById('pdc-qty-' + idx);
    const cur = el ? (parseInt(el.value) || 1) : cartItems[idx].qty;
    cartItems[idx].qty = Math.max(1, cur + delta);
    if (el) el.value = cartItems[idx].qty;
}

function pdCartSetQty(idx, val) {
    if (!cartItems[idx]) return;
    const n = parseInt(val);
    cartItems[idx].qty = isNaN(n) || n < 1 ? 1 : n;
}

function pdCartRemove(idx) {
    if (!cartItems[idx]) return;
    const vid = cartItems[idx].variant && cartItems[idx].variant.id;
    const sw = document.getElementById('pds-' + (vid === null ? 'base' : vid));
    if (sw) sw.classList.remove('active');
    cartItems.splice(idx, 1);
    renderPdInlineCart();
    const btn = document.getElementById('pdOrderNowBtn');
    if (btn) btn.textContent = cartItems.length > 0
        ? `Order Now (${cartItems.length} item${cartItems.length > 1 ? 's' : ''})`
        : 'Order Now';
}

function closeProductDetail() {
    document.getElementById('productDetailModal').style.display = 'none';
    document.body.style.overflow = '';
    const cb = document.getElementById('chatbot');
    if (cb) cb.style.display = '';
}

function addToBag() {
    // Sync qty inputs from inline cart
    cartItems.forEach((ci, idx) => {
        const el = document.getElementById('pdc-qty-' + idx);
        if (el) { const n = parseInt(el.value); if (!isNaN(n) && n >= 1) ci.qty = n; }
    });

    if (!cartItems.length) {
        if (_detailVariants.length > 0) {
            showToast('No Product Options Added', 'Select an available product option, then tap Add to Order before continuing.', 'error');
            return;
        }

        cartItems = [{
            variant: {
                id: null,
                name: currentProductName,
                size: '',
                price: currentProductBasePrice,
                img: currentProductBaseImg ? '../' + currentProductBaseImg : '',
                weightKg: currentProductWeightKg || Number(checkoutDeliveryRules.default_item_weight_kg),
                stock: currentProductStock,
            },
            qty: 1
        }];
    }

    closeProductDetail();

    document.getElementById('modalProductMeta').textContent = currentProductCategory || 'Feed product';
    document.getElementById('checkoutGcashRef').value = '';
    document.getElementById('checkoutAmount').value = '';
    currentPaymentType = 'down';
    const paymentTypeInput = document.querySelector('input[name="payment_type"][value="down"]');
    if (paymentTypeInput) paymentTypeInput.checked = true;
    document.getElementById('checkoutDownPayment').disabled = false;
    document.getElementById('checkoutDownPayment').value = '';
    document.getElementById('checkoutGcashRefInput').value = '';
    document.getElementById('bankTransferReference').value = '';
    document.getElementById('bankTransferProof').value = '';
    document.getElementById('bankTransferReferenceError').textContent = '';
    document.getElementById('bankTransferProofError').textContent = '';
    renderBankTransferProofPreview(null);
    document.getElementById('checkoutDeliveryLatitude').value = '';
    document.getElementById('checkoutDeliveryLongitude').value = '';
    document.getElementById('checkoutLocationStatus').textContent = 'Set and confirm a map pin inside Toril and nearby service areas.';
    document.getElementById('checkoutDeliveryBarangay').value = checkoutAccountProfile.barangay || '';
    document.getElementById('checkoutStreetPurok').value = checkoutAccountProfile.street || '';
    document.getElementById('checkoutDeliveryLandmark').value = checkoutAccountProfile.landmark || '';
    document.getElementById('checkoutContactName').value = [checkoutAccountProfile.first_name, checkoutAccountProfile.last_name].filter(Boolean).join(' ');
    document.getElementById('checkoutContactPhone').value = checkoutAccountProfile.phone || '';
    document.getElementById('checkoutAddressEditError').textContent = '';
    document.getElementById('checkoutDeliveryEditor').style.display = 'none';
    document.getElementById('checkoutScheduledSlot').value = '';
    document.getElementById('checkoutRiderNotes').value = '';
    document.getElementById('checkoutInlineError').textContent = '';
    document.getElementById('checkoutDeliveryFields').style.display = 'block';
    document.getElementById('checkoutMapFields').style.display = 'block';
    document.getElementById('checkoutFulfillmentSummary').textContent = 'Delivery by AgriFeeds';
    checkoutPinCandidate = null;
    checkoutPinConfirmed = false;
    checkoutPinInServiceArea = false;
    if (checkoutPinMarker) {
        checkoutMap.removeLayer(checkoutPinMarker);
        checkoutPinMarker = null;
    }
    document.getElementById('checkoutPaymentMode').value = 'Cash on Delivery (COD)';
    updatePaymentMethodOptions();

    document.getElementById('checkoutModal').style.display = 'flex';
    checkoutLastFocusedElement = document.activeElement;
    document.getElementById('checkoutModal').setAttribute('aria-hidden', 'false');
    document.querySelector('#checkoutModal .co-close-btn').focus();
    document.body.style.overflow = 'hidden';
    goToStep(2);
    initializeDeliveryMap();
    if (checkoutAccountProfile.latitude !== null && checkoutAccountProfile.latitude !== ''
        && checkoutAccountProfile.longitude !== null && checkoutAccountProfile.longitude !== ''
        && Number.isFinite(Number(checkoutAccountProfile.latitude))
        && Number.isFinite(Number(checkoutAccountProfile.longitude))) {
        setDashboardPin(Number(checkoutAccountProfile.latitude), Number(checkoutAccountProfile.longitude), true);
    }
    renderCheckoutDeliveryCard();
    if (!checkoutAccountHasCompleteDeliveryDetails()) toggleCheckoutAddressEditor(true);
    if (isEmbeddedShopCheckout) {
        window.parent.postMessage({ type: 'customer-shop-checkout-ready' }, window.location.origin);
    }
}

function inquireProduct() {
    closeProductDetail();
    window.location.href = 'customer_messages.php?inquire=' + encodeURIComponent(currentProductName);
}

function quickOrder(productId, productName, productDesc, category, basePrice, baseImg) {
    currentProductId = productId;
    currentProductName = productName;
    currentProductCategory = category || '';
    currentProductBaseImg = baseImg || '';
    currentProductBasePrice = parseFloat(basePrice) || 0;
    const productData = _productsMap[productId] || {};
    currentProductWeightKg = Number(productData.weight_kg) || parseWeightKg(productData.unit);
    currentProductStock = productData.quantity === undefined ? null : Number(productData.quantity);
    currentStore = {
        id: productData.merchant_id ? Number(productData.merchant_id) : null,
        name: productData.merchant_name || 'AgriFeeds inventory',
        latitude: productData.merchant_id
            ? (productData.merchant_latitude === null ? null : Number(productData.merchant_latitude))
            : Number(checkoutDeliveryRules.default_store_location.latitude),
        longitude: productData.merchant_id
            ? (productData.merchant_longitude === null ? null : Number(productData.merchant_longitude))
            : Number(checkoutDeliveryRules.default_store_location.longitude),
    };
    selectedVariant = null;
    cartItems = [];
    _detailCurrentIdx = 0;
    _detailVariants = [];

    const descEl = document.getElementById('pdProductDesc');
    if (descEl) descEl.textContent = productDesc || 'Product details will be confirmed by AgriFeeds.';

    addToBag();
}

function renderCheckoutVariants(variants) {
    if (!variants.length) {
        document.getElementById('variantGrid').innerHTML = '<div style="text-align:center;padding:0.5rem 0;color:rgba(255,255,255,0.4);font-size:0.72rem;">No variants available.</div>';
        return;
    }
    let html = '<div style="font-size:0.62rem;font-weight:600;color:rgba(255,255,255,0.35);margin-bottom:0.35rem;">Tap to select variants for your order</div><div class="album-grid">';
    variants.forEach(v => {
        const imgSrc = v.image ? '../' + v.image : '';
        const price = getVariantPrice(v);
        const priceStr = price > 0 ? '&#8369;' + price.toLocaleString('en-PH', {minimumFractionDigits:2,maximumFractionDigits:2}) : '';
        const isBase = v.variant_id === 'base';
        const vidMatch = isBase ? null : v.variant_id;
        const inCart = cartItems.some(ci => ci.variant && ci.variant.id == vidMatch);
        const cartItem = cartItems.find(ci => ci.variant && ci.variant.id == vidMatch);
        const vidAttr = isBase ? "'base'" : v.variant_id;
        const qtyStepperHtml = inCart ? `<div onclick="event.stopPropagation()" style="display:flex;align-items:center;justify-content:center;gap:1px;padding:2px 3px 3px;border-top:1px solid rgba(255,255,255,0.06);background:rgba(255,255,255,0.03);">
            <button onclick="event.stopPropagation();setCartQtyByVid(${vidAttr},-1)" style="width:16px;height:16px;border-radius:3px;border:1px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.05);color:#fff;cursor:pointer;font-size:0.72rem;display:flex;align-items:center;justify-content:center;line-height:1;padding:0;flex-shrink:0;">-</button>
            <input type="number" id="vcard-qty-${v.variant_id}" value="${cartItem.qty}" min="1" onclick="event.stopPropagation()" onchange="setCartQtyInputByVid(${vidAttr},this.value)" oninput="setCartQtyInputByVid(${vidAttr},this.value)" style="width:36px;height:16px;border:1px solid rgba(255,255,255,0.1);border-radius:3px;text-align:center;font-size:0.62rem;font-weight:700;color:#fff;background:rgba(255,255,255,0.04);outline:none;padding:0;">
            <button onclick="event.stopPropagation();setCartQtyByVid(${vidAttr},1)" style="width:16px;height:16px;border-radius:3px;border:1px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.05);color:#fff;cursor:pointer;font-size:0.72rem;display:flex;align-items:center;justify-content:center;line-height:1;padding:0;flex-shrink:0;">+</button>
        </div>` : '';
        html += `<div class="variant-card${inCart ? ' selected' : ''}" id="vc-${v.variant_id}" onclick="toggleCartItem(${vidAttr})">
            <div style="position:relative;">
                <div class="v-img">${imgSrc ? `<img src="${escHtml(imgSrc)}" alt="${escHtml(v.variant_name)}">` : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>'}</div>
                <div class="v-check"><svg width="8" height="8" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3"><polyline points="20,6 9,17 4,12"/></svg></div>
            </div>
            <div class="v-info">
                <div class="v-name">${escHtml(v.variant_name)}</div>
                ${v.size ? `<div class="v-size">${escHtml(v.size)}</div>` : ''}
                ${priceStr ? `<div class="v-price">${priceStr}</div>` : ''}
            </div>
            ${qtyStepperHtml}
        </div>`;
    });
    html += '</div>';
    document.getElementById('variantGrid').innerHTML = html;
}

function toggleCartItem(variantId) {
    const isBase = variantId === 'base';
    const matchId = isBase ? null : variantId;
    const idx = cartItems.findIndex(ci => ci.variant && ci.variant.id == matchId);
    if (idx >= 0) {
        cartItems.splice(idx, 1);
    } else {
        const v = _detailVariants.find(x => x.variant_id == variantId);
        if (!v) return;
        const imgSrc = v.image ? '../' + v.image : '';
        cartItems.push({ variant: { id: isBase ? null : v.variant_id, name: v.variant_name, size: v.size || '', price: getVariantPrice(v), img: imgSrc, weightKg: getVariantWeightKg(v), stock: Number(v.quantity) }, qty: 1 });
    }
    renderCheckoutVariants(_detailVariants);
    renderCartList();
}

function setCartItemQty(idx, val) {
    if (!cartItems[idx]) return;
    const n = parseInt(val);
    const stock = getItemStock(cartItems[idx]);
    cartItems[idx].qty = Math.min(1000, Number.isFinite(stock) && stock > 0 ? stock : 1000, isNaN(n) || n < 1 ? 1 : n);
    // Only re-render the variant grid badges (qty input is already live)
    if (_detailVariants.length) renderCheckoutVariants(_detailVariants);
    if (currentStep === 2) renderCheckoutSummary();
    else updateCheckoutDetails();
}

function setCartItemQtyByIdx(idx, delta) {
    if (!cartItems[idx]) return;
    const input = document.getElementById('cart-qty-' + idx);
    const current = input ? parseInt(input.value) || 1 : cartItems[idx].qty;
    const stock = getItemStock(cartItems[idx]);
    cartItems[idx].qty = Math.min(Number.isFinite(stock) && stock > 0 ? stock : 1000, Math.max(1, current + delta));
    if (input) input.value = cartItems[idx].qty;
    if (_detailVariants.length) renderCheckoutVariants(_detailVariants);
    updateCheckoutDetails();
}

function setCartQtyByVid(variantId, delta) {
    const matchId = variantId === 'base' ? null : variantId;
    const item = cartItems.find(ci => ci.variant && ci.variant.id == matchId);
    if (!item) return;
    const elId = variantId === 'base' ? 'vcard-qty-base' : 'vcard-qty-' + variantId;
    const el = document.getElementById(elId);
    const cur = el ? (parseInt(el.value) || 1) : item.qty;
    const stock = getItemStock(item);
    item.qty = Math.min(Number.isFinite(stock) && stock > 0 ? stock : 1000, Math.max(1, cur + delta));
    if (el) el.value = item.qty;
    // update cart list badge
    const idx = cartItems.indexOf(item);
    const cqEl = document.getElementById('cart-qty-' + idx);
    if (cqEl) cqEl.value = item.qty;
    updateCheckoutDetails();
}

function setCartQtyInputByVid(variantId, val) {
    const matchId = variantId === 'base' ? null : variantId;
    const item = cartItems.find(ci => ci.variant && ci.variant.id == matchId);
    if (!item) return;
    const n = parseInt(val);
    const stock = getItemStock(item);
    item.qty = Math.min(Number.isFinite(stock) && stock > 0 ? stock : 1000, isNaN(n) || n < 1 ? 1 : n);
    const idx = cartItems.indexOf(item);
    const cqEl = document.getElementById('cart-qty-' + idx);
    if (cqEl) cqEl.value = item.qty;
    updateCheckoutDetails();
}

function removeFromCartByIdx(idx) {
    cartItems.splice(idx, 1);
    if (_detailVariants.length) renderCheckoutVariants(_detailVariants);
    renderCartList();
}

function renderCartList() {
    const cl = document.getElementById('cartList');
    if (!cl) return;

    if (!cartItems.length) {
        cl.innerHTML = '<div style="color:rgba(255,255,255,0.35);font-size:0.72rem;padding:0.3rem 0;">No items yet — select a variant above.</div>';
        return;
    }

    let html = '';
    cartItems.forEach((ci, idx) => {
        const v = ci.variant;
        const imgHtml = v && v.img
            ? `<img src="${escHtml(v.img)}" style="width:36px;height:36px;object-fit:cover;border-radius:6px;flex-shrink:0;border:1px solid rgba(255,255,255,0.08);">`
            : `<div style="width:36px;height:36px;border-radius:6px;background:rgba(255,255,255,0.04);display:flex;align-items:center;justify-content:center;flex-shrink:0;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></div>`;
        const pn = parseFloat(v ? v.price : 0);
        const priceStr = pn > 0 ? '\u20b1' + pn.toLocaleString('en-PH', {minimumFractionDigits:2}) : '';
        const sizeStr  = v && v.size ? escHtml(v.size) : '';
        const meta = [sizeStr, priceStr].filter(Boolean).join(' \u00b7 ');
        html += `<div style="display:flex;align-items:center;gap:0.5rem;padding:0.4rem 0;border-bottom:1px solid rgba(255,255,255,0.05);">
            ${imgHtml}
            <div style="flex:1;min-width:0;">
                <div style="font-size:0.75rem;font-weight:700;color:#fff;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escHtml(v ? v.name : 'Default option')}</div>
                ${meta ? `<div style="font-size:0.62rem;color:rgba(255,255,255,0.45);margin-top:1px;">${meta}</div>` : ''}
            </div>
            <div style="display:flex;align-items:center;gap:2px;flex-shrink:0;">
                <button onclick="setCartItemQtyByIdx(${idx},-1)" style="width:20px;height:20px;border-radius:4px;border:1px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.05);color:#fff;font-size:0.78rem;cursor:pointer;display:flex;align-items:center;justify-content:center;font-weight:700;padding:0;line-height:1;">-</button>
                <input type="number" id="cart-qty-${idx}" value="${ci.qty}" min="1" onchange="setCartItemQty(${idx},this.value)" oninput="setCartItemQty(${idx},this.value)" style="width:40px;height:22px;border:1px solid rgba(255,255,255,0.1);border-radius:4px;text-align:center;font-size:0.72rem;font-weight:700;color:#fff;background:rgba(255,255,255,0.04);outline:none;padding:0;" onfocus="this.style.borderColor='#ff6b35'" onblur="this.style.borderColor='rgba(255,255,255,0.1)'">
                <button onclick="setCartItemQtyByIdx(${idx},1)" style="width:20px;height:20px;border-radius:4px;border:1px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.05);color:#fff;font-size:0.78rem;cursor:pointer;display:flex;align-items:center;justify-content:center;font-weight:700;padding:0;line-height:1;">+</button>
            </div>
            <button onclick="removeFromCartByIdx(${idx})" style="background:none;border:none;color:rgba(255,255,255,0.35);font-size:1rem;cursor:pointer;flex-shrink:0;padding:2px;line-height:1;transition:color 0.15s;" title="Remove" onmouseover="this.style.color='#ef4444'" onmouseout="this.style.color='rgba(255,255,255,0.35)'">&times;</button>
        </div>`;
    });
    cl.innerHTML = html;
    updateCheckoutDetails();
}

function closeCheckout() {
    document.getElementById('checkoutModal').style.display = 'none';
    document.getElementById('checkoutModal').setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    selectedVariant = null;
    cartItems = [];
    _detailVariants = [];
    _detailDesigns = [];
    currentStep = 1;
    if (checkoutLastFocusedElement && typeof checkoutLastFocusedElement.focus === 'function') {
        checkoutLastFocusedElement.focus();
    }
    if (isEmbeddedShopCheckout) {
        window.parent.postMessage({ type: 'customer-shop-checkout-close' }, window.location.origin);
    }
}

// ── Back to product detail modal (from checkout steps) ──
function backToProductDetail() {
    if (isEmbeddedShopCheckout) {
        closeCheckout();
        return;
    }
    document.getElementById('checkoutModal').style.display = 'none';
    document.getElementById('checkoutModal').setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    // Re-open the product detail modal if there is a current product
    if (currentProductId) {
        const pd = document.getElementById('productDetailModal');
        if (pd) pd.style.display = 'flex';
    }
}

document.getElementById('checkoutModal').addEventListener('click', function(e) {
    if (e.target === this) closeCheckout();
});

// ── Step Navigation ──
function setStep(n) {
    currentStep = n;
    [1,2,3].forEach(i => {
        document.getElementById('checkout-step' + i).style.display = (i === n) ? 'block' : 'none';
    });
    document.getElementById('checkout-success').style.display = 'none';

    [1,2,3].forEach(i => {
        const el = document.getElementById('si-' + i);
        el.classList.remove('active', 'done');
        if (i < n) el.classList.add('done');
        else if (i === n) el.classList.add('active');
    });
    ['12','23'].forEach(key => {
        document.getElementById('sl-' + key).classList.toggle('done', n > parseInt(key[0]));
    });
    if (n === 2) {
        initializeDeliveryMap();
        window.setTimeout(() => checkoutMap?.invalidateSize(), 50);
    }
}

function syncCartQtys() {
    cartItems.forEach((ci, idx) => {
        // Sync from variant card input first (takes priority)
        if (ci.variant) {
            const vel = document.getElementById('vcard-qty-' + ci.variant.id);
            if (vel) { const n = parseInt(vel.value); if (!isNaN(n) && n >= 1) ci.qty = n; }
        }
        // Then sync from cart list input
        const el = document.getElementById('cart-qty-' + idx);
        if (el) {
            const n = parseInt(el.value);
            if (!isNaN(n) && n >= 1) ci.qty = n;
        }
    });
}

function goToStep(n) {
    if (n === 2) {
        syncCartQtys();
        if (!cartItems.length) {
            showToast('Empty Cart', 'Please add at least one variant to your order.', 'error');
            return;
        }
        renderCheckoutSummary();
    }
    if (n === 3) {
        if (!validateCheckoutDetails()) {
            document.getElementById('checkoutInlineError').scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        updatePaymentSummary();
    }
    setStep(n);
}

function setPaymentType(type) {
    currentPaymentType = 'down';
    const help = document.getElementById('paymentOptionHelp');
    if (help) help.textContent = 'Enter the full payment amount and reference number. Staff will verify the payment before order confirmation.';
    updatePaymentSummary();
}

function updatePaymentSummary() {
    const subtotal = getCheckoutSubtotal();
    const deliveryPricing = calculateDashboardDeliveryPricing(subtotal);
    const deliveryFee = deliveryPricing ? deliveryPricing.baseFee + deliveryPricing.weightSurcharge : null;
    const deliveryDiscount = deliveryPricing ? deliveryPricing.deliveryDiscount : 0;
    const total = deliveryPricing
        ? Math.round((subtotal + deliveryPricing.deliveryFee) * 100) / 100
        : subtotal;
    const paymentMode = document.getElementById('checkoutPaymentMode').value;
    const isManualPayment = paymentMode === 'GCash' || paymentMode === 'Bank Transfer';
    const isCod = paymentMode === 'Cash on Delivery (COD)';
    const paymentDue = isManualPayment ? total : isCod ? 0 : total;
    const balance = isCod ? 0 : isManualPayment ? 0 : 0;

    document.getElementById('step3ProductSubtotal').textContent = '\u20b1' + subtotal.toLocaleString('en-PH', {minimumFractionDigits:2});
    document.getElementById('step3DeliveryFee').textContent = deliveryFee === null ? '—' : '\u20b1' + deliveryFee.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('step3Discount').textContent = '\u20b1' + deliveryDiscount.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('step3Total').textContent = '\u20b1' + total.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('step3PaymentRate').textContent = !isManualPayment ? 'Not applicable' : 'Full payment';
    document.getElementById('step3PaymentDueLabel').textContent = isCod ? 'Payable on Delivery' : 'Amount to Pay Now';
    document.getElementById('step3PaymentDue').textContent = '\u20b1' + paymentDue.toLocaleString('en-PH', {minimumFractionDigits:2});
    document.getElementById('step3BalanceLabel').textContent = isCod ? 'Balance Due on Delivery' : 'Remaining Balance';
    document.getElementById('step3Balance').textContent = '\u20b1' + balance.toLocaleString('en-PH', {minimumFractionDigits:2});
    document.getElementById('checkoutDownPayment').value = isManualPayment ? total.toFixed(2) : '0.00';
    document.getElementById('bankTransferAmount').value = total.toFixed(2);
    const bankDeadline = new Date(Date.now() + Number(window.bankTransferCheckoutConfig.deadlineHours) * 60 * 60 * 1000);
    document.getElementById('bankTransferDeadline').textContent =
        `Pay before ${bankDeadline.toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' })}.`;
    document.getElementById('checkoutPaymentNote').textContent = isCod
        ? 'Cash on Delivery is payable when the order is delivered. No payment is required before order confirmation.'
        : isManualPayment
            ? 'Please complete the payment and enter the payment reference. Staff will verify it before confirming the order.'
            : 'Please complete the payment and reference details.';
    document.getElementById('checkoutAmount').value = isManualPayment ? total.toFixed(2) : '0.00';
    if (deliveryPricing) {
        document.getElementById('checkoutDeliveryEstimate').textContent =
            `Estimated straight-line distance from ${currentStore.name}: ${deliveryPricing.distanceKm.toFixed(2)} km · Estimated delivery: within ${checkoutDeliveryRules.estimated_delivery_hours} hours of the selected slot.`;
    } else {
        document.getElementById('checkoutDeliveryEstimate').textContent = 'Confirm an in-area pin and ensure the partner store has delivery coordinates.';
    }
}

function calculateDashboardDeliveryPricing(subtotal) {
    const latitude = checkoutPinCandidate?.latitude ?? Number(document.getElementById('checkoutDeliveryLatitude').value);
    const longitude = checkoutPinCandidate?.longitude ?? Number(document.getElementById('checkoutDeliveryLongitude').value);
    if (!checkoutPinInServiceArea
        || !Number.isFinite(latitude) || !Number.isFinite(longitude)
        || !Number.isFinite(currentStore.latitude) || Math.abs(currentStore.latitude) > 90
        || !Number.isFinite(currentStore.longitude) || Math.abs(currentStore.longitude) > 180) {
        return null;
    }
    const distanceKm = haversineDistanceKm(currentStore.latitude, currentStore.longitude, latitude, longitude);
    const weightKg = cartItems.reduce((sum, item) => sum + getItemWeightKg(item) * item.qty, 0);
    const tiers = checkoutDeliveryRules.distance_tiers;
    const lastTier = tiers[tiers.length - 1];
    let baseFee = Number(lastTier.fee) + Math.max(0, distanceKm - Number(lastTier.max_km)) * Number(checkoutDeliveryRules.over_20_per_km);
    const tier = tiers.find(item => distanceKm <= Number(item.max_km));
    if (tier) baseFee = Number(tier.fee);
    const weightSurcharge = Math.max(0, weightKg - Number(checkoutDeliveryRules.heavy_order_threshold_kg))
        * Number(checkoutDeliveryRules.heavy_order_surcharge_per_kg);
    const rawFee = Math.round((baseFee + weightSurcharge) * 100) / 100;
    const deliveryDiscount = subtotal >= Number(checkoutDeliveryRules.free_delivery_subtotal) ? rawFee : 0;
    return {
        distanceKm,
        baseFee,
        weightSurcharge,
        deliveryDiscount,
        deliveryFee: Math.max(0, rawFee - deliveryDiscount),
    };
}

function updatePaymentMethodOptions() {
    const paymentMode = document.getElementById('checkoutPaymentMode').value;
    const isManualPayment = paymentMode === 'GCash' || paymentMode === 'Bank Transfer';
    const isCod = paymentMode === 'Cash on Delivery (COD)';
    const isGcash = paymentMode === 'GCash';
    const isBankTransfer = paymentMode === 'Bank Transfer';
    document.getElementById('gcashPaymentFields').style.display = isGcash ? 'block' : 'none';
    document.getElementById('bankTransferPaymentFields').style.display = isBankTransfer ? 'block' : 'none';
    if (!isManualPayment) document.getElementById('checkoutDownPayment').value = '0.00';
    if (isCod) {
        document.getElementById('checkoutGcashRefInput').value = '';
    }
    document.getElementById('bankTransferReferenceError').textContent = '';
    updatePaymentSummary();
}

function validateBankTransferReferenceClient() {
    const input = document.getElementById('bankTransferReference');
    const reference = input.value.trim();
    const valid = /^[A-Za-z0-9][A-Za-z0-9._/-]{4,119}$/.test(reference);
    document.getElementById('bankTransferReferenceError').textContent = valid || reference === ''
        ? ''
        : 'Use 5-120 letters, numbers, or . _ / - characters.';
    return valid;
}

function validateBankTransferProofClient(file) {
    if (!file) return true;
    const extension = file.name.split('.').pop().toLowerCase();
    const supported = (extension === 'jpg' || extension === 'jpeg') && file.type === 'image/jpeg'
        || extension === 'png' && file.type === 'image/png'
        || extension === 'pdf' && file.type === 'application/pdf';
    const valid = supported && file.size > 0 && file.size <= 5 * 1024 * 1024;
    document.getElementById('bankTransferProofError').textContent = valid
        ? ''
        : 'Choose a JPG, PNG, or PDF file no larger than 5 MB.';
    return valid;
}

function renderBankTransferProofPreview(file) {
    const preview = document.getElementById('bankTransferProofPreview');
    if (bankTransferProofPreviewUrl) {
        URL.revokeObjectURL(bankTransferProofPreviewUrl);
        bankTransferProofPreviewUrl = null;
    }
    preview.replaceChildren();
    if (!file) return;
    const fileLabel = document.createElement('span');
    fileLabel.textContent = `Selected: ${file.name} (${(file.size / 1024 / 1024).toFixed(2)} MB)`;
    preview.appendChild(fileLabel);
    bankTransferProofPreviewUrl = URL.createObjectURL(file);
    if (file.type === 'image/jpeg' || file.type === 'image/png') {
        const image = document.createElement('img');
        image.src = bankTransferProofPreviewUrl;
        image.alt = 'Selected payment proof preview';
        image.style.cssText = 'display:block;max-width:180px;max-height:180px;margin-top:.5rem;border-radius:6px;';
        preview.appendChild(image);
    } else if (file.type === 'application/pdf') {
        const documentPreview = document.createElement('iframe');
        documentPreview.src = bankTransferProofPreviewUrl;
        documentPreview.title = 'Selected payment proof preview';
        documentPreview.style.cssText = 'display:block;width:100%;height:220px;margin-top:.5rem;border:0;border-radius:6px;';
        preview.appendChild(documentPreview);
    }
}

function copyBankTransferAccount() {
    const accountNumber = document.getElementById('bankTransferAccountNumber').textContent.trim();
    if (!window.bankTransferCheckoutConfig.accountNumberConfigured) return;
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(accountNumber)
            .then(() => showToast('Copied', 'Bank account number copied.', 'success'))
            .catch(() => showToast('Copy failed', 'Select and copy the account number manually.', 'error'));
        return;
    }
    const temporaryInput = document.createElement('textarea');
    temporaryInput.value = accountNumber;
    temporaryInput.style.position = 'fixed';
    temporaryInput.style.opacity = '0';
    document.body.appendChild(temporaryInput);
    temporaryInput.select();
    const copied = document.execCommand('copy');
    temporaryInput.remove();
    showToast(copied ? 'Copied' : 'Copy failed', copied ? 'Bank account number copied.' : 'Select and copy the account number manually.', copied ? 'success' : 'error');
}

function getCheckoutSubtotal() {
    return Math.round(cartItems.reduce((sum, item) => sum + getVariantPrice(item.variant) * item.qty, 0) * 100) / 100;
}

function getItemWeightKg(item) {
    const configuredWeight = Number(item.variant?.weightKg);
    return configuredWeight > 0 ? configuredWeight : Number(checkoutDeliveryRules.default_item_weight_kg);
}

function checkoutWeightKg() {
    return cartItems.reduce((sum, item) => sum + getItemWeightKg(item) * item.qty, 0);
}

function renderCheckoutSummary() {
    const stockThreshold = Number(checkoutDeliveryRules.low_stock_threshold);
    const itemMarkup = cartItems.map((item, index) => {
        const variant = item.variant || {};
        const variantName = variant.name && variant.name !== currentProductName ? variant.name : '';
        const variantLabel = [variantName, variant.size].filter(Boolean).join(' · ');
        const availableStock = variant.stock === null || variant.stock === undefined || variant.stock === '' ? NaN : Number(variant.stock);
        const stockKnown = Number.isFinite(availableStock);
        const warning = stockKnown && availableStock < 1
            ? '<div class="co-inline-error">Out of stock</div>'
            : stockKnown && availableStock <= stockThreshold
                ? `<div class="co-payment-help">Low stock: ${availableStock} available</div>`
                : '';
        const itemTotal = getVariantPrice(variant) * item.qty;
        const maxQty = stockKnown ? Math.max(1, availableStock) : 1000;
        return `<div class="co-order-item">
            <div><strong>${escHtml(currentProductName)}</strong>
                ${variantLabel ? `<div class="co-payment-help">${escHtml(variantLabel)}</div>` : ''}
                <div class="co-payment-help">${getItemWeightKg(item).toFixed(2)} kg each · ₱${itemTotal.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}</div>
                ${warning}
            </div>
            <div class="co-quantity-control" aria-label="Quantity for ${escHtml(currentProductName)}">
                <button type="button" aria-label="Decrease quantity" onclick="setCheckoutQuantity(${index},-1)">−</button>
                <input type="number" min="1" max="${maxQty}" value="${item.qty}" aria-label="Quantity" onchange="setCartItemQty(${index},this.value)">
                <button type="button" aria-label="Increase quantity" onclick="setCheckoutQuantity(${index},1)" ${stockKnown && item.qty >= availableStock ? 'disabled' : ''}>+</button>
            </div>
        </div>`;
    }).join('');
    document.getElementById('checkoutOrderSummary').innerHTML = `<div class="co-order-store">${escHtml(currentStore.name)}</div>${itemMarkup}`;
    const weightKg = checkoutWeightKg();
    document.getElementById('checkoutOrderWeight').textContent = `${weightKg.toFixed(2)} kg`;
    const warning = document.getElementById('checkoutCapacityWarning');
    const capacity = Number(checkoutDeliveryRules.etrike_capacity_kg);
    warning.style.display = weightKg > capacity ? 'block' : 'none';
    warning.textContent = weightKg > capacity
        ? `This order is over the ${capacity.toLocaleString('en-PH')} kg ${checkoutDeliveryRules.delivery_vehicle_label || 'delivery vehicle'} capacity. Consider splitting it into multiple orders.`
        : '';
    updateCheckoutDetails();
}

function setCheckoutQuantity(index, delta) {
    const item = cartItems[index];
    if (!item) return;
    const stock = getItemStock(item);
    const maxQty = Number.isFinite(stock) && stock > 0 ? stock : 1000;
    item.qty = Math.max(1, Math.min(maxQty, item.qty + delta));
    renderCheckoutSummary();
    renderCartList();
}

function updateCheckoutDetails() {
    const subtotal = getCheckoutSubtotal();
    const pricing = calculateDashboardDeliveryPricing(subtotal);
    const valid = validateCheckoutDetails(false);
    const grossFee = pricing ? pricing.baseFee + pricing.weightSurcharge : null;
    const discount = pricing ? pricing.deliveryDiscount : 0;
    const total = pricing ? subtotal + pricing.deliveryFee : subtotal;
    document.getElementById('checkoutSubtotal').textContent = `₱${subtotal.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
    document.getElementById('checkoutDeliveryFee').textContent = grossFee === null
        ? '—'
        : `₱${grossFee.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
    document.getElementById('checkoutDiscount').textContent = `−₱${discount.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
    document.getElementById('checkoutGrandTotal').textContent = `₱${total.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
    const remaining = Math.max(0, Number(checkoutDeliveryRules.free_delivery_subtotal) - subtotal);
    document.getElementById('checkoutFreeDeliveryProgress').textContent = remaining > 0
        ? `Add ₱${remaining.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})} more for free delivery.`
        : 'Your order qualifies for free delivery.';
    document.getElementById('checkoutDetailsContinue').disabled = !valid;
    updatePaymentSummary();
}

function validateCheckoutDetails(showError = true) {
    const barangay = document.getElementById('checkoutDeliveryBarangay').value;
    const street = document.getElementById('checkoutStreetPurok').value.trim();
    const name = document.getElementById('checkoutContactName').value.trim();
    const phone = document.getElementById('checkoutContactPhone').value.replace(/[\s()-]+/g, '');
    const date = document.getElementById('checkoutScheduledDate').value;
    const slot = document.getElementById('checkoutScheduledSlot').value;
    let message = '';
    if (!name) message = 'Enter a contact name.';
    else if (!/^(?:\+63|63|0)?9\d{9}$/.test(phone)) message = 'Enter a valid Philippine mobile number (09XX XXX XXXX or +639XX XXX XXXX).';
    else if (!date || date < new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)) message = 'Choose a valid preferred date.';
    else if (!slot) message = 'Choose a preferred time slot.';
    else if (!checkoutDeliveryRules.barangays.includes(barangay)) message = 'Choose a service-area barangay.';
    else if (!street) message = 'Enter your street or purok.';
    else if (!checkoutPinConfirmed) message = 'Set and confirm your delivery map pin.';
    else if (!checkoutPinInServiceArea) message = 'The map pin must be inside the service area.';
    else if (!Number.isFinite(currentStore.latitude) || Math.abs(currentStore.latitude) > 90
        || !Number.isFinite(currentStore.longitude) || Math.abs(currentStore.longitude) > 180) message = 'This partner store needs verified coordinates before delivery can be priced.';
    else if (cartItems.some(item => getItemStock(item) === 0)) message = 'Remove out-of-stock items before continuing.';

    if (showError) {
        document.getElementById('checkoutInlineError').textContent = message;
        const focusId = !name ? 'checkoutContactName'
            : !/^(?:\+63|63|0)?9\d{9}$/.test(phone) ? 'checkoutContactPhone'
                : !date ? 'checkoutScheduledDate'
                    : !slot ? 'checkoutScheduledSlot'
                        : !barangay ? 'checkoutDeliveryBarangay'
                            : !street ? 'checkoutStreetPurok'
                                : (!checkoutPinConfirmed || !checkoutPinInServiceArea) ? 'checkoutDeliveryMap'
                                    : 'checkoutRiderNotes';
        if (message) document.getElementById(focusId)?.focus();
    }
    if (!showError) document.getElementById('checkoutInlineError').textContent = message;
    return message === '';
}

function haversineDistanceKm(latitude1, longitude1, latitude2, longitude2) {
    const toRadians = degrees => degrees * Math.PI / 180;
    const latitudeDelta = toRadians(latitude2 - latitude1);
    const longitudeDelta = toRadians(longitude2 - longitude1);
    const haversine = Math.sin(latitudeDelta / 2) ** 2
        + Math.cos(toRadians(latitude1)) * Math.cos(toRadians(latitude2)) * Math.sin(longitudeDelta / 2) ** 2;
    return 6371.0088 * 2 * Math.atan2(Math.sqrt(haversine), Math.sqrt(Math.max(0, 1 - haversine)));
}

function dashboardLocationInServiceArea(latitude, longitude) {
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
        || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) return false;
    const area = checkoutDeliveryRules.service_area;
    return haversineDistanceKm(Number(area.center_latitude), Number(area.center_longitude), latitude, longitude)
        <= Number(area.radius_km);
}

function checkoutAccountHasCompleteDeliveryDetails(profile = checkoutAccountProfile) {
    const phone = String(profile.phone || '').replace(/[\s()+-]+/g, '');
    return Boolean(
        [profile.first_name, profile.last_name].filter(Boolean).join(' ').trim()
        && /^(?:63|0)?9\d{9}$/.test(phone)
        && checkoutDeliveryRules.barangays.includes(profile.barangay)
        && String(profile.street || '').trim()
        && Number.isFinite(Number(profile.latitude))
        && Number.isFinite(Number(profile.longitude))
        && dashboardLocationInServiceArea(Number(profile.latitude), Number(profile.longitude))
    );
}

function renderCheckoutDeliveryCard() {
    const name = document.getElementById('checkoutContactName').value.trim();
    const phone = document.getElementById('checkoutContactPhone').value.trim();
    const barangay = document.getElementById('checkoutDeliveryBarangay').value;
    const street = document.getElementById('checkoutStreetPurok').value.trim();
    const landmark = document.getElementById('checkoutDeliveryLandmark').value.trim();
    const addressParts = [street, barangay, landmark].filter(Boolean);
    if (addressParts.length) addressParts.push(checkoutDeliveryRules.city_label);
    const address = addressParts.join(', ');
    document.getElementById('checkoutProfileSummary').innerHTML = [
        `<strong>${escHtml(name || 'Contact name not set')}</strong>`,
        escHtml(phone || 'Phone number not set'),
        escHtml(address || 'Delivery address not set'),
    ].join('<br>');
    document.getElementById('checkoutProfileWarning').style.display = checkoutAccountHasCompleteDeliveryDetails() ? 'none' : 'block';
    document.getElementById('checkoutProfileWarning').textContent = checkoutAccountHasCompleteDeliveryDetails()
        ? ''
        : 'Your account is missing a valid delivery detail or map pin. Edit the details before continuing.';

}

function toggleCheckoutAddressEditor(show) {
    const editor = document.getElementById('checkoutDeliveryEditor');
    editor.style.display = show ? 'block' : 'none';
    const mapElement = document.getElementById('checkoutDeliveryMap');
    if (show) {
        initializeDeliveryMap();
        if (checkoutMap) {
            checkoutMap.dragging.enable();
            checkoutMap.touchZoom.enable();
            checkoutMap.doubleClickZoom.enable();
            checkoutMap.scrollWheelZoom.enable();
            checkoutMap.keyboard.enable();
        }
        mapElement.setAttribute('role', 'application');
        mapElement.setAttribute('aria-label', 'Delivery map. Click or drag the pin to set your delivery location.');
        mapElement.setAttribute('tabindex', '0');
        if (checkoutPinMarker?.dragging) checkoutPinMarker.dragging.enable();
        window.setTimeout(() => checkoutMap?.invalidateSize(), 50);
        document.getElementById('checkoutContactName').focus();
    } else {
        if (checkoutMap) {
            checkoutMap.dragging.disable();
            checkoutMap.touchZoom.disable();
            checkoutMap.doubleClickZoom.disable();
            checkoutMap.scrollWheelZoom.disable();
            checkoutMap.keyboard.disable();
        }
        mapElement.setAttribute('role', 'img');
        mapElement.setAttribute('aria-label', 'Map preview of your saved delivery pin');
        mapElement.setAttribute('tabindex', '-1');
        if (checkoutPinMarker?.dragging) checkoutPinMarker.dragging.disable();
        renderCheckoutDeliveryCard();
    }
    updateCheckoutDetails();
}

function saveCheckoutDeliveryDetailsToAccount() {
    const name = document.getElementById('checkoutContactName').value.trim();
    const nameParts = name.split(/\s+/);
    const phone = document.getElementById('checkoutContactPhone').value.trim();
    const barangay = document.getElementById('checkoutDeliveryBarangay').value;
    const street = document.getElementById('checkoutStreetPurok').value.trim();
    const landmark = document.getElementById('checkoutDeliveryLandmark').value.trim();
    const latitude = Number(document.getElementById('checkoutDeliveryLatitude').value);
    const longitude = Number(document.getElementById('checkoutDeliveryLongitude').value);
    const error = document.getElementById('checkoutAddressEditError');
    if (!name || !/^(?:\+63|63|0)?9\d{9}$/.test(phone.replace(/[\s()-]+/g, ''))
        || !checkoutDeliveryRules.barangays.includes(barangay) || !street
        || !checkoutPinConfirmed || !checkoutPinInServiceArea
        || !Number.isFinite(latitude) || !Number.isFinite(longitude)) {
        error.textContent = 'Enter a contact name, valid Philippine phone number, complete address, and confirmed in-area pin.';
        return;
    }

    const saveButton = document.getElementById('checkoutSaveAccountAddress');
    saveButton.disabled = true;
    error.textContent = 'Saving delivery details to your account...';
    const formData = new FormData();
    formData.append('csrf_token', <?= json_encode(csrf_token()) ?>);
    formData.append('action', 'update_profile');
    formData.append('first_name', nameParts.shift());
    formData.append('last_name', nameParts.join(' '));
    formData.append('email', checkoutAccountProfile.email || '');
    formData.append('phone', phone);
    formData.append('address', [street, barangay, landmark, checkoutDeliveryRules.city_label].filter(Boolean).join(', '));
    formData.append('delivery_barangay', barangay);
    formData.append('delivery_street_purok', street);
    formData.append('delivery_landmark', landmark);
    formData.append('delivery_latitude', latitude.toFixed(7));
    formData.append('delivery_longitude', longitude.toFixed(7));
    formData.append('password', '');
    formData.append('confirm_password', '');

    fetch('customer_dashboard.php', { method: 'POST', body: formData })
        .then(response => response.json())
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Unable to update your account.');
            checkoutAccountProfile = {
                ...checkoutAccountProfile,
                first_name: document.getElementById('checkoutContactName').value.trim().split(/\s+/)[0],
                last_name: document.getElementById('checkoutContactName').value.trim().split(/\s+/).slice(1).join(' '),
                phone,
                barangay,
                street,
                landmark,
                latitude,
                longitude,
            };
            error.textContent = 'Your account delivery details have been updated.';
            toggleCheckoutAddressEditor(false);
        })
        .catch(saveError => { error.textContent = saveError.message || 'Unable to save delivery details. Please try again.'; })
        .finally(() => { saveButton.disabled = false; });
}

function initializeDeliveryMap() {
    if (checkoutMap) return;
    if (typeof L === 'undefined') {
        document.getElementById('checkoutLocationStatus').textContent = 'The map could not load. Refresh the page or contact AgriFeeds to place this order.';
        return;
    }
    const area = checkoutDeliveryRules.service_area;
    checkoutMap = L.map('checkoutDeliveryMap', { scrollWheelZoom: false })
        .setView([Number(area.center_latitude), Number(area.center_longitude)], 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(checkoutMap);
    L.circle([Number(area.center_latitude), Number(area.center_longitude)], {
        radius: Number(area.radius_km) * 1000,
        color: '#ff6b35',
        fillOpacity: 0.06,
    }).addTo(checkoutMap);
    checkoutMap.dragging.disable();
    checkoutMap.touchZoom.disable();
    checkoutMap.doubleClickZoom.disable();
    checkoutMap.scrollWheelZoom.disable();
    checkoutMap.keyboard.disable();
    const mapElement = document.getElementById('checkoutDeliveryMap');
    mapElement.setAttribute('role', 'img');
    mapElement.setAttribute('aria-label', 'Map preview of your saved delivery pin');
    mapElement.setAttribute('tabindex', '-1');
    checkoutMap.on('click', event => {
        if (document.getElementById('checkoutDeliveryEditor').style.display !== 'none') {
            setDashboardPin(event.latlng.lat, event.latlng.lng, false);
        }
    });
}

function setDashboardPin(latitude, longitude, confirmed) {
    initializeDeliveryMap();
    if (!checkoutMap) return;
    const point = [Number(latitude), Number(longitude)];
    checkoutPinCandidate = { latitude: point[0], longitude: point[1] };
    if (!checkoutPinMarker) {
        checkoutPinMarker = L.marker(point, { draggable: false }).addTo(checkoutMap);
        checkoutPinMarker.on('dragend', () => {
            const position = checkoutPinMarker.getLatLng();
            setDashboardPin(position.lat, position.lng, false);
        });
    } else {
        checkoutPinMarker.setLatLng(point);
    }
    checkoutMap.setView(point, Math.max(checkoutMap.getZoom(), 14));
    checkoutPinInServiceArea = dashboardLocationInServiceArea(point[0], point[1]);
    checkoutPinConfirmed = false;
    document.getElementById('checkoutDeliveryLatitude').value = '';
    document.getElementById('checkoutDeliveryLongitude').value = '';
    const confirmButton = document.getElementById('confirmDeliveryPin');
    confirmButton.disabled = !checkoutPinInServiceArea;
    document.getElementById('checkoutLocationStatus').textContent = checkoutPinInServiceArea
        ? 'Review the pin, then confirm it to use this delivery location.'
        : 'This pin is outside the configured service area. Choose a location closer to Toril.';
    if (confirmed && checkoutPinInServiceArea) confirmDashboardDeliveryPin();
    updateCheckoutDetails();
}

function confirmDashboardDeliveryPin() {
    if (!checkoutPinCandidate || !checkoutPinInServiceArea) return;
    checkoutPinConfirmed = true;
    document.getElementById('checkoutDeliveryLatitude').value = checkoutPinCandidate.latitude.toFixed(7);
    document.getElementById('checkoutDeliveryLongitude').value = checkoutPinCandidate.longitude.toFixed(7);
    document.getElementById('confirmDeliveryPin').disabled = true;
    document.getElementById('checkoutLocationStatus').textContent = 'Map pin confirmed and will be saved with your order.';
    updateCheckoutDetails();
}

function useDashboardCurrentLocation() {
    const status = document.getElementById('checkoutLocationStatus');
    if (!navigator.geolocation) {
        status.textContent = 'This browser does not support location. Set the pin by clicking the map or search the typed address.';
        return;
    }
    status.textContent = 'Requesting your current location...';
    navigator.geolocation.getCurrentPosition(
        position => setDashboardPin(position.coords.latitude, position.coords.longitude, false),
        error => {
            status.textContent = error.code === error.PERMISSION_DENIED
                ? 'Location permission was denied. Click the map or search the typed address instead.'
                : 'Unable to get your current location. Click the map or search the typed address instead.';
        },
        { enableHighAccuracy: true, timeout: 12000 }
    );
}

function geocodeDashboardAddress() {
    const barangay = document.getElementById('checkoutDeliveryBarangay').value;
    const street = document.getElementById('checkoutStreetPurok').value.trim();
    if (!barangay || !street) {
        document.getElementById('checkoutLocationStatus').textContent = 'Enter a barangay and street/purok before searching.';
        return;
    }
    const status = document.getElementById('checkoutLocationStatus');
    status.textContent = 'Searching OpenStreetMap for this address...';
    const landmark = document.getElementById('checkoutDeliveryLandmark').value.trim();
    const query = [street, landmark, barangay, checkoutDeliveryRules.geocode_context].filter(Boolean).join(', ');
    const url = new URL('https://nominatim.openstreetmap.org/search');
    url.search = new URLSearchParams({ q: query, format: 'jsonv2', limit: '1', countrycodes: 'ph' });
    fetch(url.toString(), { headers: { 'Accept-Language': 'en' } })
        .then(response => {
            if (!response.ok) throw new Error('Address search is temporarily unavailable.');
            return response.json();
        })
        .then(results => {
            if (!results.length) {
                status.textContent = 'No matching map result. Click the map to place the pin manually.';
                return;
            }
            setDashboardPin(Number(results[0].lat), Number(results[0].lon), false);
            status.textContent = checkoutPinInServiceArea
                ? 'Address found. Review the pin and confirm it.'
                : 'Address found outside the service area. Adjust the pin or contact AgriFeeds.';
        })
        .catch(error => {
            status.textContent = error.message || 'Address lookup failed. Click the map to set the pin manually.';
        });
}

function invalidateDashboardPin() {
    checkoutPinConfirmed = false;
    checkoutPinInServiceArea = false;
    checkoutPinCandidate = null;
    document.getElementById('checkoutDeliveryLatitude').value = '';
    document.getElementById('checkoutDeliveryLongitude').value = '';
    document.getElementById('confirmDeliveryPin').disabled = true;
    document.getElementById('checkoutLocationStatus').textContent = 'Address changed. Confirm a new map pin.';
    updateCheckoutDetails();
}

function initializeCheckoutForm() {
    const now = new Date();
    const localDate = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    document.getElementById('checkoutScheduledDate').min = localDate;
    document.getElementById('checkoutScheduledDate').value = localDate;
    document.getElementById('bankTransferReference').addEventListener('input', validateBankTransferReferenceClient);
    document.getElementById('bankTransferProof').addEventListener('change', event => {
        const file = event.target.files[0] || null;
        if (validateBankTransferProofClient(file)) renderBankTransferProofPreview(file);
        else renderBankTransferProofPreview(null);
    });
    ['checkoutContactName', 'checkoutContactPhone', 'checkoutScheduledDate', 'checkoutScheduledSlot', 'checkoutRiderNotes']
        .forEach(id => document.getElementById(id).addEventListener('input', updateCheckoutDetails));
    ['checkoutDeliveryBarangay', 'checkoutStreetPurok', 'checkoutDeliveryLandmark']
        .forEach(id => {
            document.getElementById(id).addEventListener('input', invalidateDashboardPin);
            document.getElementById(id).addEventListener('change', invalidateDashboardPin);
        });
    document.getElementById('checkoutModal').addEventListener('keydown', event => {
        if (event.key === 'Escape') closeCheckout();
        if (event.key === 'Tab') {
            const focusable = Array.from(document.querySelectorAll('#checkoutModal button:not(:disabled), #checkoutModal input:not(:disabled), #checkoutModal select:not(:disabled), #checkoutModal textarea:not(:disabled)'))
                .filter(element => element.offsetParent !== null);
            if (focusable.length && event.shiftKey && document.activeElement === focusable[0]) {
                event.preventDefault();
                focusable[focusable.length - 1].focus();
            } else if (focusable.length && !event.shiftKey && document.activeElement === focusable[focusable.length - 1]) {
                event.preventDefault();
                focusable[0].focus();
            }
        }
    });
}

// ── Place Order ──
function placeOrder() {
    syncCartQtys();
    if (!cartItems.length) { showToast('Empty Cart', 'Please add items to your order first.', 'error'); return; }
    if (!validateCheckoutDetails()) {
        document.getElementById('checkoutInlineError').scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
    }

    const paymentMode = document.getElementById('checkoutPaymentMode')?.value || '';
    const paymentRefInput = document.getElementById('checkoutGcashRefInput');
    const amountInput = document.getElementById('checkoutAmount');

    updatePaymentSummary();
    if (paymentMode === 'GCash'
        && Number(amountInput?.value || 0) > 0
        && !paymentRefInput?.value.trim()) {
        showToast('Reference Required', 'Enter the payment reference number before placing the order.', 'error');
        paymentRefInput?.focus();
        return;
    }
    if (paymentMode === 'Bank Transfer') {
        if (!window.bankTransferCheckoutConfig.bankDetailsConfigured) {
            showToast('Bank Transfer Unavailable', 'Bank transfer details are not configured yet. Choose another payment method or contact AgriFeeds support.', 'error');
            return;
        }
        const bankReference = document.getElementById('bankTransferReference').value.trim();
        if (!bankReference) {
            document.getElementById('bankTransferReferenceError').textContent = 'Enter the bank transfer reference number.';
            document.getElementById('bankTransferReference').focus();
            return;
        }
        if (!validateBankTransferReferenceClient()) {
            document.getElementById('bankTransferReference').focus();
            return;
        }
        const proofFile = document.getElementById('bankTransferProof').files[0] || null;
        if (!validateBankTransferProofClient(proofFile)) {
            document.getElementById('bankTransferProof').focus();
            return;
        }
    }
    if (!paymentMode) {
        showToast('Payment Method Required', 'Choose how you want to pay before placing the order.', 'error');
        return;
    }
    const btn = document.getElementById('placeOrderBtn');
    btn.disabled = true;
    btn.textContent = 'Placing...';

    const fd = new FormData();
    fd.append('csrf_token', <?= json_encode(csrf_token()) ?>);
    fd.append('action', 'add_to_cart_multi');
    fd.append('product_id', currentProductId);
    fd.append('product_name', currentProductName);
    fd.append('variant_items', JSON.stringify(cartItems.map(ci => ({
        variant_id:   ci.variant ? ci.variant.id   : null,
        variant_name: ci.variant ? ci.variant.name : '',
        size:         ci.variant ? ci.variant.size : '',
        price:        ci.variant ? ci.variant.price : 0,
        qty:          ci.qty
    }))));
    fd.append('payment_mode', paymentMode);
    fd.append('gcash_reference', paymentRefInput?.value.trim() || '');
    fd.append('down_payment_amount', amountInput?.value || '0');
    if (paymentMode === 'Bank Transfer') {
        fd.append('bank_transfer_reference', document.getElementById('bankTransferReference').value.trim());
        const proofFile = document.getElementById('bankTransferProof').files[0];
        if (proofFile) fd.append('bank_transfer_proof', proofFile);
    }
    fd.append('delivery_method', 'Delivery');
    fd.append('delivery_type', 'delivery');
    fd.append('delivery_barangay', document.getElementById('checkoutDeliveryBarangay').value);
    fd.append('street_purok', document.getElementById('checkoutStreetPurok').value.trim());
    fd.append('delivery_landmark', document.getElementById('checkoutDeliveryLandmark').value.trim());
    fd.append('contact_name', document.getElementById('checkoutContactName').value.trim());
    fd.append('contact_phone', document.getElementById('checkoutContactPhone').value.trim());
    fd.append('delivery_latitude', document.getElementById('checkoutDeliveryLatitude').value);
    fd.append('delivery_longitude', document.getElementById('checkoutDeliveryLongitude').value);
    fd.append('scheduled_date', document.getElementById('checkoutScheduledDate').value);
    fd.append('scheduled_slot', document.getElementById('checkoutScheduledSlot').value);
    fd.append('rider_notes', document.getElementById('checkoutRiderNotes').value.trim());
    fd.append('order_notes', document.getElementById('checkoutRiderNotes').value.trim());

    fetch('customer_dashboard.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                showOrderSuccess(paymentMode);
            } else {
                showToast('Error', data.error || 'Failed to place order. Please try again.', 'error');
                btn.disabled = false;
                btn.textContent = 'Place Order ✓';
            }
        })
        .catch(() => {
            showToast('Error', 'Something went wrong. Please try again.', 'error');
            btn.disabled = false;
            btn.textContent = 'Place Order ✓';
        });
}

function showOrderSuccess(paymentMode) {
    document.getElementById('checkoutSuccessTitle').textContent = paymentMode === 'Bank Transfer'
        ? 'Awaiting payment verification'
        : 'Order Placed!';
    [1,2,3].forEach(i => document.getElementById('checkout-step' + i).style.display = 'none');
    document.getElementById('checkout-success').style.display = 'block';
    [1,2,3].forEach(i => {
        const el = document.getElementById('si-' + i);
        el.classList.remove('active');
        el.classList.add('done');
    });
    ['12','23'].forEach(key => document.getElementById('sl-' + key).classList.add('done'));
    setTimeout(() => { document.getElementById('successProgress').style.width = '100%'; }, 50);
    if (isEmbeddedShopCheckout) {
        window.parent.postMessage({ type: 'customer-shop-checkout-success', paymentMode }, window.location.origin);
        return;
    }
    setTimeout(() => { window.location.href = 'customer_orders.php'; }, 2600);
}

// ── Live product polling ──
const dashboardProductPreviewLimit = <?= json_encode($dashboardProductPreviewLimit) ?>;
let _lastProductIds = <?= json_encode(array_column($dashboardProducts, 'product_id')) ?>;
let _productsMap = <?= json_encode(array_column(array_merge($products, $favoriteProducts ?? []), null, 'product_id'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '{}' ?>;

const jsCatEmojis = {
    'Commercial Feeds': ['🌾', '#EFF7E9'],
    'Retail Feeds': ['🌽', '#FFF7E5'],
    'Veterinary': ['💊', '#EEF5FF'],
    'Other Agricultural Products': ['🌱', '#F1F5F0'],
};
function getJsCatStyle(name) {
    if (!name) return ['📦', '#F9F9F9'];
    for (const key in jsCatEmojis) {
        if (name.toLowerCase().includes(key.toLowerCase())) {
            return jsCatEmojis[key];
        }
    }
    return ['📦', '#F9F9F9'];
}

function filterCategory(category, btn) {
    document.querySelectorAll('.shop-category-pill').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    const searchInput = document.getElementById('navbarSearchInput');
    const query = category === 'all' ? '' : category;
    if (searchInput) {
        searchInput.value = query;
    }
    handleNavbarSearch(query);
}

function buildProductCard(p) {
    if (p && p.product_id) {
        _productsMap[p.product_id] = p;
    }
    const vc = parseInt(p.variant_count) || 0;
    let imgPath = p.img || '';
    if (imgPath.startsWith('../')) imgPath = imgPath.substring(3);
    const catName = p.category_name || '';
    const catStyle = getJsCatStyle(catName);
    
    const varBadge = vc > 0 ? `<span class="product-variant-badge">${vc} variant${vc > 1 ? 's' : ''}</span>` : '';
    const imgHtml = imgPath
        ? `<img src="../${escHtml(imgPath)}" alt="${escHtml(p.product_name)}">` 
        : `<span style="font-size:64px;">${catStyle[0]}</span>`;
        
    const name = escHtml(p.product_name);
    const desc = escHtml((p.description || '').replace(/[\r\n]+/g, ' '));
    const nameAttr = escAttr(p.product_name);
    const descAttr = escAttr((p.description || '').replace(/[\r\n]+/g, ' '));
    const catAttr = escAttr(catName);
    
    const priceNum = parseFloat(p.price || 0);
    const priceHtml = priceNum > 0 
        ? `<div class="product-price-tag">\u20B1${priceNum.toLocaleString('en-PH',{minimumFractionDigits:2})} PHP</div>` 
        : `<div class="product-price-tag">Inquire for price</div>`;
    const workingDays = Math.max(1, parseInt(p.working_days) || 3);
    const leadTimeHtml = `<div class="product-lead-time">${escHtml(p.merchant_name || 'AgriFeeds inventory')}</div>
        ${parseInt(p.review_count) > 0 ? `<div class="product-lead-time">★ ${Number(p.average_rating || 0).toFixed(1)} · ${Number(p.review_count)} published reviews</div>` : ''}
        <div class="product-lead-time">Estimated completion: ${workingDays} working day${workingDays === 1 ? '' : 's'}</div>`;
        
    const encodedName = encodeURIComponent(p.product_name);
    const baseQty = parseInt(p.quantity !== undefined ? p.quantity : 0);

    const btnHtml = `<button class="btn-add-cart" onclick="event.stopPropagation(); openAlbum(${p.product_id},'${nameAttr}','${descAttr}',${vc},'${catAttr}',${priceNum},'${escAttr(imgPath)}',${baseQty})">Order now</button>`;

    return `<div class="product-card" onclick="openAlbum(${p.product_id},'${nameAttr}','${descAttr}',${vc},'${catAttr}',${priceNum},'${escAttr(imgPath)}',${baseQty})">
        <div class="product-img" style="background:${catStyle[1]};">${imgHtml}${varBadge}</div>
        <div class="product-info">
            <span class="product-category-tag" style="display:none;">${escHtml(catName)}</span>
            <p class="product-service-type" style="display:none;">${desc}</p>
            <h3>${name}</h3>
            ${priceHtml}
            ${leadTimeHtml}
            <div class="product-actions">
                ${btnHtml}
                <a href="customer_messages.php?inquire=${encodedName}" class="btn-inquire" onclick="event.stopPropagation();">Inquire</a>
                <button class="btn-heart" onclick="event.stopPropagation(); this.innerHTML=this.innerHTML==='♡'?'\\u2665':'\\u2661'; this.style.color=this.innerHTML==='\\u2665'?'#000':'#999';">&#9825;</button>
            </div>
        </div>
    </div>`;
}

function pollProducts() {
    fetch('poll_api.php?action=products')
        .then(r => r.json())
        .then(data => {
            if (data && Array.isArray(data.products)) {
                data.products.forEach(p => { _productsMap[p.product_id] = p; });
            }
            const dashboardProducts = data.products.slice(0, dashboardProductPreviewLimit);
            const newIds = dashboardProducts.map(p => p.product_id).join(',');
            const oldIds = _lastProductIds.join(',');
            if (newIds !== oldIds) {
                const oldSet = new Set(_lastProductIds.map(String));
                const added = dashboardProducts.filter(p => !oldSet.has(String(p.product_id)));
                let grid = document.getElementById('productsPreviewGrid');
                let empty = document.getElementById('productsPreviewEmpty');
                if (dashboardProducts.length === 0) {
                    if (grid) grid.remove();
                    if (!empty) {
                        document.querySelector('.dashboard-shop-more').insertAdjacentHTML('beforebegin',
                            '<div class="empty-state" id="productsPreviewEmpty"><svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="2" width="20" height="20" rx="2"/><path d="M12 8v8m-4-4h8"/></svg><h3>No feed products available yet</h3><p>Check back soon for feed, veterinary, and farm supply listings.</p></div>');
                    }
                } else {
                    if (empty) empty.remove();
                    if (grid) grid.innerHTML = dashboardProducts.map(buildProductCard).join('');
                    else {
                        document.querySelector('.dashboard-shop-more').insertAdjacentHTML('beforebegin',
                            '<div class="products-grid" id="productsPreviewGrid"></div>');
                        grid = document.getElementById('productsPreviewGrid');
                        grid.innerHTML = dashboardProducts.map(buildProductCard).join('');
                    }
                }
                if (added.length > 0) showToast('New Product', added.length + ' new product' + (added.length > 1 ? 's' : '') + ' available!', 'info');
                _lastProductIds = dashboardProducts.map(p => p.product_id);
            }
        })
        .catch(() => {});
}

setInterval(pollProducts, 5000);

function openProfileSettings() {
    const modal = document.getElementById('profileSettingsModal');
    if (!modal) return;
    modal.classList.add('show');
    modal.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    const firstInput = modal.querySelector('input');
    if (firstInput) firstInput.focus();
}

function closeProfileSettings() {
    const modal = document.getElementById('profileSettingsModal');
    if (!modal) return;
    modal.classList.remove('show');
    modal.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
}

function saveProfileSettings(event) {
    event.preventDefault();
    const form = event.target;
    const button = form.querySelector('.profile-settings-save');
    const formData = new FormData(form);
    formData.append('csrf_token', <?= json_encode(csrf_token()) ?>);
    formData.append('action', 'update_profile');
    button.disabled = true;
    button.textContent = 'Saving...';

    fetch('customer_dashboard.php', { method: 'POST', body: formData })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                showToast('Profile Updated', data.message, 'success');
                closeProfileSettings();
                setTimeout(() => window.location.reload(), 500);
            } else {
                showToast('Unable to Save', data.message, 'error');
            }
        })
        .catch(() => showToast('Unable to Save', 'Something went wrong. Please try again.', 'error'))
        .finally(() => {
            button.disabled = false;
            button.textContent = 'Save Changes';
        });
}

document.getElementById('profileSettingsModal')?.addEventListener('click', event => {
    if (event.target.id === 'profileSettingsModal') closeProfileSettings();
});

async function startShopCheckoutIntent() {
    const query = new URLSearchParams(window.location.search);
    if (query.get('checkout_from_shop') !== '1') return;

    let intent;
    try {
        const storedIntent = sessionStorage.getItem('customerShopCheckoutIntent');
        sessionStorage.removeItem('customerShopCheckoutIntent');
        intent = storedIntent ? JSON.parse(storedIntent) : null;
    } catch (error) {
        showToast('Unable to start checkout', 'Your selected items could not be loaded. Return to the shop and try again.', 'error');
        return;
    }

    const productId = Number(intent?.productId);
    if (!Number.isInteger(productId) || !Array.isArray(intent?.items) || intent.items.length === 0) {
        showToast('Unable to start checkout', 'Your selected items could not be loaded. Return to the shop and try again.', 'error');
        return;
    }

    let product = _productsMap[productId];
    if (!product) {
        const response = await fetch('poll_api.php?action=products');
        if (!response.ok) {
            showToast('Unable to load product', 'Refresh the page and try again.', 'error');
            return;
        }
        const data = await response.json();
        if (Array.isArray(data.products)) {
            data.products.forEach(item => { _productsMap[item.product_id] = item; });
        }
        product = _productsMap[productId];
    }
    if (!product || Number(product.is_active) !== 1) {
        showToast('Product unavailable', 'This product is no longer available. Return to the shop to choose another.', 'error');
        return;
    }

    const selectedVariantIds = intent.items
        .map(item => item.variantId === null ? null : Number(item.variantId))
        .filter(variantId => variantId !== null);
    let variants = [];
    if (selectedVariantIds.length > 0) {
        const response = await fetch('customer_dashboard.php?get_variants=' + encodeURIComponent(productId));
        if (!response.ok) {
            showToast('Unable to load product options', 'Refresh the page and try again.', 'error');
            return;
        }
        variants = await response.json();
        if (!Array.isArray(variants)) {
            showToast('Unable to load product options', 'Refresh the page and try again.', 'error');
            return;
        }
    }

    currentProductId = productId;
    currentProductName = product.product_name;
    currentProductCategory = product.category_name || '';
    currentProductBaseImg = product.img || '';
    currentProductBasePrice = Number(product.price) || 0;
    currentProductWeightKg = Number(product.weight_kg) || parseWeightKg(product.unit);
    currentProductStock = product.quantity === null || product.quantity === undefined
        ? null
        : Number(product.quantity);
    currentStore = {
        id: product.merchant_id ? Number(product.merchant_id) : null,
        name: product.merchant_name || 'AgriFeeds inventory',
        latitude: product.merchant_id
            ? (product.merchant_latitude === null ? null : Number(product.merchant_latitude))
            : Number(checkoutDeliveryRules.default_store_location.latitude),
        longitude: product.merchant_id
            ? (product.merchant_longitude === null ? null : Number(product.merchant_longitude))
            : Number(checkoutDeliveryRules.default_store_location.longitude),
    };

    const checkoutItems = [];
    for (const item of intent.items) {
        const quantity = Number(item.quantity);
        if (!Number.isInteger(quantity) || quantity < 1 || quantity > 1000) {
            showToast('Invalid quantity', 'Return to the shop and choose a valid quantity.', 'error');
            return;
        }

        if (item.variantId === null) {
            if (Number.isFinite(currentProductStock) && currentProductStock < quantity) {
                showToast('Not enough stock', 'The available stock changed. Return to the shop and update your order.', 'error');
                return;
            }
            checkoutItems.push({
                variant: {
                    id: null,
                    name: currentProductName,
                    size: '',
                    price: currentProductBasePrice,
                    img: currentProductBaseImg ? '../' + currentProductBaseImg : '',
                    weightKg: currentProductWeightKg || Number(checkoutDeliveryRules.default_item_weight_kg),
                    stock: currentProductStock,
                },
                qty: quantity,
            });
            continue;
        }

        const variantId = Number(item.variantId);
        const variant = variants.find(option => Number(option.variant_id) === variantId);
        if (!Number.isInteger(variantId) || !variant || Number(variant.quantity) < quantity) {
            showToast('Product option unavailable', 'A selected option is no longer available in that quantity. Return to the shop and update your order.', 'error');
            return;
        }
        checkoutItems.push({
            variant: {
                id: variantId,
                name: variant.variant_name,
                size: variant.size || '',
                price: Number(variant.price) || 0,
                img: variant.image ? '../' + variant.image : '',
                weightKg: getVariantWeightKg(variant) || Number(checkoutDeliveryRules.default_item_weight_kg),
                stock: Number(variant.quantity),
            },
            qty: quantity,
        });
    }

    cartItems = checkoutItems;
    selectedVariant = null;
    _detailVariants = [];
    history.replaceState(null, '', window.location.pathname);
    addToBag();
}

initializeCheckoutForm();
startShopCheckoutIntent().catch(() => {
    showToast('Unable to start checkout', 'Refresh the page and try again.', 'error');
});

if (new URLSearchParams(window.location.search).get('settings') === '1') {
    openProfileSettings();
}

</script>
<?php include 'chatbot_widget.php'; ?>
</body>
</html>
