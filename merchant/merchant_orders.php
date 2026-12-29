<?php
require_once __DIR__ . '/check_merchant.php';
require_once __DIR__ . '/../merchant_portal_service.php';
require_once __DIR__ . '/merchant_layout.php';

try {
    $merchantExpression = merchantPortalOrderMerchantExpression($conn);
    $barangayExpression = merchantPortalDeliveryBarangayExpression($conn);
} catch (RuntimeException $error) {
    error_log('Merchant order schema inspection failed: ' . $error->getMessage());
    http_response_code(503);
    exit('Merchant order data is temporarily unavailable.');
}
$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$order = null;
$items = [];
if ($orderId && $orderId > 0) {
    $detailStmt = $conn->prepare("
        SELECT co.id, co.batch_id, co.customer_id, co.status, co.created_at,
               co.delivery_method, co.delivery_status, $barangayExpression AS delivery_barangay,
               c.first_name
        FROM customer_orders co
        INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
        LEFT JOIN customer c ON c.customer_id = co.customer_id
        WHERE co.id = ? AND $merchantExpression = ?
        LIMIT 1
    ");
    if (!$detailStmt) {
        error_log('Merchant order detail query could not be prepared: ' . $conn->error);
        http_response_code(500);
        exit('Unable to load this order.');
    }
    $detailStmt->bind_param('ii', $orderId, $merchantId);
    if (!$detailStmt->execute()) {
        error_log('Merchant order detail query failed: ' . $detailStmt->error);
        http_response_code(500);
        exit('Unable to load this order.');
    }
    $order = $detailStmt->get_result()->fetch_assoc();
    if (!$order) {
        http_response_code(404);
    } else {
        if (!empty($order['batch_id'])) {
            $itemsStmt = $conn->prepare("
                SELECT co.id, co.product_name, co.variant_name, co.quantity, co.price, co.status
                FROM customer_orders co
                INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
                WHERE co.batch_id = ? AND $merchantExpression = ?
                ORDER BY co.id
            ");
            if (!$itemsStmt) {
                error_log('Merchant batch item query could not be prepared: ' . $conn->error);
                http_response_code(500);
                exit('Unable to load order items.');
            }
            $batchId = (string)$order['batch_id'];
            $itemsStmt->bind_param('si', $batchId, $merchantId);
        } else {
            $itemsStmt = $conn->prepare("
                SELECT co.id, co.product_name, co.variant_name, co.quantity, co.price, co.status
                FROM customer_orders co
                INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
                WHERE co.id = ? AND $merchantExpression = ?
            ");
            if (!$itemsStmt) {
                error_log('Merchant order item query could not be prepared: ' . $conn->error);
                http_response_code(500);
                exit('Unable to load order items.');
            }
            $itemsStmt->bind_param('ii', $orderId, $merchantId);
        }
        if (!$itemsStmt->execute()) {
            error_log('Merchant order item query failed: ' . $itemsStmt->error);
            http_response_code(500);
            exit('Unable to load order items.');
        }
        $items = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}

$page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT);
$page = $page === false || $page < 1 ? 1 : $page;
$pageSize = 25;
$offset = ($page - 1) * $pageSize;
$countStmt = $conn->prepare("SELECT COUNT(*) AS order_count FROM customer_orders co INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED) WHERE $merchantExpression = ? AND co.status <> 'In Cart'");
if (!$countStmt) {
    error_log('Merchant order count query could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to count merchant orders.');
}
$countStmt->bind_param('i', $merchantId);
if (!$countStmt->execute()) {
    error_log('Merchant order count query failed: ' . $countStmt->error);
    http_response_code(500);
    exit('Unable to count merchant orders.');
}
$totalOrders = (int)$countStmt->get_result()->fetch_assoc()['order_count'];
$totalPages = max(1, (int)ceil($totalOrders / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;
$ordersStmt = $conn->prepare("
    SELECT co.id, co.batch_id, co.status, co.created_at, co.delivery_method,
           co.delivery_status, $barangayExpression AS delivery_barangay, co.product_name,
           co.variant_name, co.quantity, co.price, c.first_name
    FROM customer_orders co
    INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
    LEFT JOIN customer c ON c.customer_id = co.customer_id
    WHERE $merchantExpression = ? AND co.status <> 'In Cart'
    ORDER BY co.created_at DESC, co.id DESC
    LIMIT ? OFFSET ?
");
if (!$ordersStmt) {
    error_log('Merchant order list query could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load merchant orders.');
}
$ordersStmt->bind_param('iii', $merchantId, $pageSize, $offset);
if (!$ordersStmt->execute()) {
    error_log('Merchant order list query failed: ' . $ordersStmt->error);
    http_response_code(500);
    exit('Unable to load merchant orders.');
}
$orders = $ordersStmt->get_result()->fetch_all(MYSQLI_ASSOC);

merchantPortalRenderHeader('Orders', 'merchant_orders.php', $merchantStoreName);
?>
<div class="mb-5">
    <h1 class="text-2xl font-bold text-gray-900"><?= $order ? 'Order details' : 'Store orders' ?></h1>
    <p class="mt-1 text-sm text-gray-600">Customer details are limited to first name and delivery barangay.</p>
</div>
<?php if ($orderId && !$order): ?>
    <p role="alert" class="mb-5 rounded-lg bg-red-50 p-4 text-sm text-red-700">That order was not found for this store.</p>
<?php endif; ?>
<?php if ($order): ?>
    <section class="mb-6 rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap justify-between gap-3">
            <div>
                <h2 class="text-lg font-bold">Order #<?= (int)$order['id'] ?></h2>
                <p class="mt-1 text-sm text-gray-600"><?= merchantPortalEscape($order['created_at']) ?> · <?= merchantPortalEscape($order['status']) ?></p>
            </div>
            <span class="h-fit rounded-full bg-orange-50 px-3 py-1 text-sm font-semibold text-orange-700"><?= merchantPortalEscape($order['delivery_status'] ?: 'Pickup') ?></span>
        </div>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="text-gray-500">Customer</dt><dd class="font-medium"><?= merchantPortalEscape($order['first_name'] ?: 'Customer') ?></dd></div>
            <div><dt class="text-gray-500">Delivery barangay</dt><dd class="font-medium"><?= merchantPortalEscape(merchantPortalBarangay($order['delivery_barangay'] ?? null)) ?></dd></div>
            <div><dt class="text-gray-500">Method</dt><dd class="font-medium"><?= merchantPortalEscape($order['delivery_method'] ?? 'Pickup') ?></dd></div>
        </dl>
        <h3 class="mt-5 font-semibold">Items for this store</h3>
        <div class="mt-2 divide-y">
            <?php foreach ($items as $item): ?>
                <div class="flex flex-wrap justify-between gap-2 py-3 text-sm">
                    <span><?= merchantPortalEscape($item['product_name']) ?> <?= !empty($item['variant_name']) ? '· ' . merchantPortalEscape($item['variant_name']) : '' ?> × <?= (int)$item['quantity'] ?></span>
                    <span class="font-semibold">₱<?= number_format((float)$item['price'] * (int)$item['quantity'], 2) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <a href="merchant_orders.php" class="mt-4 inline-block text-sm font-semibold text-orange-600 hover:underline">Back to all orders</a>
    </section>
<?php endif; ?>
<p class="mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-800">Order status actions are read-only: this project has no shared store-step transition guard, so merchants cannot change order status here.</p>
<section class="overflow-hidden rounded-xl border border-orange-100 bg-white shadow-sm">
    <?php if (!$orders): ?>
        <p class="p-6 text-sm text-gray-500">No orders are available for this store.</p>
    <?php else: ?>
        <div class="divide-y">
            <?php foreach ($orders as $row): ?>
                <a href="merchant_orders.php?id=<?= (int)$row['id'] ?>" class="block p-4 hover:bg-orange-50/50 sm:p-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold text-gray-900">Order #<?= (int)$row['id'] ?> · <?= merchantPortalEscape($row['product_name']) ?></p>
                            <p class="mt-1 text-sm text-gray-500">Customer: <?= merchantPortalEscape($row['first_name'] ?: 'Customer') ?> · <?= merchantPortalEscape(merchantPortalBarangay($row['delivery_barangay'] ?? null)) ?></p>
                            <p class="mt-1 text-xs text-gray-500"><?= merchantPortalEscape($row['created_at']) ?> · Quantity <?= (int)$row['quantity'] ?></p>
                        </div>
                        <span class="rounded-full bg-orange-50 px-3 py-1 text-xs font-semibold text-orange-700"><?= merchantPortalEscape($row['status']) ?></span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php if ($totalPages > 1): ?>
    <nav class="mt-4 flex items-center justify-between" aria-label="Order pages">
        <a class="rounded-lg border border-gray-200 px-4 py-2 text-sm <?= $page <= 1 ? 'pointer-events-none opacity-40' : 'hover:bg-white' ?>" href="?page=<?= max(1, $page - 1) ?>">Previous</a>
        <span class="text-sm text-gray-500">Page <?= $page ?> of <?= $totalPages ?></span>
        <a class="rounded-lg border border-gray-200 px-4 py-2 text-sm <?= $page >= $totalPages ? 'pointer-events-none opacity-40' : 'hover:bg-white' ?>" href="?page=<?= min($totalPages, $page + 1) ?>">Next</a>
    </nav>
<?php endif; ?>
<?php merchantPortalRenderFooter(); ?>
