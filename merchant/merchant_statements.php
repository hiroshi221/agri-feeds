<?php
require_once __DIR__ . '/check_merchant.php';
require_once __DIR__ . '/../merchant_portal_service.php';
require_once __DIR__ . '/merchant_layout.php';

header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
$statementId = filter_var($_GET['id'] ?? $_GET['export'] ?? null, FILTER_VALIDATE_INT);
$statement = null;
$lines = [];
if ($statementId && $statementId > 0) {
    $statementStmt = $conn->prepare("
        SELECT statement_id, merchant_id, period_start, period_end, status,
               product_subtotal_cents, commission_cents, payment_fee_cents,
               wallet_fee_cents, advertising_fees_cents, delivery_fees_info_cents,
               wallet_fee_enabled_snapshot, wallet_fee_rate_percent_snapshot, wallet_fee_base_rule_snapshot,
               total_deductions_cents, net_earnings_cents,
               settlement_schedule_snapshot, remittance_reference, paid_at, issued_at
        FROM merchant_statements
        WHERE statement_id = ? AND merchant_id = ? AND status IN ('Issued','Paid')
        LIMIT 1
    ");
    if (!$statementStmt) {
        error_log('Merchant statement access check could not be prepared: ' . $conn->error);
        http_response_code(500);
        exit('Unable to load statements.');
    }
    $statementStmt->bind_param('ii', $statementId, $merchantId);
    if (!$statementStmt->execute()) {
        error_log('Merchant statement access check failed: ' . $statementStmt->error);
        http_response_code(500);
        exit('Unable to load statements.');
    }
    $statement = $statementStmt->get_result()->fetch_assoc();
    if (!$statement) {
        http_response_code(404);
        exit('Statement not found.');
    }
    $linesStmt = $conn->prepare('SELECT line_type, order_id, description, service_date, product_subtotal_cents, commission_rate_percent, commission_cents, payment_fee_cents, wallet_fee_cents, delivery_fee_info_cents, amount_cents FROM merchant_statement_lines WHERE statement_id = ? ORDER BY line_number');
    if (!$linesStmt) {
        error_log('Merchant statement lines query could not be prepared: ' . $conn->error);
        http_response_code(500);
        exit('Unable to load statement details.');
    }
    $linesStmt->bind_param('i', $statementId);
    if (!$linesStmt->execute()) {
        error_log('Merchant statement lines query failed: ' . $linesStmt->error);
        http_response_code(500);
        exit('Unable to load statement details.');
    }
    $lines = $linesStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $walletFeeLabel = 'Digital wallet fee, '
        . rtrim(rtrim(number_format((float)$statement['wallet_fee_rate_percent_snapshot'], 2, '.', ''), '0'), '.')
        . '% on wallet-paid sales';

    if (isset($_GET['export'])) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="merchant-statement-' . (int)$statementId . '.csv"');
        $output = fopen('php://output', 'w');
        if ($output === false) {
            http_response_code(500);
            exit('Unable to export statement.');
        }
        $csvHeaders = ['Period', 'Line type', 'Order', 'Description', 'Date', 'Product subtotal', 'Commission rate', 'Commission', 'Payment fee'];
        if ((int)$statement['wallet_fee_enabled_snapshot'] === 1) {
            $csvHeaders[] = $walletFeeLabel;
        }
        $csvHeaders = array_merge($csvHeaders, ['Delivery fee (information only)', 'Advertising fee']);
        fputcsv($output, $csvHeaders);
        foreach ($lines as $line) {
            $csvRow = [
                merchantPortalCsvValue($statement['period_start'] . ' to ' . $statement['period_end']),
                merchantPortalCsvValue($line['line_type']),
                (int)($line['order_id'] ?? 0) ?: '',
                merchantPortalCsvValue($line['description']),
                merchantPortalCsvValue($line['service_date'] ?? ''),
                number_format((int)$line['product_subtotal_cents'] / 100, 2, '.', ''),
                number_format((float)$line['commission_rate_percent'], 2, '.', '') . '%',
                number_format((int)$line['commission_cents'] / 100, 2, '.', ''),
                number_format((int)$line['payment_fee_cents'] / 100, 2, '.', ''),
            ];
            if ((int)$statement['wallet_fee_enabled_snapshot'] === 1) {
                $csvRow[] = number_format((int)$line['wallet_fee_cents'] / 100, 2, '.', '');
            }
            $csvRow[] = number_format((int)$line['delivery_fee_info_cents'] / 100, 2, '.', '');
            $csvRow[] = $line['line_type'] === 'advertising' ? number_format((int)$line['amount_cents'] / 100, 2, '.', '') : '0.00';
            fputcsv($output, $csvRow);
        }
        $totalRow = [
            'Total',
            '',
            '',
            '',
            '',
            number_format((int)$statement['product_subtotal_cents'] / 100, 2, '.', ''),
            '',
            number_format((int)$statement['commission_cents'] / 100, 2, '.', ''),
            number_format((int)$statement['payment_fee_cents'] / 100, 2, '.', ''),
        ];
        if ((int)$statement['wallet_fee_enabled_snapshot'] === 1) {
            $totalRow[] = number_format((int)$statement['wallet_fee_cents'] / 100, 2, '.', '');
        }
        $totalRow[] = number_format((int)$statement['delivery_fees_info_cents'] / 100, 2, '.', '');
        $totalRow[] = number_format((int)$statement['advertising_fees_cents'] / 100, 2, '.', '');
        fputcsv($output, $totalRow);
        fputcsv($output, ['Total deductions', number_format((int)$statement['total_deductions_cents'] / 100, 2, '.', '')]);
        fputcsv($output, ['Net earnings', number_format((int)$statement['net_earnings_cents'] / 100, 2, '.', '')]);
        fclose($output);
        exit;
    }
}

