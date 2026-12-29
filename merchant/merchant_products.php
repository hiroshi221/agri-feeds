<?php
require_once __DIR__ . '/check_merchant.php';
require_once __DIR__ . '/../merchant_portal_service.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/merchant_layout.php';

$checkoutDeliveryConfig = require __DIR__ . '/../checkout_delivery_config.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['update_stock', 'update_variant_stock'], true)) {
        http_response_code(400);
        exit('Invalid product action.');
    }
    $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $isActive = filter_var($_POST['is_active'] ?? null, FILTER_VALIDATE_INT);
    $variantId = $action === 'update_variant_stock'
        ? filter_var($_POST['variant_id'] ?? null, FILTER_VALIDATE_INT)
        : null;
    if (
        !$productId || $productId < 1
        || ($action === 'update_variant_stock' && (!$variantId || $variantId < 1))
        || $quantity === false || $quantity < 0 || $quantity > 1000000
        || !in_array($isActive, [0, 1], true)
    ) {
        $_SESSION['merchant_product_error'] = 'Enter a valid non-negative stock quantity and availability.';
    } else {
        $stmt = $action === 'update_variant_stock'
            ? $conn->prepare('UPDATE product_variants pv INNER JOIN product p ON p.product_id = pv.product_id SET pv.quantity = ?, pv.is_active = ? WHERE pv.variant_id = ? AND pv.product_id = ? AND p.merchant_id = ?')
            : $conn->prepare('UPDATE product SET quantity = ?, is_active = ? WHERE product_id = ? AND merchant_id = ?');
        if (!$stmt) {
            error_log('Merchant stock update could not be prepared: ' . $conn->error);
            $_SESSION['merchant_product_error'] = 'Unable to update stock right now.';
        } else {
            if ($action === 'update_variant_stock') {
                $stmt->bind_param('iiiii', $quantity, $isActive, $variantId, $productId, $merchantId);
            } else {
                $stmt->bind_param('iiii', $quantity, $isActive, $productId, $merchantId);
            }
            if (!$stmt->execute()) {
                error_log('Merchant stock update failed: ' . $stmt->error);
                $_SESSION['merchant_product_error'] = 'Unable to update stock right now.';
            } elseif ($stmt->affected_rows === 0) {
                $checkStmt = $action === 'update_variant_stock'
                    ? $conn->prepare('SELECT pv.variant_id FROM product_variants pv INNER JOIN product p ON p.product_id = pv.product_id WHERE pv.variant_id = ? AND pv.product_id = ? AND p.merchant_id = ? LIMIT 1')
                    : $conn->prepare('SELECT product_id FROM product WHERE product_id = ? AND merchant_id = ? LIMIT 1');
                if (!$checkStmt) {
                    error_log('Merchant stock ownership check could not be prepared: ' . $conn->error);
                    $_SESSION['merchant_product_error'] = 'Unable to verify this product.';
                } else {
                    if ($action === 'update_variant_stock') {
                        $checkStmt->bind_param('iii', $variantId, $productId, $merchantId);
                    } else {
                        $checkStmt->bind_param('ii', $productId, $merchantId);
                    }
                    if (!$checkStmt->execute()) {
                        error_log('Merchant stock ownership check failed: ' . $checkStmt->error);
                        $_SESSION['merchant_product_error'] = 'Unable to verify this product.';
                    } elseif (!$checkStmt->get_result()->fetch_assoc()) {
                        http_response_code(404);
                        exit('Product not found for this store.');
                    } else {
                        $_SESSION['merchant_product_message'] = 'Stock and availability saved.';
                    }
                }
            } else {
                $_SESSION['merchant_product_message'] = 'Stock and availability saved.';
            }
        }
    }
    header('Location: merchant_products.php');
    exit;
}

