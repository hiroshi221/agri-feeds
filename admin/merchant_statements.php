<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../merchant_portal_service.php';

function merchantStatementAudit(mysqli $conn, ?int $merchantId, ?int $statementId, int $adminId, string $action, array $details): void
{
    $stmt = $conn->prepare('INSERT INTO merchant_statement_audit (merchant_id, statement_id, admin_id, action, details_json) VALUES (?, ?, ?, ?, ?)');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare merchant statement audit.');
    }
    $detailsJson = json_encode($details, JSON_THROW_ON_ERROR);
    $stmt->bind_param('iiiss', $merchantId, $statementId, $adminId, $action, $detailsJson);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to save merchant statement audit.');
    }
}

$requiredTables = ['merchant_accounts', 'merchant_statements', 'merchant_statement_lines', 'merchant_statement_audit', 'merchant_portal_config'];
foreach ($requiredTables as $tableName) {
    $tableCheck = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
    if (!$tableCheck) {
        error_log('Merchant portal table check could not be prepared: ' . $conn->error);
        http_response_code(503);
        exit('Merchant portal is temporarily unavailable.');
    }
    $tableCheck->bind_param('s', $tableName);
    if (!$tableCheck->execute() || !$tableCheck->get_result()->fetch_row()) {
        http_response_code(503);
        exit('Apply db/add_merchant_portal.sql before using merchant statements.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $action = (string)($_POST['action'] ?? '');
    $adminId = (int)$_SESSION['admin_id'];
    try {
        $conn->begin_transaction();
        if ($action === 'save_config') {
            $walletEnabled = isset($_POST['wallet_fee_charged_to_merchant']) ? 1 : 0;
            $walletRate = trim((string)($_POST['wallet_fee_rate_percent'] ?? '1.50'));
            $schedule = (string)($_POST['settlement_schedule'] ?? 'monthly');
            if (!preg_match('/^\d{1,2}(?:\.\d{1,2})?$/', $walletRate) || (float)$walletRate > 100) {
                throw new DomainException('Enter a wallet fee rate from 0 to 100 with up to two decimals.');
            }
            if (!in_array($schedule, ['weekly', 'biweekly', 'monthly'], true)) {
                throw new DomainException('Choose a valid settlement schedule.');
            }
            $configStmt = $conn->prepare('UPDATE merchant_portal_config SET wallet_fee_charged_to_merchant = ?, wallet_fee_rate_percent = ?, settlement_schedule = ?, updated_by = ? WHERE config_id = 1');
            if (!$configStmt) {
                throw new RuntimeException('Unable to prepare merchant settings update.');
            }
            $configStmt->bind_param('issi', $walletEnabled, $walletRate, $schedule, $adminId);
            if (!$configStmt->execute()) {
                throw new RuntimeException('Unable to save merchant settings.');
            }
            merchantStatementAudit($conn, null, null, $adminId, 'config_updated', [
                'wallet_fee_charged_to_merchant' => $walletEnabled,
                'wallet_fee_rate_percent' => $walletRate,
                'settlement_schedule' => $schedule,
            ]);
            $success = 'Merchant portal settings saved.';
        } elseif ($action === 'generate') {
            $month = trim((string)($_POST['period_month'] ?? ''));
            $period = DateTimeImmutable::createFromFormat('!Y-m', $month);
            if (!$period || $period->format('Y-m') !== $month) {
                throw new DomainException('Choose a valid statement month.');
            }
            $start = $period->format('Y-m-01');
            $end = $period->modify('last day of this month')->format('Y-m-d');
            $merchantId = filter_var($_POST['merchant_id'] ?? '0', FILTER_VALIDATE_INT);
            if ($merchantId === false || $merchantId < 0) {
                throw new DomainException('Choose a valid merchant store.');
            }
            if ((int)$merchantId === 0) {
                $storeStmt = $conn->prepare('SELECT merchant_id FROM partner_stores ORDER BY merchant_id');
                if (!$storeStmt || !$storeStmt->execute()) {
                    throw new RuntimeException('Unable to load merchant stores.');
                }
                $storeIds = array_map(static fn(array $row): int => (int)$row['merchant_id'], $storeStmt->get_result()->fetch_all(MYSQLI_ASSOC));
            } else {
                $storeStmt = $conn->prepare('SELECT merchant_id FROM partner_stores WHERE merchant_id = ? LIMIT 1');
                if (!$storeStmt) {
                    throw new RuntimeException('Unable to prepare merchant store check.');
                }
                $storeStmt->bind_param('i', $merchantId);
                if (!$storeStmt->execute()) {
                    throw new RuntimeException('Unable to load the selected merchant store.');
                }
                $storeIds = array_map(static fn(array $row): int => (int)$row['merchant_id'], $storeStmt->get_result()->fetch_all(MYSQLI_ASSOC));
                if (!$storeIds) {
                    throw new DomainException('Select an active merchant store.');
                }
            }
            $insertStmt = $conn->prepare("INSERT IGNORE INTO merchant_statements (merchant_id, period_start, period_end, status) VALUES (?, ?, ?, 'Draft')");
            if (!$insertStmt) {
                throw new RuntimeException('Unable to prepare statement generation.');
            }
            foreach ($storeIds as $storeId) {
                $insertStmt->bind_param('iss', $storeId, $start, $end);
                if (!$insertStmt->execute()) {
                    throw new RuntimeException('Unable to generate merchant statements.');
                }
            }
            merchantStatementAudit($conn, (int)$merchantId > 0 ? (int)$merchantId : null, null, $adminId, 'statements_generated', [
                'period_start' => $start,
                'period_end' => $end,
                'merchant_count' => count($storeIds),
            ]);
            $success = 'Draft statements generated. Review and issue each statement to create its immutable snapshot.';
        } elseif ($action === 'issue') {
            $statementId = filter_var($_POST['statement_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$statementId || $statementId < 1) {
                throw new DomainException('Select a valid statement.');
            }
            $lockStmt = $conn->prepare('SELECT statement_id, merchant_id, period_start, period_end, status FROM merchant_statements WHERE statement_id = ? FOR UPDATE');
            if (!$lockStmt) {
                throw new RuntimeException('Unable to prepare statement lock.');
            }
            $lockStmt->bind_param('i', $statementId);
            if (!$lockStmt->execute()) {
                throw new RuntimeException('Unable to load the statement.');
            }
            $statement = $lockStmt->get_result()->fetch_assoc();
            if (!$statement || $statement['status'] !== 'Draft') {
                throw new DomainException('Only a draft statement can be issued.');
            }
            $data = merchantPortalFetchStatementData(
                $conn,
                (int)$statement['merchant_id'],
                (string)$statement['period_start'],
                (new DateTimeImmutable((string)$statement['period_end']))->modify('+1 day')->format('Y-m-d')
            );
            $lineStmt = $conn->prepare('INSERT INTO merchant_statement_lines (statement_id, line_number, line_type, order_id, description, service_date, product_subtotal_cents, commission_rate_percent, commission_cents, payment_fee_cents, wallet_fee_cents, delivery_fee_info_cents, amount_cents, details_json) VALUES (?, ?, ?, ?, ?, NULLIF(?, \'\'), ?, ?, ?, ?, ?, ?, ?, ?)');
            if (!$lineStmt) {
                throw new RuntimeException('Unable to prepare statement snapshot lines.');
            }
            foreach ($data['lines'] as $line) {
                $lineNumber = (int)$line['line_number'];
                $lineType = (string)$line['line_type'];
                $orderId = $line['order_id'];
                $description = (string)$line['description'];
                $serviceDate = (string)$line['service_date'];
                $subtotal = (int)$line['product_subtotal_cents'];
                $rate = (string)$line['commission_rate_percent'];
                $commission = (int)$line['commission_cents'];
                $paymentFee = (int)$line['payment_fee_cents'];
                $walletFee = (int)$line['wallet_fee_cents'];
                $deliveryInfo = (int)$line['delivery_fee_info_cents'];
                $amount = (int)$line['amount_cents'];
                $details = (string)$line['details_json'];
                $lineStmt->bind_param('iisissisiiiiis', $statementId, $lineNumber, $lineType, $orderId, $description, $serviceDate, $subtotal, $rate, $commission, $paymentFee, $walletFee, $deliveryInfo, $amount, $details);
                if (!$lineStmt->execute()) {
                    throw new RuntimeException('Unable to save statement snapshot lines.');
                }
            }
            $totals = $data['totals'];
            $portalConfig = $data['portal_config'];
            $schedule = (string)$portalConfig['settlement_schedule'];
            $walletFeeEnabled = (int)$portalConfig['wallet_fee_charged_to_merchant'];
            $walletFeeRate = (string)$portalConfig['wallet_fee_rate_percent'];
            $walletFeeBaseRule = (string)$portalConfig['wallet_fee_base_rule'];
            $updateStmt = $conn->prepare("UPDATE merchant_statements SET status = 'Issued', product_subtotal_cents = ?, commission_cents = ?, payment_fee_cents = ?, wallet_fee_cents = ?, advertising_fees_cents = ?, delivery_fees_info_cents = ?, wallet_fee_enabled_snapshot = ?, wallet_fee_rate_percent_snapshot = ?, wallet_fee_base_rule_snapshot = ?, total_deductions_cents = ?, net_earnings_cents = ?, settlement_schedule_snapshot = ?, issued_at = NOW() WHERE statement_id = ? AND status = 'Draft'");
            if (!$updateStmt) {
                throw new RuntimeException('Unable to prepare statement issue.');
            }
            $updateStmt->bind_param(
                'iiiiiiissiisi',
                $totals['product_subtotal_cents'],
                $totals['commission_cents'],
                $totals['payment_fee_cents'],
                $totals['wallet_fee_cents'],
                $totals['advertising_fees_cents'],
                $totals['delivery_fees_info_cents'],
                $walletFeeEnabled,
                $walletFeeRate,
                $walletFeeBaseRule,
                $totals['total_deductions_cents'],
                $totals['net_earnings_cents'],
                $schedule,
                $statementId
            );
            if (!$updateStmt->execute() || $updateStmt->affected_rows !== 1) {
                throw new RuntimeException('Unable to issue the merchant statement.');
            }
            merchantStatementAudit($conn, (int)$statement['merchant_id'], (int)$statementId, $adminId, 'statement_issued', $totals);
            $success = 'Statement issued with a locked transaction and fee snapshot.';
        } elseif ($action === 'mark_paid') {
            $statementId = filter_var($_POST['statement_id'] ?? null, FILTER_VALIDATE_INT);
            $paidDate = trim((string)($_POST['paid_date'] ?? ''));
            $reference = trim((string)($_POST['remittance_reference'] ?? ''));
            $validDate = DateTimeImmutable::createFromFormat('!Y-m-d', $paidDate);
            if (!$statementId || $statementId < 1 || !$validDate || $validDate->format('Y-m-d') !== $paidDate || strlen($reference) > 120) {
                throw new DomainException('Enter a valid payment date, statement, and remittance reference (120 characters maximum).');
            }
            $lockStmt = $conn->prepare('SELECT merchant_id, status FROM merchant_statements WHERE statement_id = ? FOR UPDATE');
            if (!$lockStmt) {
                throw new RuntimeException('Unable to prepare paid-status check.');
            }
            $lockStmt->bind_param('i', $statementId);
            if (!$lockStmt->execute()) {
                throw new RuntimeException('Unable to load the statement.');
            }
            $statement = $lockStmt->get_result()->fetch_assoc();
            if (!$statement || $statement['status'] !== 'Issued') {
                throw new DomainException('Only an issued statement can be marked paid.');
            }
            $paidAt = $paidDate . ' 00:00:00';
            $paidStmt = $conn->prepare("UPDATE merchant_statements SET status = 'Paid', paid_at = ?, remittance_reference = ? WHERE statement_id = ? AND status = 'Issued'");
            if (!$paidStmt) {
                throw new RuntimeException('Unable to prepare remittance update.');
            }
            $paidStmt->bind_param('ssi', $paidAt, $reference, $statementId);
            if (!$paidStmt->execute() || $paidStmt->affected_rows !== 1) {
                throw new RuntimeException('Unable to mark the statement paid.');
            }
            merchantStatementAudit($conn, (int)$statement['merchant_id'], (int)$statementId, $adminId, 'statement_paid', [
                'paid_at' => $paidAt,
                'remittance_reference' => $reference,
            ]);
            $success = 'Statement marked paid.';
        } else {
            throw new DomainException('Choose a valid merchant statement action.');
        }
        $conn->commit();
        $_SESSION['merchant_statement_flash'] = ['success' => $success];
    } catch (DomainException $error) {
        $conn->rollback();
        $_SESSION['merchant_statement_flash'] = ['error' => $error->getMessage()];
    } catch (Throwable $error) {
        $conn->rollback();
        error_log('Merchant statement action failed: ' . $error->getMessage());
        $_SESSION['merchant_statement_flash'] = ['error' => 'Unable to complete that action. Check the database schema and PHP error log.'];
    }
    $month = rawurlencode(trim((string)($_POST['period_month'] ?? $_GET['period_month'] ?? date('Y-m'))));
    header('Location: merchant_statements.php?period_month=' . $month);
    exit;
}

$month = trim((string)($_GET['period_month'] ?? date('Y-m')));
$period = DateTimeImmutable::createFromFormat('!Y-m', $month);
if (!$period || $period->format('Y-m') !== $month) {
    $period = new DateTimeImmutable(date('Y-m-01'));
    $month = $period->format('Y-m');
}
$start = $period->format('Y-m-01');
$end = $period->modify('+1 month')->format('Y-m-01');
$merchantFilter = filter_var($_GET['merchant_id'] ?? '0', FILTER_VALIDATE_INT);
$merchantFilter = $merchantFilter === false || $merchantFilter < 0 ? 0 : (int)$merchantFilter;
$statusFilter = (string)($_GET['status'] ?? '');
$statusFilter = in_array($statusFilter, ['Draft', 'Issued', 'Paid'], true) ? $statusFilter : '';
$where = "WHERE ms.period_start >= ? AND ms.period_start < ?
          AND (? = 0 OR ms.merchant_id = ?)
          AND (? = '' OR ms.status = ?)";
$statementLimit = isset($_GET['export']) ? '' : 'LIMIT 500';
$rowsStmt = $conn->prepare("
    SELECT ms.statement_id, ms.merchant_id, ps.business_name, ms.period_start, ms.period_end, ms.status,
           ms.product_subtotal_cents, ms.commission_cents, ms.payment_fee_cents, ms.wallet_fee_cents,
           ms.wallet_fee_enabled_snapshot, ms.wallet_fee_rate_percent_snapshot,
           ms.advertising_fees_cents, ms.delivery_fees_info_cents,
           ms.total_deductions_cents, ms.net_earnings_cents,
           ms.settlement_schedule_snapshot, ms.paid_at, ms.remittance_reference
    FROM merchant_statements ms
    INNER JOIN partner_stores ps ON ps.merchant_id = ms.merchant_id
    $where
    ORDER BY ps.business_name, ms.statement_id
    $statementLimit
");
if (!$rowsStmt) {
    error_log('Merchant statement listing could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load merchant statements.');
}
$rowsStmt->bind_param('ssiiss', $start, $end, $merchantFilter, $merchantFilter, $statusFilter, $statusFilter);
if (!$rowsStmt->execute()) {
    error_log('Merchant statement listing failed: ' . $rowsStmt->error);
    http_response_code(500);
    exit('Unable to load merchant statements.');
}
$statements = $rowsStmt->get_result()->fetch_all(MYSQLI_ASSOC);

if (isset($_GET['export'])) {
    try {
        merchantStatementAudit($conn, $merchantFilter > 0 ? $merchantFilter : null, null, (int)$_SESSION['admin_id'], 'statements_exported', [
            'period_month' => $month,
            'merchant_id' => $merchantFilter > 0 ? $merchantFilter : null,
            'status' => $statusFilter,
            'row_count' => count($statements),
        ]);
    } catch (Throwable $error) {
        error_log('Merchant statement export audit failed: ' . $error->getMessage());
        http_response_code(500);
        exit('Unable to record the CSV export audit.');
    }
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="merchant-statements-' . preg_replace('/[^0-9-]/', '', $month) . '.csv"');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        http_response_code(500);
        exit('Unable to export merchant statements.');
    }
    $includeWalletFee = count(array_filter($statements, static fn(array $row): bool => (int)$row['wallet_fee_enabled_snapshot'] === 1)) > 0;
    $csvHeaders = ['Merchant', 'Period start', 'Period end', 'Product sales', 'Commission', 'Payment fee'];
    if ($includeWalletFee) {
        $csvHeaders[] = 'Digital wallet fee, merchant-configured rate';
    }
    $csvHeaders = array_merge($csvHeaders, ['Advertising fees', 'Delivery fee (information only)', 'Total deductions', 'Net earnings', 'Status', 'Settlement schedule', 'Paid at', 'Remittance reference']);
    fputcsv($output, $csvHeaders);
    foreach ($statements as $row) {
        $csvRow = [
            merchantPortalCsvValue($row['business_name']),
            merchantPortalCsvValue($row['period_start']),
            merchantPortalCsvValue($row['period_end']),
            number_format((int)$row['product_subtotal_cents'] / 100, 2, '.', ''),
            number_format((int)$row['commission_cents'] / 100, 2, '.', ''),
            number_format((int)$row['payment_fee_cents'] / 100, 2, '.', ''),
        ];
        if ($includeWalletFee) {
            $csvRow[] = (int)$row['wallet_fee_enabled_snapshot'] === 1
                ? number_format((int)$row['wallet_fee_cents'] / 100, 2, '.', '')
                : '';
        }
        $csvRow = array_merge($csvRow, [
            number_format((int)$row['advertising_fees_cents'] / 100, 2, '.', ''),
            number_format((int)$row['delivery_fees_info_cents'] / 100, 2, '.', ''),
            number_format((int)$row['total_deductions_cents'] / 100, 2, '.', ''),
            number_format((int)$row['net_earnings_cents'] / 100, 2, '.', ''),
            merchantPortalCsvValue($row['status']),
            merchantPortalCsvValue($row['settlement_schedule_snapshot']),
            merchantPortalCsvValue($row['paid_at'] ?? ''),
            merchantPortalCsvValue($row['remittance_reference'] ?? ''),
        ]);
        fputcsv($output, $csvRow);
    }
    fclose($output);
    exit;
}

$storeResult = $conn->query('SELECT merchant_id, business_name, status FROM partner_stores ORDER BY business_name');
if (!$storeResult) {
    error_log('Merchant statement store options failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load merchant stores.');
}
$stores = $storeResult->fetch_all(MYSQLI_ASSOC);
$portalConfig = merchantPortalLoadConfig($conn);
$flash = $_SESSION['merchant_statement_flash'] ?? [];
unset($_SESSION['merchant_statement_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Merchant Statements - AgriFeeds Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900">Merchant Statements</h1>
        <p class="mt-1 text-sm text-gray-500">Generate drafts, issue immutable snapshots, and record remittances.</p>
    </div>
    <?php if (!empty($flash['success'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700"><?= merchantPortalEscape($flash['success']) ?></p><?php endif; ?>
    <?php if (!empty($flash['error'])): ?><p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700"><?= merchantPortalEscape($flash['error']) ?></p><?php endif; ?>
    <div class="grid gap-5 xl:grid-cols-2">
        <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="font-bold">Merchant fee configuration</h2>
            <p class="mt-1 text-sm text-gray-500">The digital-wallet fee is disabled by default.</p>
            <form method="post" class="mt-4 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                <input type="hidden" name="action" value="save_config">
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="wallet_fee_charged_to_merchant" value="1" <?= (int)$portalConfig['wallet_fee_charged_to_merchant'] === 1 ? 'checked' : '' ?> class="mt-1">
                    <span><strong>Charge digital-wallet fee to merchants</strong><br><span class="text-gray-500">When enabled, apply the configured rate to product subtotal × wallet-paid share of order total. Delivery fee is excluded from the fee base.</span></span>
                </label>
                <label class="block text-sm font-medium">Wallet fee rate (%)
                    <input type="number" min="0" max="100" step="0.01" name="wallet_fee_rate_percent" required value="<?= merchantPortalEscape($portalConfig['wallet_fee_rate_percent']) ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="block text-sm font-medium">Settlement schedule
                    <select name="settlement_schedule" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        <?php foreach (['monthly' => 'Monthly', 'biweekly' => 'Biweekly', 'weekly' => 'Weekly'] as $value => $label): ?>
                            <option value="<?= merchantPortalEscape($value) ?>" <?= $portalConfig['settlement_schedule'] === $value ? 'selected' : '' ?>><?= merchantPortalEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="text-xs text-gray-500"><?= merchantPortalEscape($portalConfig['wallet_fee_base_rule']) ?></p>
                <button class="rounded-lg bg-orange-600 px-4 py-2.5 text-sm font-semibold text-white">Save configuration</button>
            </form>
        </section>
        <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="font-bold">Generate draft statements</h2>
            <form method="post" class="mt-4 grid gap-3 sm:grid-cols-2">
                <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                <input type="hidden" name="action" value="generate">
                <label class="text-sm font-medium">Month
                    <input type="month" name="period_month" value="<?= merchantPortalEscape($month) ?>" required class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm font-medium">Merchant
                    <select name="merchant_id" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        <option value="0">All active merchants</option>
                        <?php foreach ($stores as $store): ?>
                            <option value="<?= (int)$store['merchant_id'] ?>" <?= $merchantFilter === (int)$store['merchant_id'] ? 'selected' : '' ?>><?= merchantPortalEscape($store['business_name']) ?><?= $store['status'] !== 'active' ? ' (inactive)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="rounded-lg bg-orange-600 px-4 py-2.5 text-sm font-semibold text-white sm:col-span-2">Generate draft(s)</button>
            </form>
            <p class="mt-3 text-xs text-gray-500">Generation creates Draft records only. Issuing saves the completed-order, fee, and advertising snapshot.</p>
        </section>
    </div>
    <section class="mt-6 rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="font-bold">Statements</h2>
                <form method="get" class="mt-3 flex flex-wrap gap-2">
                    <label class="text-sm">Month <input type="month" name="period_month" value="<?= merchantPortalEscape($month) ?>" class="rounded-lg border border-gray-300 p-2"></label>
                    <label class="text-sm">Merchant
                        <select name="merchant_id" class="rounded-lg border border-gray-300 p-2">
                            <option value="0">All</option>
                            <?php foreach ($stores as $store): ?><option value="<?= (int)$store['merchant_id'] ?>" <?= $merchantFilter === (int)$store['merchant_id'] ? 'selected' : '' ?>><?= merchantPortalEscape($store['business_name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm">Status
                        <select name="status" class="rounded-lg border border-gray-300 p-2">
                            <option value="">All</option>
                            <?php foreach (['Draft', 'Issued', 'Paid'] as $status): ?><option value="<?= $status ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= $status ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <button class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold">Filter</button>
                </form>
            </div>
            <a href="?<?= http_build_query(['period_month' => $month, 'merchant_id' => $merchantFilter, 'status' => $statusFilter, 'export' => 1]) ?>" class="rounded-lg border border-orange-200 px-4 py-2 text-sm font-semibold text-orange-700">Export filtered CSV</a>
        </div>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full min-w-[950px] text-left text-sm">
                <thead class="bg-gray-50 text-xs uppercase text-gray-500"><tr><th class="p-3">Merchant / period</th><th class="p-3">Sales</th><th class="p-3">Deductions</th><th class="p-3">Net earnings</th><th class="p-3">Status</th><th class="p-3">Actions</th></tr></thead>
                <tbody class="divide-y">
                <?php foreach ($statements as $row): ?>
                    <tr>
                        <td class="p-3"><strong><?= merchantPortalEscape($row['business_name']) ?></strong><br><span class="text-xs text-gray-500"><?= merchantPortalEscape($row['period_start']) ?> to <?= merchantPortalEscape($row['period_end']) ?></span></td>
                        <td class="p-3">₱<?= number_format((int)$row['product_subtotal_cents'] / 100, 2) ?></td>
                        <td class="p-3">₱<?= number_format((int)$row['total_deductions_cents'] / 100, 2) ?></td>
                        <td class="p-3 font-semibold">₱<?= number_format((int)$row['net_earnings_cents'] / 100, 2) ?></td>
                        <td class="p-3"><?= merchantPortalEscape($row['status']) ?><?= !empty($row['paid_at']) ? '<br><span class="text-xs text-gray-500">' . merchantPortalEscape($row['paid_at']) . '</span>' : '' ?></td>
                        <td class="p-3">
                            <?php if ($row['status'] === 'Draft'): ?>
                                <form method="post" onsubmit="return confirm('Issue an immutable statement snapshot for this merchant and month?');">
                                    <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="issue">
                                    <input type="hidden" name="statement_id" value="<?= (int)$row['statement_id'] ?>">
                                    <button class="rounded-lg bg-orange-600 px-3 py-2 text-xs font-semibold text-white">Issue statement</button>
                                </form>
                            <?php elseif ($row['status'] === 'Issued'): ?>
                                <form method="post" class="space-y-2">
                                    <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="mark_paid">
                                    <input type="hidden" name="statement_id" value="<?= (int)$row['statement_id'] ?>">
                                    <input required type="date" name="paid_date" class="w-full rounded border p-1.5 text-xs">
                                    <input maxlength="120" type="text" name="remittance_reference" placeholder="Remittance reference" value="<?= merchantPortalEscape($row['remittance_reference'] ?? '') ?>" class="w-full rounded border p-1.5 text-xs">
                                    <button class="rounded-lg border border-green-300 px-3 py-2 text-xs font-semibold text-green-700">Mark paid</button>
                                </form>
                            <?php else: ?>
                                <span class="text-xs text-gray-500">Remitted<?= !empty($row['remittance_reference']) ? ': ' . merchantPortalEscape($row['remittance_reference']) : '' ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$statements): ?><tr><td colspan="6" class="p-5 text-center text-gray-500">No statements match these filters.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
