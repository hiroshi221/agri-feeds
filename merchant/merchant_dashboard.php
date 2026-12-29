<?php
require_once __DIR__ . '/check_merchant.php';
require_once __DIR__ . '/../merchant_portal_service.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/merchant_layout.php';

$checkoutDeliveryConfig = require __DIR__ . '/../checkout_delivery_config.php';
$monthStart = date('Y-m-01');
$nextMonth = date('Y-m-01', strtotime('+1 month'));
try {
    $monthData = merchantPortalFetchStatementData($conn, $merchantId, $monthStart, $nextMonth);
    $merchantExpression = merchantPortalOrderMerchantExpression($conn);
} catch (RuntimeException $error) {
    error_log('Merchant dashboard revenue load failed: ' . $error->getMessage());
    http_response_code(503);
    exit('Merchant sales and fee data is temporarily unavailable.');
}
$lowStockThreshold = max(0, (int)($checkoutDeliveryConfig['low_stock_threshold'] ?? 5));

$pendingStmt = $conn->prepare("SELECT COUNT(*) AS order_count FROM customer_orders co INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED) WHERE $merchantExpression = ? AND co.status = 'Order Placed'");
if (!$pendingStmt) {
    error_log('Merchant dashboard count could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load merchant dashboard.');
}
$pendingStmt->bind_param('i', $merchantId);
if (!$pendingStmt->execute()) {
    error_log('Merchant dashboard count failed: ' . $pendingStmt->error);
    http_response_code(500);
    exit('Unable to load merchant dashboard.');
}
$awaitingConfirmation = (int)$pendingStmt->get_result()->fetch_assoc()['order_count'];

$stockStmt = $conn->prepare("
    SELECT p.product_name, p.quantity, p.product_name AS stock_label
    FROM product p
    WHERE p.merchant_id = ? AND p.is_active = 1 AND p.quantity <= ?
      AND NOT EXISTS (SELECT 1 FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1)
    UNION ALL
    SELECT p.product_name, pv.quantity, CONCAT(p.product_name, ' · ', pv.variant_name, ' ', pv.size) AS stock_label
    FROM product p
    INNER JOIN product_variants pv ON pv.product_id = p.product_id
    WHERE p.merchant_id = ? AND pv.is_active = 1 AND pv.quantity <= ?
    ORDER BY quantity ASC, stock_label ASC
    LIMIT 8
");
if (!$stockStmt) {
    error_log('Merchant low-stock query could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load merchant stock.');
}
$stockStmt->bind_param('iiii', $merchantId, $lowStockThreshold, $merchantId, $lowStockThreshold);
if (!$stockStmt->execute()) {
    error_log('Merchant low-stock query failed: ' . $stockStmt->error);
    http_response_code(500);
    exit('Unable to load merchant stock.');
}
$lowStockProducts = $stockStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stockCountStmt = $conn->prepare("
    SELECT COUNT(*) AS low_stock_count FROM (
        SELECT p.product_id
        FROM product p
        WHERE p.merchant_id = ? AND p.is_active = 1 AND p.quantity <= ?
          AND NOT EXISTS (SELECT 1 FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1)
        UNION ALL
        SELECT pv.variant_id
        FROM product p
        INNER JOIN product_variants pv ON pv.product_id = p.product_id
        WHERE p.merchant_id = ? AND pv.is_active = 1 AND pv.quantity <= ?
    ) AS stock_alerts
");
if (!$stockCountStmt) {
    error_log('Merchant low-stock count could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to count low-stock products.');
}
$stockCountStmt->bind_param('iiii', $merchantId, $lowStockThreshold, $merchantId, $lowStockThreshold);
if (!$stockCountStmt->execute()) {
    error_log('Merchant low-stock count failed: ' . $stockCountStmt->error);
    http_response_code(500);
    exit('Unable to count low-stock products.');
}
$lowStockCount = (int)$stockCountStmt->get_result()->fetch_assoc()['low_stock_count'];

merchantPortalRenderHeader('Dashboard', 'merchant_dashboard.php', $merchantStoreName);
?>
<div class="mb-6">
    <h1 class="text-2xl font-bold text-gray-900">Store overview</h1>
    <p class="mt-1 text-sm text-gray-600">Orders, stock alerts, and this month's completed sales and fees.</p>
</div>
<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    <section class="rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
        <p class="text-sm text-gray-500">Orders awaiting confirmation</p>
        <p class="mt-2 text-3xl font-bold text-orange-600"><?= $awaitingConfirmation ?></p>
    </section>
    <section class="rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
        <p class="text-sm text-gray-500">Low stock (≤ <?= $lowStockThreshold ?>)</p>
        <p class="mt-2 text-3xl font-bold text-amber-600"><?= $lowStockCount ?></p>
    </section>
    <section class="rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
        <p class="text-sm text-gray-500">This month's completed sales</p>
        <p class="mt-2 text-2xl font-bold text-gray-900">₱<?= number_format($monthData['totals']['product_subtotal_cents'] / 100, 2) ?></p>
    </section>
    <section class="rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
        <p class="text-sm text-gray-500">Fees so far this month</p>
        <p class="mt-2 text-2xl font-bold text-gray-900">₱<?= number_format($monthData['totals']['total_deductions_cents'] / 100, 2) ?></p>
    </section>
</div>
<section class="mt-7 rounded-xl border border-orange-100 bg-white p-5 shadow-sm">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-lg font-bold text-gray-900">Low-stock products</h2>
            <p class="text-sm text-gray-500">The alert threshold comes from checkout delivery configuration.</p>
        </div>
        <a href="merchant_products.php" class="text-sm font-semibold text-orange-600 hover:underline">Manage stock</a>
    </div>
    <?php if (!$lowStockProducts): ?>
        <p class="rounded-lg bg-green-50 p-4 text-sm text-green-700">No products are at or below the low-stock threshold.</p>
    <?php else: ?>
        <div class="divide-y">
            <?php foreach ($lowStockProducts as $product): ?>
                <div class="flex items-center justify-between gap-3 py-3">
                    <span class="font-medium"><?= merchantPortalEscape($product['stock_label'] ?? $product['product_name'] ?? 'Product') ?></span>
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-sm font-semibold text-amber-700"><?= (int)$product['quantity'] ?> in stock</span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<p class="mt-5 text-xs text-gray-500">Settlement schedule: <?= merchantPortalEscape($monthData['portal_config']['settlement_schedule']) ?>. Sales and fees above are estimates for the current month; issued statements are immutable snapshots.</p>
<?php merchantPortalRenderFooter(); ?>
