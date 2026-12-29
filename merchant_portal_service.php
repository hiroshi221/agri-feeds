<?php

require_once __DIR__ . '/partner_profit_equity_service.php';

function merchantPortalCanViewSessionType(string $type): bool
{
    return $type === 'merchant';
}

function merchantPortalSessionIsValid(array $session): bool
{
    return merchantPortalCanViewSessionType((string)($session['type'] ?? ''))
        && (int)($session['merchant_id'] ?? 0) > 0
        && (int)($session['merchant_account_id'] ?? 0) > 0;
}

function merchantPortalCanAccessMerchant(int $sessionMerchantId, int $recordMerchantId): bool
{
    return $sessionMerchantId > 0 && $sessionMerchantId === $recordMerchantId;
}

function merchantPortalLoginLockMinutes(int $failedAttempts): int
{
    return $failedAttempts >= 5 ? 15 : 0;
}

function merchantPortalTemporaryPassword(): string
{
    return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
}

function merchantPortalEscape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function merchantPortalCsvValue(mixed $value): string
{
    $text = (string)$value;
    return preg_match('/^[\s]*[=+\-@]/', $text) ? "'" . $text : $text;
}

function merchantPortalOrderMerchantExpression(mysqli $conn): string
{
    $hasStoreId = merchantPortalColumnExists($conn, 'customer_orders', 'store_id');

    return $hasStoreId
        ? 'COALESCE(NULLIF(co.store_id, 0), NULLIF(co.merchant_id, 0), p.merchant_id)'
        : 'COALESCE(NULLIF(co.merchant_id, 0), p.merchant_id)';
}

function merchantPortalColumnExists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Unable to inspect merchant order schema.');
    }
    $stmt->bind_param('ss', $table, $column);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to inspect merchant order schema.');
    }
    return (bool)$stmt->get_result()->fetch_row();
}

function merchantPortalBarangay(?string $address): string
{
    if ($address !== null && preg_match('/(?:^|,\s*)Barangay\s+([^,]+)/i', $address, $matches)) {
        return trim($matches[1]);
    }
    if ($address !== null) {
        $parts = array_map('trim', explode(',', $address));
        foreach ($parts as $part) {
            if ($part !== '' && preg_match('/^(Bato|Bayabas|Binugao|Camansi|Catigan|Crossing Bayabas|Daliao|Daliaon Plantation|Eden|Kilate|Lizada|Lubogan|Marapangi|Mulig|Sibulan|Sirawan|Tagluno|Tibuloy|Toril Proper|Tungkalan)$/i', $part)) {
                return $part;
            }
        }
    }
    return 'Not provided';
}

function merchantPortalDeliveryBarangayExpression(mysqli $conn): string
{
    $hasBarangay = merchantPortalColumnExists($conn, 'customer_orders', 'delivery_barangay');
    return $hasBarangay ? 'co.delivery_barangay' : 'co.delivery_address';
}

function merchantPortalWalletFeeCents(
    int $productSubtotalCents,
    int $walletPaidCents,
    int $orderTotalCents,
    string|int $ratePercent
): int {
    if ($productSubtotalCents <= 0 || $walletPaidCents <= 0 || $orderTotalCents <= 0) {
        return 0;
    }
    $walletPaidCents = min($walletPaidCents, $orderTotalCents);
    $rateBps = profitRateToBasisPoints((string)$ratePercent);
    if ($rateBps > 10000) {
        throw new InvalidArgumentException('Digital-wallet fee rate cannot exceed 100%.');
    }
    $walletShareOfSubtotalCents = profitRoundRatioHalfUp(
        $productSubtotalCents,
        $walletPaidCents,
        $orderTotalCents
    );
    return profitRoundRatioHalfUp(
        $walletShareOfSubtotalCents,
        $rateBps,
        10000
    );
}