$listStmt = $conn->prepare("
    SELECT statement_id, period_start, period_end, status, product_subtotal_cents,
           total_deductions_cents, net_earnings_cents, paid_at
    FROM merchant_statements
    WHERE merchant_id = ? AND status IN ('Issued','Paid')
    ORDER BY period_start DESC, statement_id DESC
");
if (!$listStmt) {
    error_log('Merchant statement list query could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load statements.');
}
$listStmt->bind_param('i', $merchantId);
if (!$listStmt->execute()) {
    error_log('Merchant statement list query failed: ' . $listStmt->error);
    http_response_code(500);
    exit('Unable to load statements.');
}
$statements = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);
merchantPortalRenderHeader('Statements', 'merchant_statements.php', $merchantStoreName);
?>
<div class="mb-5">
    <h1 class="text-2xl font-bold text-gray-900"><?= $statement ? 'Fee statement' : 'Statements & remittances' ?></h1>
    <p class="mt-1 text-sm text-gray-600">Only issued and paid statements are visible. Issued statements preserve the original order and fee snapshot.</p>
</div>
<?php if ($statement): ?>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm font-semibold text-gray-700">Period <?= merchantPortalEscape($statement['period_start']) ?> to <?= merchantPortalEscape($statement['period_end']) ?> · <?= merchantPortalEscape($statement['status']) ?></p>
        <div class="flex gap-2">
            <a href="merchant_statements.php?export=<?= (int)$statementId ?>" class="rounded-lg border border-orange-200 px-4 py-2 text-sm font-semibold text-orange-700">Download CSV</a>
            <button type="button" onclick="window.print()" class="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700">Print</button>
        </div>
    </div>
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <?php foreach ([
            'Product sales' => (int)$statement['product_subtotal_cents'],
            'Total deductions' => (int)$statement['total_deductions_cents'],
            'Net earnings' => (int)$statement['net_earnings_cents'],
            'Customer-paid delivery fee (information only)' => (int)$statement['delivery_fees_info_cents'],
        ] as $label => $amount): ?>
            <div class="rounded-xl border border-orange-100 bg-white p-4 shadow-sm">
                <p class="text-xs text-gray-500"><?= merchantPortalEscape($label) ?></p>
                <p class="mt-2 text-xl font-bold text-gray-900">₱<?= number_format($amount / 100, 2) ?></p>
            </div>
        <?php endforeach; ?>
    </section>
    <p class="mt-4 text-sm text-gray-600">Settlement schedule: <?= merchantPortalEscape($statement['settlement_schedule_snapshot']) ?><?= $statement['status'] === 'Paid' ? ' · Remitted ' . merchantPortalEscape($statement['paid_at']) . (!empty($statement['remittance_reference']) ? ' · Reference ' . merchantPortalEscape($statement['remittance_reference']) : '') : '' ?>.</p>
    <section class="mt-5 overflow-x-auto rounded-xl border border-orange-100 bg-white shadow-sm">
        <table class="w-full min-w-[900px] text-left text-sm">
            <thead class="bg-orange-50 text-xs uppercase text-gray-600">
                <tr><th class="p-3">Order / service</th><th class="p-3">Date</th><th class="p-3">Product subtotal</th><th class="p-3">Commission</th><th class="p-3">Payment fee</th><?php if ((int)$statement['wallet_fee_enabled_snapshot'] === 1): ?><th class="p-3"><?= merchantPortalEscape($walletFeeLabel) ?></th><?php endif; ?><th class="p-3">Delivery info only</th><th class="p-3">Advertising fee</th></tr>
            </thead>
            <tbody class="divide-y">
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td class="p-3 font-medium"><?= $line['line_type'] === 'order' && $line['order_id'] ? 'Order #' . (int)$line['order_id'] : merchantPortalEscape($line['description']) ?><br><span class="text-xs text-gray-500"><?= merchantPortalEscape($line['description']) ?></span></td>
                        <td class="p-3"><?= merchantPortalEscape($line['service_date'] ?? '') ?></td>
                        <td class="p-3">₱<?= number_format((int)$line['product_subtotal_cents'] / 100, 2) ?></td>
                        <td class="p-3">₱<?= number_format((int)$line['commission_cents'] / 100, 2) ?><br><span class="text-xs text-gray-500"><?= number_format((float)$line['commission_rate_percent'], 2) ?>%</span></td>
                        <td class="p-3">₱<?= number_format((int)$line['payment_fee_cents'] / 100, 2) ?></td>
                        <?php if ((int)$statement['wallet_fee_enabled_snapshot'] === 1): ?><td class="p-3">₱<?= number_format((int)$line['wallet_fee_cents'] / 100, 2) ?></td><?php endif; ?>
                        <td class="p-3">₱<?= number_format((int)$line['delivery_fee_info_cents'] / 100, 2) ?></td>
                        <td class="p-3">₱<?= number_format($line['line_type'] === 'advertising' ? (int)$line['amount_cents'] / 100 : 0, 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php if ((int)$statement['wallet_fee_enabled_snapshot'] === 1): ?>
        <p class="mt-3 text-xs text-gray-500"><?= merchantPortalEscape($statement['wallet_fee_base_rule_snapshot']) ?></p>
    <?php endif; ?>
<?php endif; ?>
<section class="mt-6 overflow-hidden rounded-xl border border-orange-100 bg-white shadow-sm">
    <h2 class="border-b border-orange-100 px-5 py-4 font-bold">Issued statements</h2>
    <?php if (!$statements): ?>
        <p class="p-5 text-sm text-gray-500">No statements have been issued to this store yet.</p>
    <?php else: ?>
        <div class="divide-y">
            <?php foreach ($statements as $row): ?>
                <a href="merchant_statements.php?id=<?= (int)$row['statement_id'] ?>" class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-orange-50/50">
                    <div>
                        <p class="font-semibold"><?= merchantPortalEscape($row['period_start']) ?> to <?= merchantPortalEscape($row['period_end']) ?></p>
                        <p class="mt-1 text-xs text-gray-500"><?= merchantPortalEscape($row['status']) ?><?= !empty($row['paid_at']) ? ' · Paid ' . merchantPortalEscape($row['paid_at']) : '' ?></p>
                    </div>
                    <div class="text-right text-sm"><p>Net earnings <strong>₱<?= number_format((int)$row['net_earnings_cents'] / 100, 2) ?></strong></p><p class="text-xs text-gray-500">Deductions ₱<?= number_format((int)$row['total_deductions_cents'] / 100, 2) ?></p></div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php merchantPortalRenderFooter(); ?>
