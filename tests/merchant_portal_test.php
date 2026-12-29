<?php

require_once __DIR__ . '/../merchant_portal_service.php';

function expectMerchant(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
    }
}

$failures = [];

$temporaryPassword = merchantPortalTemporaryPassword();
$passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
expectMerchant(
    strlen($temporaryPassword) >= 20 && password_verify($temporaryPassword, $passwordHash),
    'Temporary merchant passwords can be securely hashed and verified',
    $failures
);
expectMerchant(merchantPortalLoginLockMinutes(4) === 0 && merchantPortalLoginLockMinutes(5) === 15, 'Five failed attempts trigger a 15-minute lockout', $failures);
expectMerchant(merchantPortalCanAccessMerchant(7, 7), 'A merchant can access records scoped to its own store', $failures);
expectMerchant(!merchantPortalCanAccessMerchant(7, 8), 'Changing an order or statement ID cannot grant access to another merchant', $failures);
expectMerchant(
    merchantPortalSessionIsValid(['type' => 'merchant', 'merchant_id' => 7, 'merchant_account_id' => 3])
        && !merchantPortalSessionIsValid(['type' => 'admin', 'merchant_id' => 7, 'merchant_account_id' => 3])
        && !merchantPortalSessionIsValid(['type' => 'customer', 'merchant_id' => 7, 'merchant_account_id' => 3])
        && !profitSessionCanView('merchant')
        && profitSessionCanView('admin'),
    'Merchant and administrator/customer guards use distinct session types',
    $failures
);
expectMerchant(merchantPortalBarangay('12 Sample Street, Toril Proper, Davao City') === 'Toril Proper', 'Merchant order summaries extract only the configured delivery barangay', $failures);

$profitConfig = [
    'commission_bulk_percent' => '3.75',
    'commission_retail_percent' => '6.50',
    'commission_vet_percent' => '6.00',
    'commission_tools_percent' => '5.00',
    'commission_other_percent' => '2.00',
    'fixed_order_fee' => '10.00',
];
$portalConfig = [
    'wallet_fee_charged_to_merchant' => 1,
    'wallet_fee_rate_percent' => '1.50',
];
$orderRows = [
    [
        'order_id' => 101, 'order_key' => 'batch-a', 'order_date' => '2026-11-02',
        'category_name' => 'Commercial Feeds (Bulk)', 'subtotal_cents' => 10000,
        'delivery_fee_cents' => 500, 'order_total_cents' => 10500,
        'wallet_paid_cents' => 5250, 'payment_mode' => 'GCash+COD', 'status' => 'Completed',
    ],
    [
        'order_id' => 102, 'order_key' => 'batch-b', 'order_date' => '2026-11-03',
        'category_name' => 'Other Agricultural Products', 'subtotal_cents' => 20000,
        'delivery_fee_cents' => 1000, 'order_total_cents' => 21000,
        'wallet_paid_cents' => 0, 'payment_mode' => 'Cash on Delivery (COD)', 'status' => 'Completed',
    ],
    [
        'order_id' => 103, 'order_key' => 'batch-c', 'order_date' => '2026-11-04',
        'category_name' => 'Commercial Feeds (Bulk)', 'subtotal_cents' => 50000,
        'delivery_fee_cents' => 0, 'order_total_cents' => 50000,
        'wallet_paid_cents' => 50000, 'payment_mode' => 'GCash', 'status' => 'Cancelled',
    ],
    [
        'order_id' => 104, 'order_key' => 'batch-d', 'order_date' => '2026-11-05',
        'category_name' => 'Commercial Feeds (Bulk)', 'subtotal_cents' => 50000,
        'delivery_fee_cents' => 0, 'order_total_cents' => 50000,
        'wallet_paid_cents' => 50000, 'payment_mode' => 'GCash', 'status' => 'Refunded',
    ],
    [
        'order_id' => 105, 'order_key' => 'batch-e', 'order_date' => '2026-11-06',
        'category_name' => 'Commercial Feeds (Bulk)', 'subtotal_cents' => 25000,
        'delivery_fee_cents' => 0, 'order_total_cents' => 25000,
        'wallet_paid_cents' => 25000, 'payment_mode' => 'GCash', 'status' => 'Completed',
        'payment_status' => 'refunded',
    ],
];
$ads = [
    ['advertisement_id' => 44, 'service' => 'Sponsored Post', 'service_date' => '2026-11-06', 'amount_cents' => 25000],
];
$statement = merchantPortalBuildStatementLines($orderRows, $ads, $profitConfig, $portalConfig);
$lineAmounts = array_sum(array_column($statement['lines'], 'amount_cents'));
$profitCommission = calculateRevenueCommissionCents(10000, 'Commercial Feeds (Bulk)', $profitConfig)
    + calculateRevenueCommissionCents(20000, 'Other Agricultural Products', $profitConfig);