function merchantPortalBuildStatementLines(
    array $orders,
    array $advertisingEntries,
    array $profitConfig,
    array $portalConfig
): array {
    $grouped = [];
    foreach ($orders as $order) {
        if (
            ($order['status'] ?? 'Completed') !== 'Completed'
            || strtolower((string)($order['payment_status'] ?? '')) === 'refunded'
        ) {
            continue;
        }
        $key = (string)($order['order_key'] ?? ('order-' . (int)($order['order_id'] ?? 0)));
        $category = (string)($order['category_name'] ?? '');
        $row = $grouped[$key] ?? [
            'order_id' => (int)($order['order_id'] ?? 0),
            'order_date' => (string)($order['order_date'] ?? ''),
            'subtotal_cents' => 0,
            'delivery_fee_cents' => 0,
            'order_total_cents' => 0,
            'wallet_paid_cents' => 0,
            'payment_mode' => (string)($order['payment_mode'] ?? ''),
            'categories' => [],
        ];
        $row['order_id'] = min($row['order_id'] ?: PHP_INT_MAX, (int)($order['order_id'] ?? 0));
        $row['subtotal_cents'] += (int)($order['subtotal_cents'] ?? 0);
        $row['delivery_fee_cents'] = max($row['delivery_fee_cents'], (int)($order['delivery_fee_cents'] ?? 0));
        $row['order_total_cents'] = max($row['order_total_cents'], (int)($order['order_total_cents'] ?? 0));
        $row['wallet_paid_cents'] = max($row['wallet_paid_cents'], (int)($order['wallet_paid_cents'] ?? 0));
        if (!isset($row['categories'][$category])) {
            $row['categories'][$category] = 0;
        }
        $row['categories'][$category] += (int)($order['subtotal_cents'] ?? 0);
        $grouped[$key] = $row;
    }

    $lines = [];
    $totals = [
        'product_subtotal_cents' => 0,
        'commission_cents' => 0,
        'payment_fee_cents' => 0,
        'wallet_fee_cents' => 0,
        'advertising_fees_cents' => 0,
        'delivery_fees_info_cents' => 0,
        'total_deductions_cents' => 0,
        'net_earnings_cents' => 0,
    ];
    $walletFeeEnabled = (int)($portalConfig['wallet_fee_charged_to_merchant'] ?? 0) === 1;
    $walletRate = (string)($portalConfig['wallet_fee_rate_percent'] ?? '1.50');
    $lineNumber = 0;

    foreach ($grouped as $orderKey => $order) {
        $commissionCents = 0;
        foreach ($order['categories'] as $category => $subtotalCents) {
            $commissionCents += calculateRevenueCommissionCents($subtotalCents, $category, $profitConfig);
        }
        $paymentMode = strtolower(str_replace([' ', '(', ')'], '', $order['payment_mode']));
        $walletPaidCents = str_contains($paymentMode, 'gcash') ? $order['wallet_paid_cents'] : 0;
        $walletFeeCents = $walletFeeEnabled
            ? merchantPortalWalletFeeCents(
                $order['subtotal_cents'],
                $walletPaidCents,
                $order['order_total_cents'],
                $walletRate
            )
            : 0;
        $paymentFeeCents = calculatePaymentProcessingFeesCents(1, (string)($profitConfig['fixed_order_fee'] ?? '0.00'));
        $effectiveRate = $order['subtotal_cents'] > 0
            ? number_format(($commissionCents * 100) / $order['subtotal_cents'], 2, '.', '')
            : '0.00';
        $deductions = $commissionCents + $paymentFeeCents + $walletFeeCents;
        $line = [
            'line_number' => ++$lineNumber,
            'line_type' => 'order',
            'order_id' => $order['order_id'],
            'description' => 'Completed order #' . $order['order_id'],
            'service_date' => $order['order_date'],
            'product_subtotal_cents' => $order['subtotal_cents'],
            'commission_rate_percent' => $effectiveRate,
            'commission_cents' => $commissionCents,
            'payment_fee_cents' => $paymentFeeCents,
            'wallet_fee_cents' => $walletFeeCents,
            'delivery_fee_info_cents' => $order['delivery_fee_cents'],
            'amount_cents' => $deductions,
            'details_json' => json_encode([
                'order_key' => $orderKey,
                'wallet_paid_cents' => $walletPaidCents,
                'order_total_cents' => $order['order_total_cents'],
            ], JSON_THROW_ON_ERROR),
        ];
        $lines[] = $line;
        $totals['product_subtotal_cents'] += $order['subtotal_cents'];
        $totals['commission_cents'] += $commissionCents;
        $totals['payment_fee_cents'] += $paymentFeeCents;
        $totals['wallet_fee_cents'] += $walletFeeCents;
        $totals['delivery_fees_info_cents'] += $order['delivery_fee_cents'];
        $totals['total_deductions_cents'] += $deductions;
        $totals['net_earnings_cents'] += $order['subtotal_cents'] - $deductions;
    }

    foreach ($advertisingEntries as $entry) {
        $amountCents = (int)($entry['amount_cents'] ?? 0);
        $lines[] = [
            'line_number' => ++$lineNumber,
            'line_type' => 'advertising',
            'order_id' => null,
            'description' => (string)($entry['service'] ?? 'Advertising service'),
            'service_date' => (string)($entry['service_date'] ?? ''),
            'product_subtotal_cents' => 0,
            'commission_rate_percent' => '0.00',
            'commission_cents' => 0,
            'payment_fee_cents' => 0,
            'wallet_fee_cents' => 0,
            'delivery_fee_info_cents' => 0,
            'amount_cents' => $amountCents,
            'details_json' => json_encode([
                'advertisement_id' => (int)($entry['advertisement_id'] ?? 0),
            ], JSON_THROW_ON_ERROR),
        ];
        $totals['advertising_fees_cents'] += $amountCents;
        $totals['total_deductions_cents'] += $amountCents;
        $totals['net_earnings_cents'] -= $amountCents;
    }

    return ['lines' => $lines, 'totals' => $totals];
}