$message = $_SESSION['merchant_product_message'] ?? '';
$error = $_SESSION['merchant_product_error'] ?? '';
unset($_SESSION['merchant_product_message'], $_SESSION['merchant_product_error']);
$threshold = max(0, (int)($checkoutDeliveryConfig['low_stock_threshold'] ?? 5));
$stmt = $conn->prepare('SELECT p.product_id, p.product_name, p.quantity AS product_quantity, p.is_active AS product_active, pv.variant_id, pv.variant_name, pv.size, pv.quantity AS variant_quantity, pv.is_active AS variant_active FROM product p LEFT JOIN product_variants pv ON pv.product_id = p.product_id WHERE p.merchant_id = ? ORDER BY p.product_name, pv.variant_id');
if (!$stmt) {
    error_log('Merchant product list query could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load products.');
}
$stmt->bind_param('i', $merchantId);
if (!$stmt->execute()) {
    error_log('Merchant product list query failed: ' . $stmt->error);
    http_response_code(500);
    exit('Unable to load products.');
}
$productRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$products = [];
foreach ($productRows as $row) {
    $productId = (int)$row['product_id'];
    if (!isset($products[$productId])) {
        $products[$productId] = [
            'product_id' => $productId,
            'product_name' => $row['product_name'],
            'quantity' => (int)$row['product_quantity'],
            'is_active' => (int)$row['product_active'],
            'variants' => [],
        ];
    }
    if ($row['variant_id'] !== null) {
        $products[$productId]['variants'][] = [
            'variant_id' => (int)$row['variant_id'],
            'variant_name' => $row['variant_name'],
            'size' => $row['size'],
            'quantity' => (int)$row['variant_quantity'],
            'is_active' => (int)$row['variant_active'],
        ];
    }
}
merchantPortalRenderHeader('Products & stock', 'merchant_products.php', $merchantStoreName);
?>
<div class="mb-5">
    <h1 class="text-2xl font-bold text-gray-900">Products & stock</h1>
    <p class="mt-1 text-sm text-gray-600">Update quantity and availability only. Product creation and prices remain admin-managed.</p>
</div>
<?php if ($message !== ''): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700"><?= merchantPortalEscape($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700"><?= merchantPortalEscape($error) ?></p><?php endif; ?>
<section class="overflow-hidden rounded-xl border border-orange-100 bg-white shadow-sm">
    <?php if (!$products): ?>
        <p class="p-6 text-sm text-gray-500">No products are assigned to this store.</p>
    <?php else: ?>
        <div class="divide-y">
            <?php foreach ($products as $product): ?>
                <form method="post" class="grid gap-3 p-4 sm:grid-cols-[minmax(0,1fr)_8rem_12rem_auto] sm:items-end sm:p-5">
                    <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                    <input type="hidden" name="action" value="update_stock">
                    <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                    <div>
                        <p class="font-semibold text-gray-900"><?= merchantPortalEscape($product['product_name'] ?? 'Product') ?></p>
                        <p class="mt-1 text-xs <?= (int)$product['quantity'] <= $threshold ? 'font-semibold text-amber-700' : 'text-gray-500' ?>">
                            Base stock: <?= (int)$product['quantity'] ?> · <?= (int)$product['quantity'] <= $threshold ? 'Low stock' : 'In stock' ?> · Threshold <?= $threshold ?>
                        </p>
                    </div>
                    <label class="text-sm font-medium text-gray-700">Quantity
                        <input type="number" min="0" max="1000000" name="quantity" value="<?= (int)$product['quantity'] ?>" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                    </label>
                    <label class="text-sm font-medium text-gray-700">Availability
                        <select name="is_active" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                            <option value="1" <?= (int)$product['is_active'] === 1 ? 'selected' : '' ?>>Available</option>
                            <option value="0" <?= (int)$product['is_active'] !== 1 ? 'selected' : '' ?>>Unavailable</option>
                        </select>
                    </label>
                    <button class="rounded-lg bg-orange-600 px-4 py-2 font-semibold text-white hover:bg-orange-700">Save</button>
                </form>
                <?php foreach ($product['variants'] as $variant): ?>
                    <form method="post" class="grid gap-3 bg-gray-50 p-4 sm:grid-cols-[minmax(0,1fr)_8rem_12rem_auto] sm:items-end sm:pl-10">
                        <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                        <input type="hidden" name="action" value="update_variant_stock">
                        <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                        <input type="hidden" name="variant_id" value="<?= (int)$variant['variant_id'] ?>">
                        <div>
                            <p class="text-sm font-medium text-gray-800"><?= merchantPortalEscape(trim((string)$variant['variant_name'] . ' ' . (string)$variant['size'])) ?></p>
                            <p class="mt-1 text-xs <?= (int)$variant['quantity'] <= $threshold ? 'font-semibold text-amber-700' : 'text-gray-500' ?>">
                                <?= (int)$variant['quantity'] ?> in stock · <?= (int)$variant['quantity'] <= $threshold ? 'Low stock' : 'In stock' ?>
                            </p>
                        </div>
                        <label class="text-sm font-medium text-gray-700">Quantity
                            <input type="number" min="0" max="1000000" name="quantity" value="<?= (int)$variant['quantity'] ?>" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                        </label>
                        <label class="text-sm font-medium text-gray-700">Availability
                            <select name="is_active" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                                <option value="1" <?= $variant['is_active'] === 1 ? 'selected' : '' ?>>Available</option>
                                <option value="0" <?= $variant['is_active'] !== 1 ? 'selected' : '' ?>>Unavailable</option>
                            </select>
                        </label>
                        <button class="rounded-lg border border-orange-300 px-4 py-2 font-semibold text-orange-700">Save variant</button>
                    </form>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php merchantPortalRenderFooter(); ?>