expectMerchant(
    $statement['totals']['product_subtotal_cents'] === 30000
        && $statement['totals']['commission_cents'] === $profitCommission
        && $statement['totals']['payment_fee_cents'] === calculatePaymentProcessingFeesCents(2, '10.00')
        && $statement['totals']['wallet_fee_cents'] === 75
        && $statement['totals']['advertising_fees_cents'] === 25000
        && $statement['totals']['delivery_fees_info_cents'] === 1500
        && $statement['totals']['total_deductions_cents'] === $lineAmounts
        && $statement['totals']['net_earnings_cents'] === 30000 - $lineAmounts,
    'Statement totals equal the order and advertising line amounts using profit-module commission and payment-fee helpers',
    $failures
);
expectMerchant(
    count($statement['lines']) === 3
        && $statement['lines'][0]['wallet_fee_cents'] === 75
        && $statement['lines'][1]['wallet_fee_cents'] === 0,
    'Cancelled/refunded orders are excluded and wallet fees apply only to wallet-paid order share',
    $failures
);
expectMerchant(
    merchantPortalWalletFeeCents(10000, 0, 10000, '1.50') === 0
        && merchantPortalWalletFeeCents(10000, 5000, 10000, '1.50') === 75,
    'Digital-wallet fee uses the product subtotal proportion paid by wallet with half-up cent rounding',
    $failures
);
$bankTransfer = merchantPortalBuildStatementLines([[
    'order_id' => 107, 'order_key' => 'batch-bank', 'order_date' => '2026-11-07',
    'category_name' => 'Commercial Feeds (Bulk)', 'subtotal_cents' => 10000,
    'delivery_fee_cents' => 0, 'order_total_cents' => 10000,
    'wallet_paid_cents' => 10000, 'payment_mode' => 'Bank Transfer', 'status' => 'Completed',
]], [], $profitConfig, $portalConfig);
expectMerchant($bankTransfer['totals']['wallet_fee_cents'] === 0, 'Bank-transfer and COD orders are not charged the digital-wallet fee', $failures);

$issuedSnapshot = $statement;
$changedConfig = $profitConfig;
$changedConfig['commission_bulk_percent'] = '10.00';
$afterRateChange = merchantPortalBuildStatementLines($orderRows, $ads, $changedConfig, $portalConfig);
expectMerchant(
    $issuedSnapshot['totals']['commission_cents'] === 775
        && $afterRateChange['totals']['commission_cents'] !== $issuedSnapshot['totals']['commission_cents'],
    'An issued statement value snapshot remains unchanged after commission rates change',
    $failures
);
$walletDisabled = merchantPortalBuildStatementLines($orderRows, $ads, $profitConfig, [
    'wallet_fee_charged_to_merchant' => 0,
    'wallet_fee_rate_percent' => '1.50',
]);
expectMerchant($walletDisabled['totals']['wallet_fee_cents'] === 0, 'The wallet fee defaults to no charge when its config flag is off', $failures);

$migration = file_get_contents(__DIR__ . '/../db/add_merchant_portal.sql');
expectMerchant(
    is_string($migration)
        && !preg_match('/subscription/i', $migration)
        && str_contains($migration, 'wallet_fee_charged_to_merchant TINYINT(1) NOT NULL DEFAULT 0')
        && str_contains($migration, "settlement_schedule VARCHAR(40) NOT NULL DEFAULT 'monthly'"),
    'Merchant portal schema adds no subscription fields and defaults wallet fees off and settlement monthly',
    $failures
);
$orderPage = file_get_contents(__DIR__ . '/../merchant/merchant_orders.php');
$statementPage = file_get_contents(__DIR__ . '/../merchant/merchant_statements.php');
$portalFiles = glob(__DIR__ . '/../merchant/*.php') ?: [];
$requestMerchantId = false;
foreach ($portalFiles as $portalFile) {
    $source = file_get_contents($portalFile);
    if (is_string($source) && preg_match('/\$_(?:GET|POST)\s*\[\s*[\'"]merchant_id[\'"]\s*\]/', $source)) {
        $requestMerchantId = true;
        break;
    }
}
expectMerchant(
    is_string($orderPage)
        && str_contains($orderPage, 'WHERE co.id = ? AND $merchantExpression = ?')
        && str_contains($orderPage, 'WHERE $merchantExpression = ? AND co.status <>')
        && is_string($statementPage)
        && str_contains($statementPage, 'WHERE statement_id = ? AND merchant_id = ?')
        && !$requestMerchantId,
    'Order and statement IDs are owner-scoped in prepared queries and merchant IDs are never accepted from request parameters',
    $failures
);
expectMerchant(
    is_string(file_get_contents(__DIR__ . '/../admin/merchant_statements.php'))
        && !preg_match('/(?:UPDATE|DELETE\s+FROM)\s+merchant_statement_lines/i', file_get_contents(__DIR__ . '/../admin/merchant_statements.php')),
    'Admin portal code does not edit or delete immutable statement lines',
    $failures
);

if ($failures) {
    fwrite(STDERR, "Merchant portal test failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "Merchant portal tests passed.\n";