function merchantPortalLoadConfig(mysqli $conn): array
{
    $result = $conn->query('SELECT * FROM merchant_portal_config WHERE config_id = 1 LIMIT 1');
    if (!$result) {
        throw new RuntimeException('Unable to load merchant portal configuration.');
    }
    $row = $result->fetch_assoc();
    if (!$row) {
        throw new RuntimeException('Merchant portal configuration is missing. Apply the merchant portal migration.');
    }
    if (
        !in_array((int)$row['wallet_fee_charged_to_merchant'], [0, 1], true)
        || !preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', (string)$row['wallet_fee_rate_percent'])
        || (float)$row['wallet_fee_rate_percent'] > 100
        || !in_array((string)$row['settlement_schedule'], ['weekly', 'biweekly', 'monthly'], true)
    ) {
        throw new RuntimeException('Merchant portal configuration contains invalid values.');
    }
    return $row;
}

function merchantPortalFetchStatementData(mysqli $conn, int $merchantId, string $start, string $end): array
{
    $merchantExpression = merchantPortalOrderMerchantExpression($conn);
    $hasDeliveryDiscount = merchantPortalColumnExists($conn, 'customer_orders', 'delivery_discount');
    $discountExpression = $hasDeliveryDiscount ? 'COALESCE(MAX(o2.delivery_discount), 0)' : '0';
    $rowDiscountExpression = $hasDeliveryDiscount ? 'COALESCE(co.delivery_discount, 0)' : '0';
    $batchCondition = "((COALESCE(NULLIF(co.batch_id, ''), '') <> '' AND o2.batch_id = co.batch_id) OR (COALESCE(NULLIF(co.batch_id, ''), '') = '' AND o2.id = co.id))";
    $sql = "
        SELECT co.id AS order_id,
               COALESCE(NULLIF(co.batch_id, ''), CONCAT('order-', co.id)) AS order_key,
               DATE(COALESCE(co.delivered_at, co.updated_at, co.created_at)) AS order_date,
               COALESCE(pc.category_name, '') AS category_name,
               CAST(ROUND(co.price * co.quantity * 100, 0) AS SIGNED) AS subtotal_cents,
               CAST(ROUND(GREATEST(0, COALESCE(co.delivery_fee, 0) - $rowDiscountExpression) * 100, 0) AS SIGNED) AS delivery_fee_cents,
               co.payment_mode,
               CAST(ROUND(COALESCE((
                   SELECT SUM(o2.down_payment_amount) * 100
                   FROM customer_orders o2
                   WHERE $batchCondition AND o2.status = 'Completed'
               ), 0), 0) AS SIGNED) AS wallet_paid_cents,
               CAST(ROUND(COALESCE((
                   SELECT GREATEST(0, SUM(o2.price * o2.quantity) + MAX(o2.delivery_fee) - $discountExpression) * 100
                   FROM customer_orders o2
                   WHERE $batchCondition AND o2.status = 'Completed'
               ), 0), 0) AS SIGNED) AS order_total_cents
        FROM customer_orders co
        INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
        LEFT JOIN product_category pc ON pc.category_id = p.category_id
        WHERE $merchantExpression = ?
          AND co.status = 'Completed'
          AND LOWER(COALESCE(co.payment_status, '')) <> 'refunded'
          AND NOT EXISTS (
              SELECT 1
              FROM order_payments op
              INNER JOIN customer_orders refunded_order ON refunded_order.id = op.order_id
              WHERE op.status = 'refunded'
                AND (
                    (COALESCE(NULLIF(co.batch_id, ''), '') <> '' AND refunded_order.batch_id = co.batch_id)
                    OR (COALESCE(NULLIF(co.batch_id, ''), '') = '' AND refunded_order.id = co.id)
                )
          )
          AND COALESCE(co.delivered_at, co.updated_at, co.created_at) >= ?
          AND COALESCE(co.delivered_at, co.updated_at, co.created_at) < ?
        ORDER BY order_key, co.id
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare completed merchant orders.');
    }
    $stmt->bind_param('iss', $merchantId, $start, $end);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load completed merchant orders.');
    }
    $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $adsStmt = $conn->prepare("
        SELECT advertisement_id, service, service_date,
               CAST(ROUND(amount * 100, 0) AS SIGNED) AS amount_cents
        FROM profit_advertisements
        WHERE merchant_id = ? AND demo_id IS NULL AND service_date >= ? AND service_date < ?
        ORDER BY service_date, advertisement_id
    ");
    if (!$adsStmt) {
        throw new RuntimeException('Unable to prepare merchant advertising fees.');
    }
    $adsStmt->bind_param('iss', $merchantId, $start, $end);
    if (!$adsStmt->execute()) {
        throw new RuntimeException('Unable to load merchant advertising fees.');
    }
    $advertising = $adsStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $portalConfig = merchantPortalLoadConfig($conn);
    $statement = merchantPortalBuildStatementLines(
        $orders,
        $advertising,
        loadPartnerProfitConfig($conn),
        $portalConfig
    );
    $statement['portal_config'] = $portalConfig;
    return $statement;
}
