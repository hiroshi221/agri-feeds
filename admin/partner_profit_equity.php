<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../partner_profit_equity_service.php';

if (!profitSessionCanView((string)($_SESSION['type'] ?? ''))) {
    http_response_code(403);
    exit('Only admin accounts can access Partner Profit & Equity.');
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function formatProfitAuditDetails(string $details, array $adminNames, array $partnerNames): string
{
    $decoded = json_decode($details, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return 'Invalid JSON omitted.';
    }
    $safeDetails = profitAuditSafeDetails($decoded, $adminNames, $partnerNames);
    $formatted = json_encode($safeDetails, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $formatted === false ? 'Unable to format details.' : $formatted;
}

function peso(int $cents): string
{
    $decimal = profitCentsToDecimal($cents);
    $negative = str_starts_with($decimal, '-');
    if ($negative) {
        $decimal = substr($decimal, 1);
    }
    [$whole, $fraction] = explode('.', $decimal, 2);
    return ($negative ? '-₱' : '₱') . number_format((int)$whole, 0, '.', ',') . '.' . $fraction;
}

function adminRows(mysqli $conn): array
{
    $result = $conn->query('SELECT id, username, email FROM admins ORDER BY username');
    if (!$result) {
        throw new RuntimeException('Unable to load admin accounts for partner mapping.');
    }
    return $result->fetch_all(MYSQLI_ASSOC);
}

function bindAuditParams(mysqli_stmt $stmt, string $types, array &$params): void
{
    if ($types === '') {
        return;
    }
    $bindings = [$types];
    foreach ($params as &$param) {
        $bindings[] = &$param;
    }
    unset($param);
    if (!call_user_func_array([$stmt, 'bind_param'], $bindings)) {
        throw new RuntimeException('Unable to bind finance audit filters.');
    }
}

function validAuditDate(string $value): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : null;
}

function profitAuditAdminInfo(?int $adminId, array $admins, array $partnersByAdmin): array
{
    if ($adminId === null) {
        return profitAuditAdminDisplay(null, null);
    }
    $admin = null;
    foreach ($admins as $row) {
        if ((int)$row['id'] === $adminId) {
            $admin = $row;
            break;
        }
    }
    if ($admin === null) {
        return [
            'email' => profitAuditResolveId($adminId, []),
            'partner' => 'Not a partner',
        ];
    }
    return profitAuditAdminDisplay($admin, $partnersByAdmin[$adminId] ?? null);
}

function profitAuditAdminLabel(?int $adminId, array $admins, array $partnersByAdmin): string
{
    $display = profitAuditAdminInfo($adminId, $admins, $partnersByAdmin);
    return $display['email'] . ' · ' . $display['partner'];
}

function profitAuditRecordLabel(array $audit, array $details): string
{
    $entityId = (int)($audit['entity_id'] ?? 0);
    $entityType = (string)($audit['entity_type'] ?? '');
    if ($entityType === 'profit_partners') {
        return 'Partner records';
    }
    if ($entityType === 'partner_profit_config') {
        return 'Financial rates';
    }
    if ($entityType === 'profit_period') {
        $month = (string)($details['period_month'] ?? '');
        return 'Period ' . ($month !== '' ? substr($month, 0, 7) : 'record');
    }
    if ($entityType === 'profit_distribution') {
        return $entityId > 0 ? 'Distribution #' . $entityId : 'Distribution';
    }
    if ($entityType === 'profit_expense') {
        return $entityId > 0 ? 'Expense #' . $entityId : 'Expense record';
    }
    $label = ucwords(str_replace('_', ' ', $entityType ?: 'Audit record'));
    return $entityId > 0 ? $label . ' #' . $entityId : $label;
}

function profitPartners(mysqli $conn, bool $forUpdate = false): array
{
    $sql = $forUpdate
        ? 'SELECT * FROM profit_partners WHERE demo_id IS NULL ORDER BY partner_id FOR UPDATE'
        : 'SELECT pp.*, a.username FROM profit_partners pp LEFT JOIN admins a ON a.id = pp.user_id WHERE pp.demo_id IS NULL ORDER BY pp.partner_id';
    $result = $conn->query($sql);
    if (!$result) {
        if ($conn->errno === 1146) {
            throw new RuntimeException('Partner Profit & Equity tables are not installed. Apply db/add_partner_profit_equity.sql, then reload this page.');
        }
        error_log('Partner Profit & Equity partner query failed (' . $conn->errno . '): ' . $conn->error);
        throw new RuntimeException('Unable to load partner records.');
    }
    return $result->fetch_all(MYSQLI_ASSOC);
}

function profitMerchantRows(mysqli $conn): array
{
    $result = $conn->query('SELECT merchant_id, business_name FROM partner_stores ORDER BY business_name');
    if (!$result) {
        throw new RuntimeException('Unable to load partner stores for advertising entries.');
    }
    return $result->fetch_all(MYSQLI_ASSOC);
}

function calculateProfitYearReport(mysqli $conn, int $year, string $mode, array $config): array
{
    $fields = [
        'revenue_cents', 'cost_of_services_cents', 'gross_profit_cents',
        'operating_expenses_cents', 'income_before_tax_cents', 'income_tax_cents',
        'net_income_cents',
    ];
    $report = [
        'period_month' => sprintf('%04d-01-01', $year),
        'data_mode' => $mode,
        'status' => 'draft',
        'revenue_sources' => [
            'commission' => 0,
            'delivery' => 0,
            'advertising' => 0,
            'payment_processing' => 0,
            'demo' => 0,
            'subscription_legacy' => 0,
        ],
        'expenses' => [],
        'statement' => array_fill_keys($fields, 0),
        'months' => [],
        'partner_allocations' => [],
    ];
    $closedStatement = array_fill_keys($fields, 0);
    $draftRevenueCents = 0;
    $draftExpenseCents = 0;
    $closedPartnerAllocations = [];
    for ($month = 1; $month <= 12; $month++) {
        $monthDate = sprintf('%04d-%02d-01', $year, $month);
        $closed = loadClosedProfitMonth($conn, $monthDate, $mode);
        $monthly = profitReportUsingSnapshot(
            $closed,
            static fn(): array => buildProfitMonthReport($conn, $monthDate, $mode, $config)
        );
        if ($closed) {
            $report['status'] = 'contains_closed';
        }
        foreach ($report['revenue_sources'] as $source => $_) {
            $report['revenue_sources'][$source] += $monthly['revenue_sources'][$source];
        }
        if ($closed) {
            foreach ($fields as $field) {
                $closedStatement[$field] += $monthly['statement'][$field];
            }
            foreach ($monthly['partner_allocations'] as $partnerId => $amountCents) {
                $closedPartnerAllocations[(int)$partnerId] = ($closedPartnerAllocations[(int)$partnerId] ?? 0) + (int)$amountCents;
            }
        } else {
            $draftRevenueCents += array_sum($monthly['revenue_sources']);
            $draftExpenseCents += array_sum(array_column($monthly['expenses'], 'amount_cents'));
        }
        $report['expenses'] = array_merge($report['expenses'], $monthly['expenses']);
        $report['months'][] = [
            'month' => $monthDate,
            'net_income_cents' => $monthly['statement']['net_income_cents'],
            'closed' => $closed !== null,
        ];
    }
    $draftStatement = calculatePartnerIncomeStatement(
        $draftRevenueCents,
        $draftExpenseCents,
        $config['cost_of_services_percent'],
        $config['income_tax_percent']
    );
    foreach ($fields as $field) {
        $report['statement'][$field] = $closedStatement[$field] + $draftStatement[$field];
    }
    $currentPartners = getProfitPartnersForMode($conn, $mode);
    if ($currentPartners) {
        $draftAllocations = allocatePartnerShares($draftStatement['net_income_cents'], $currentPartners);
        $report['partner_allocations'] = $draftAllocations;
        foreach ($closedPartnerAllocations as $partnerId => $amountCents) {
            $report['partner_allocations'][$partnerId] = ($report['partner_allocations'][$partnerId] ?? 0) + $amountCents;
        }
    } else {
        $report['partner_allocations'] = $closedPartnerAllocations;
    }
    return $report;
}

function availableRetainedEarnings(mysqli $conn): int
{
    $result = $conn->query("SELECT COALESCE(SUM(net_income), 0) AS total FROM profit_periods WHERE data_mode = 'real' AND status = 'closed'");
    $withdrawals = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total FROM profit_withdrawals WHERE demo_id IS NULL");
    if (!$result || !$withdrawals) {
        throw new RuntimeException('Unable to calculate available retained earnings.');
    }
    return max(0, profitMoneyToCents((string)$result->fetch_assoc()['total']) - profitMoneyToCents((string)$withdrawals->fetch_assoc()['total']));
}

function historicalPartnerIncome(mysqli $conn, int $year): int
{
    $cutoff = sprintf('%04d-12-31', $year);
    $stmt = $conn->prepare("SELECT COALESCE(SUM(net_income), 0) AS total FROM profit_periods WHERE data_mode = 'real' AND status = 'closed' AND period_month <= ?");
    if (!$stmt) {
        throw new RuntimeException('Unable to calculate historical retained income.');
    }
    $stmt->bind_param('s', $cutoff);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to calculate historical retained income.');
    }
    return profitMoneyToCents((string)$stmt->get_result()->fetch_assoc()['total']);
}

function historicalPartnerWithdrawals(mysqli $conn, int $year): array
{
    $cutoff = sprintf('%04d-12-31', $year);
    $stmt = $conn->prepare('SELECT partner_id, COALESCE(SUM(amount),0) AS withdrawn FROM profit_withdrawals WHERE demo_id IS NULL AND withdrawal_date <= ? GROUP BY partner_id');
    if (!$stmt) {
        throw new RuntimeException('Unable to calculate partner withdrawals.');
    }
    $stmt->bind_param('s', $cutoff);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to calculate partner withdrawals.');
    }
    $withdrawals = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $withdrawals[(int)$row['partner_id']] = profitMoneyToCents((string)$row['withdrawn']);
    }
    return $withdrawals;
}

function historicalPartnerAllocations(mysqli $conn, int $year, array $partners): array
{
    $cutoff = sprintf('%04d-12-31', $year);
    $stmt = $conn->prepare("SELECT net_income, partner_allocation_json FROM profit_periods WHERE data_mode='real' AND status='closed' AND period_month <= ? ORDER BY period_month");
    if (!$stmt) {
        throw new RuntimeException('Unable to load historical partner-profit snapshots.');
    }
    $stmt->bind_param('s', $cutoff);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load historical partner-profit snapshots.');
    }
    $allocations = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $snapshot = json_decode((string)($row['partner_allocation_json'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
        if (!$snapshot) {
            $snapshot = allocatePartnerShares(profitMoneyToCents((string)$row['net_income']), $partners);
        }
        foreach ($snapshot as $partnerId => $amountCents) {
            $allocations[(int)$partnerId] = ($allocations[(int)$partnerId] ?? 0) + (int)$amountCents;
        }
    }
    return $allocations;
}

function assertFinanceRole(?array $partner): void
{
    if (!profitPartnerHasRole($partner, 'finance')) {
        throw new DomainException('Assign this admin the Finance Partner role before editing finance entries.');
    }
}

$adminId = (int)($_SESSION['admin_id'] ?? 0);
$partners = profitPartners($conn);
$currentPartner = getProfitPartnerForAdmin($conn, $adminId);
$config = loadPartnerProfitConfig($conn);
$admins = adminRows($conn);
$merchants = profitMerchantRows($conn);
$error = '';
$notice = '';
$transactionOpen = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $action = (string)($_POST['action'] ?? '');
    $modeForAction = (string)($_POST['data_mode'] ?? 'real');
    $monthForAction = '';
    try {
        if ($action === 'save_config') {
            $conn->begin_transaction();
            $transactionOpen = true;
            $oldConfig = loadPartnerProfitConfig($conn, true);
            assertProfitConfigPermission(getProfitPartnerForAdmin($conn, $adminId, true));
            $postedConfig = $_POST['config'] ?? [];
            $reasonInput = $_POST['reason'] ?? '';
            if (!is_array($postedConfig) || !is_string($reasonInput) || strlen($reasonInput) > 500) {
                throw new InvalidArgumentException('Submit valid configuration values and a reason of at most 500 characters.');
            }
            $newConfig = savePartnerProfitConfig($conn, $postedConfig, $adminId);
            $reason = trim($reasonInput);
            logProfitAudit($conn, $adminId, 'config_updated', 'partner_profit_config', 1, profitAuditChangeDetails($oldConfig, $newConfig, $reason));
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Financial rates and prices saved.';
        } elseif ($action === 'save_partners') {
            $conn->begin_transaction();
            $transactionOpen = true;
            loadPartnerProfitConfig($conn, true);
            $actionPartners = profitPartners($conn, true);
            $actionCurrentPartner = null;
            foreach ($actionPartners as $actionPartner) {
                if ((int)($actionPartner['user_id'] ?? 0) === $adminId) {
                    $actionCurrentPartner = $actionPartner;
                    break;
                }
            }
            $reasonInput = $_POST['reason'] ?? '';
            if (!is_string($reasonInput) || strlen($reasonInput) > 500) {
                throw new InvalidArgumentException('Enter a partner-change reason of at most 500 characters.');
            }
            $reason = trim($reasonInput);
            assertProfitPartnerSavePermission($actionPartners, $actionCurrentPartner, $reason);
            $names = $_POST['partner_name'] ?? [];
            $userIds = $_POST['user_id'] ?? [];
            $shares = $_POST['share_percent'] ?? [];
            $capitals = $_POST['capital_contribution'] ?? [];
            $roles = $_POST['role'] ?? [];
            $ids = $_POST['partner_id'] ?? [];
            if (
                !is_array($names) || count($names) !== 4
                || !is_array($userIds) || count($userIds) !== 4
                || !is_array($shares) || count($shares) !== 4
                || !is_array($capitals) || count($capitals) !== 4
                || !is_array($roles) || count($roles) !== 4
                || !is_array($ids) || count($ids) !== 4
            ) {
                throw new InvalidArgumentException('Enter exactly four partners with their account mappings and shares.');
            }
            if (count($actionPartners) > 4) {
                throw new DomainException('More than four real partner records exist. Remove or resolve extras before updating the four-person partnership.');
            }
            $shareTotal = 0;
            $mappedAdmins = [];
            $cleanRows = [];
            $postedPartnerIds = [];
            $existingPartnerIds = array_map(static fn(array $row): int => (int)$row['partner_id'], $actionPartners);
            $validAdminIds = array_map(static fn(array $row): int => (int)$row['id'], $admins);
            foreach ($names as $index => $rawName) {
                $name = trim((string)$rawName);
                $userId = (int)($userIds[$index] ?? 0);
                $share = trim((string)($shares[$index] ?? ''));
                $capital = trim((string)($capitals[$index] ?? ''));
                $role = (string)($roles[$index] ?? 'partner');
                if ($name === '' || $userId < 1 || !preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $share)
                    || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $capital)
                    || !in_array($role, ['partner', 'finance', 'managing', 'finance_managing'], true)) {
                    throw new InvalidArgumentException('Each partner needs a name, mapped admin account, valid share, capital, and role.');
                }
                if (isset($mappedAdmins[$userId])) {
                    throw new InvalidArgumentException('Each partner must map to a distinct admin account.');
                }
                if (!in_array($userId, $validAdminIds, true)) {
                    throw new InvalidArgumentException('Choose an existing admin account for every partner.');
                }
                $mappedAdmins[$userId] = true;
                $shareTotal += partnerProfitValueToCents($share);
                $postedPartnerIds[] = (int)($ids[$index] ?? 0);
                $cleanRows[] = [
                    'id' => (int)($ids[$index] ?? 0),
                    'name' => $name,
                    'user_id' => $userId,
                    'share' => profitCentsToDecimal(partnerProfitValueToCents($share)),
                    'capital' => profitCentsToDecimal(partnerProfitValueToCents($capital)),
                    'role' => $role,
                ];
            }
            $postedExistingIds = array_values(array_filter($postedPartnerIds));
            $positivePostedIds = $postedExistingIds;
            sort($postedExistingIds);
            sort($existingPartnerIds);
            if ($postedExistingIds !== $existingPartnerIds || count(array_unique($positivePostedIds)) !== count($positivePostedIds)) {
                throw new InvalidArgumentException('Partner records changed; refresh the page and submit all four existing records.');
            }
            if ($shareTotal !== 10000) {
                throw new InvalidArgumentException('Partner profit and loss shares must total exactly 100.00%.');
            }
            validateProfitPartnerRoleCoverage($cleanRows);
            if ($actionPartners) {
                if (!$conn->query('UPDATE profit_partners SET user_id=NULL WHERE demo_id IS NULL')) {
                    throw new RuntimeException('Unable to prepare partner account remapping.');
                }
            }
            $savedPartnerRows = [];
            foreach ($cleanRows as $row) {
                if ($row['id'] > 0) {
                    $stmt = $conn->prepare('UPDATE profit_partners SET name=?, user_id=?, share_percent=?, capital_contribution=?, role=? WHERE partner_id=? AND demo_id IS NULL');
                    if (!$stmt) {
                        throw new RuntimeException('Unable to prepare partner record update.');
                    }
                    $stmt->bind_param('sisssi', $row['name'], $row['user_id'], $row['share'], $row['capital'], $row['role'], $row['id']);
                } else {
                    $stmt = $conn->prepare('INSERT INTO profit_partners (name, user_id, share_percent, capital_contribution, role) VALUES (?, ?, ?, ?, ?)');
                    if (!$stmt) {
                        throw new RuntimeException('Unable to prepare partner record creation.');
                    }
                    $stmt->bind_param('sisss', $row['name'], $row['user_id'], $row['share'], $row['capital'], $row['role']);
                }
                if (!$stmt->execute()) {
                    throw new RuntimeException('Unable to save all partner records.');
                }
                $row['id'] = $row['id'] > 0 ? $row['id'] : (int)$stmt->insert_id;
                $savedPartnerRows[] = $row;
            }
            $oldValues = array_map(static fn(array $row): array => [
                'partner_id' => (int)$row['partner_id'],
                'name' => (string)$row['name'],
                'admin_id' => (int)($row['user_id'] ?? 0),
                'share_percent' => (string)$row['share_percent'],
                'capital_contribution' => (string)$row['capital_contribution'],
                'role' => (string)$row['role'],
            ], $actionPartners);
            $newValues = array_map(static fn(array $row): array => [
                    'partner_id' => $row['id'],
                    'name' => $row['name'],
                    'admin_id' => $row['user_id'],
                    'share_percent' => $row['share'],
                    'capital_contribution' => $row['capital'],
                    'role' => $row['role'],
                ], $savedPartnerRows);
            logProfitAudit($conn, $adminId, 'partners_updated', 'profit_partners', null, profitAuditChangeDetails($oldValues, $newValues, $reason));
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Partner names, shares, capital, roles, and admin mappings saved.';
        } elseif ($action === 'save_expense' || $action === 'delete_expense') {
            assertFinanceRole($currentPartner);
            if ($modeForAction !== 'real') {
                throw new DomainException('The seeded demo figures are read-only.');
            }
            $monthForAction = profitPeriodMonth((string)($_POST['period_month'] ?? ''));
            $override = isset($_POST['admin_override']);
            $reason = trim((string)($_POST['override_reason'] ?? ''));
            $conn->begin_transaction();
            $transactionOpen = true;
            assertProfitPeriodEditable($conn, $monthForAction, 'real', $override, $adminId, $reason);
            if ($action === 'delete_expense') {
                $expenseId = (int)($_POST['expense_id'] ?? 0);
                $stmt = $conn->prepare('DELETE FROM profit_expenses WHERE expense_id=? AND demo_id IS NULL AND period_month=?');
                $stmt->bind_param('is', $expenseId, $monthForAction);
                if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                    throw new RuntimeException('Unable to delete that expense entry.');
                }
                logProfitAudit($conn, $adminId, 'expense_deleted', 'profit_expense', $expenseId, ['period_month' => $monthForAction]);
            } else {
                $expenseId = (int)($_POST['expense_id'] ?? 0);
                $category = trim((string)($_POST['category'] ?? ''));
                $amount = trim((string)($_POST['amount'] ?? ''));
                $description = trim((string)($_POST['description'] ?? ''));
                if ($category === '' || strlen($category) > 120 || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amount) || partnerProfitValueToCents($amount) < 1) {
                    throw new InvalidArgumentException('Enter an expense category and a positive amount with up to two decimals.');
                }
                $amount = profitCentsToDecimal(partnerProfitValueToCents($amount));
                if ($expenseId > 0) {
                    $stmt = $conn->prepare('UPDATE profit_expenses SET category=?, amount=?, description=?, updated_by=? WHERE expense_id=? AND demo_id IS NULL AND period_month=?');
                    $stmt->bind_param('sssiss', $category, $amount, $description, $adminId, $expenseId, $monthForAction);
                } else {
                    $stmt = $conn->prepare('INSERT INTO profit_expenses (period_month, category, amount, description, created_by) VALUES (?, ?, ?, ?, ?)');
                    $stmt->bind_param('ssssi', $monthForAction, $category, $amount, $description, $adminId);
                }
                if (!$stmt->execute()) {
                    throw new RuntimeException('Unable to save the operating expense.');
                }
                logProfitAudit($conn, $adminId, $expenseId > 0 ? 'expense_updated' : 'expense_created', 'profit_expense', $expenseId ?: (int)$stmt->insert_id, ['period_month' => $monthForAction, 'category' => $category, 'amount' => $amount]);
            }
            if (profitPeriodIsClosed($conn, $monthForAction, 'real')) {
                saveClosedProfitMonth($conn, buildProfitMonthReport($conn, $monthForAction, 'real', loadPartnerProfitConfig($conn)), $adminId);
            }
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Operating expense saved.';
        } elseif ($action === 'save_advertising') {
            assertFinanceRole($currentPartner);
            $monthForAction = profitPeriodMonth((string)($_POST['billing_month'] ?? ''));
            if ($modeForAction !== 'real') {
                throw new DomainException('Billing entries can only be recorded in real-data mode.');
            }
            $conn->begin_transaction();
            $transactionOpen = true;
            assertProfitPeriodEditable($conn, $monthForAction, 'real', isset($_POST['admin_override']), $adminId, trim((string)($_POST['override_reason'] ?? '')));
            $merchantId = (int)($_POST['merchant_id'] ?? 0);
            $service = (string)($_POST['service'] ?? '');
            $amount = trim((string)($_POST['amount'] ?? ''));
            $availableRates = [
                'Sponsored Post' => 'ad_sponsored_post', 'TikTok AgriShort' => 'ad_tiktok_agrishort',
                'Featured Banner' => 'ad_featured_banner', 'Category Top Billing' => 'ad_category_top_billing',
                'Push Broadcast' => 'ad_push_broadcast',
            ];
            if ($merchantId < 1 || !isset($availableRates[$service]) || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amount)) {
                throw new InvalidArgumentException('Select a partner store, advertising service, and valid amount.');
            }
            $expected = $config[$availableRates[$service]];
            if (partnerProfitValueToCents($amount) !== partnerProfitValueToCents((string)$expected)) {
                throw new InvalidArgumentException('Use the configured price for the selected advertising service.');
            }
            $amount = profitCentsToDecimal(partnerProfitValueToCents($amount));
            $stmt = $conn->prepare('INSERT INTO profit_advertisements (merchant_id, service, service_date, amount, created_by) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('isssi', $merchantId, $service, $monthForAction, $amount, $adminId);
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to save the advertising entry.');
            }
            logProfitAudit($conn, $adminId, 'advertising_created', 'profit_advertisement', (int)$stmt->insert_id, ['period_month' => $monthForAction, 'merchant_id' => $merchantId, 'service' => $service, 'amount' => $amount]);
            if (profitPeriodIsClosed($conn, $monthForAction, 'real')) {
                saveClosedProfitMonth($conn, buildProfitMonthReport($conn, $monthForAction, 'real', loadPartnerProfitConfig($conn)), $adminId);
            }
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Advertising entry saved.';
        } elseif ($action === 'close_period') {
            $monthForAction = profitPeriodMonth((string)($_POST['period_month'] ?? ''));
            if (!in_array($modeForAction, ['real', 'demo'], true)) {
                throw new InvalidArgumentException('Choose a valid data mode.');
            }
            $conn->begin_transaction();
            $transactionOpen = true;
            if (profitPeriodIsClosed($conn, $monthForAction, $modeForAction)) {
                throw new DomainException('This period is already closed.');
            }
            $reportToClose = buildProfitMonthReport($conn, $monthForAction, $modeForAction, $config);
            $periodId = saveClosedProfitMonth($conn, $reportToClose, $adminId);
            logProfitAudit($conn, $adminId, 'period_closed', 'profit_period', $periodId, ['period_month' => $monthForAction, 'data_mode' => $modeForAction]);
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Accounting period closed and its figures snapshotted.';
        } elseif ($action === 'propose_distribution') {
            if (!profitPartnerHasRole($currentPartner, 'managing')) {
                throw new DomainException('Only the Managing Partner can propose distributions.');
            }
            $periodId = (int)($_POST['period_id'] ?? 0);
            $amount = trim((string)($_POST['proposed_amount'] ?? ''));
            $note = trim((string)($_POST['note'] ?? ''));
            if ($periodId < 1 || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amount) || $note === '') {
                throw new InvalidArgumentException('Choose a closed period, enter a valid distribution amount, and provide a note.');
            }
            $conn->begin_transaction();
            $transactionOpen = true;
            $stmt = $conn->prepare("SELECT period_id, net_income FROM profit_periods WHERE period_id=? AND data_mode='real' AND status='closed'");
            $stmt->bind_param('i', $periodId);
            if (!$stmt->execute() || !($period = $stmt->get_result()->fetch_assoc())) {
                throw new DomainException('Distribution proposals require a closed real-data period.');
            }
            $amountCents = partnerProfitValueToCents($amount);
            validateProfitDistributionAmount(
                $amountCents,
                profitMoneyToCents((string)$period['net_income']),
                $config['payout_percent'],
                availableRetainedEarnings($conn)
            );
            $amount = profitCentsToDecimal($amountCents);
            $payout = (string)$config['payout_percent'];
            $stmt = $conn->prepare("INSERT INTO profit_distributions (period_id, proposed_amount, payout_percent, note, proposed_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param('isssi', $periodId, $amount, $payout, $note, $adminId);
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to save the distribution proposal.');
            }
            logProfitAudit($conn, $adminId, 'distribution_proposed', 'profit_distribution', (int)$stmt->insert_id, ['period_id' => $periodId, 'amount' => $amount]);
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Distribution proposal submitted for partner votes.';
        } elseif ($action === 'vote_distribution') {
            if ($currentPartner === null) {
                throw new DomainException('Map your admin account to a partner before voting.');
            }
            $distributionId = (int)($_POST['distribution_id'] ?? 0);
            $vote = (string)($_POST['vote'] ?? '');
            if ($distributionId < 1 || !in_array($vote, ['approved', 'rejected'], true)) {
                throw new InvalidArgumentException('Choose a valid distribution vote.');
            }
            $conn->begin_transaction();
            $transactionOpen = true;
            $lock = $conn->prepare("SELECT distribution_id FROM profit_distributions WHERE distribution_id=? AND status='pending' FOR UPDATE");
            $lock->bind_param('i', $distributionId);
            if (!$lock->execute() || !$lock->get_result()->fetch_assoc()) {
                throw new DomainException('This proposal is no longer awaiting votes.');
            }
            $partnerId = (int)$currentPartner['partner_id'];
            $stmt = $conn->prepare('INSERT INTO profit_distribution_votes (distribution_id, partner_id, vote, voted_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE vote=VALUES(vote), voted_by=VALUES(voted_by), voted_at=NOW()');
            $stmt->bind_param('iisi', $distributionId, $partnerId, $vote, $adminId);
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to save the partner vote.');
            }
            $votes = $conn->prepare("SELECT SUM(vote='approved') AS approvals, SUM(vote='rejected') AS rejections FROM profit_distribution_votes WHERE distribution_id=?");
            if (!$votes) {
                throw new RuntimeException('Unable to prepare partner vote tally.');
            }
            $votes->bind_param('i', $distributionId);
            if (!$votes->execute()) {
                throw new RuntimeException('Unable to tally partner votes.');
            }
            $totals = $votes->get_result()->fetch_assoc();
            $resolvedStatus = (int)$totals['approvals'] >= 3 ? 'approved' : ((int)$totals['rejections'] >= 3 ? 'rejected' : 'pending');
            if ($resolvedStatus !== 'pending') {
                $resolve = $conn->prepare('UPDATE profit_distributions SET status=?, resolved_at=NOW() WHERE distribution_id=? AND status=\'pending\'');
                $resolve->bind_param('si', $resolvedStatus, $distributionId);
                if (!$resolve->execute()) {
                    throw new RuntimeException('Unable to resolve the partner vote.');
                }
            }
            logProfitAudit($conn, $adminId, 'distribution_voted', 'profit_distribution', $distributionId, ['partner_id' => $partnerId, 'vote' => $vote, 'result' => $resolvedStatus]);
            $conn->commit();
            $transactionOpen = false;
            $notice = $resolvedStatus === 'approved' ? 'Distribution approved by a majority.' : ($resolvedStatus === 'rejected' ? 'Distribution rejected by partner vote.' : 'Partner vote recorded.');
        } elseif ($action === 'record_distribution') {
            if (!profitPartnerHasRole($currentPartner, 'managing')) {
                throw new DomainException('Only the Managing Partner can record an approved distribution.');
            }
            $distributionId = (int)($_POST['distribution_id'] ?? 0);
            $conn->begin_transaction();
            $transactionOpen = true;
            if (!$conn->query('SELECT config_id FROM partner_profit_config WHERE config_id=1 FOR UPDATE')) {
                throw new RuntimeException('Unable to secure the retained earnings balance.');
            }
            $stmt = $conn->prepare("SELECT d.distribution_id, d.period_id, d.proposed_amount, p.net_income FROM profit_distributions d JOIN profit_periods p ON p.period_id=d.period_id WHERE d.distribution_id=? AND d.status='approved' FOR UPDATE");
            $stmt->bind_param('i', $distributionId);
            if (!$stmt->execute() || !($distribution = $stmt->get_result()->fetch_assoc())) {
                throw new DomainException('Only an approved proposal can be recorded.');
            }
            $exists = $conn->prepare('SELECT withdrawal_id FROM profit_withdrawals WHERE distribution_id=? LIMIT 1');
            if (!$exists) {
                throw new RuntimeException('Unable to check whether the approved distribution was already recorded.');
            }
            $exists->bind_param('i', $distributionId);
            if (!$exists->execute()) {
                throw new RuntimeException('Unable to check whether the approved distribution was already recorded.');
            }
            if ($exists->get_result()->fetch_assoc()) {
                throw new DomainException('Withdrawals for this distribution have already been recorded.');
            }
            $amountCents = profitMoneyToCents((string)$distribution['proposed_amount']);
            if ($amountCents > availableRetainedEarnings($conn)) {
                throw new DomainException('The distribution exceeds currently available retained earnings.');
            }
            $allocations = allocatePartnerShares($amountCents, $partners);
            $today = date('Y-m-d');
            foreach ($partners as $partner) {
                $partnerId = (int)$partner['partner_id'];
                $withdrawalAmount = profitCentsToDecimal($allocations[$partnerId] ?? 0);
                $note = 'Approved distribution #' . $distributionId;
                $insert = $conn->prepare('INSERT INTO profit_withdrawals (partner_id, distribution_id, amount, withdrawal_date, note, approved_by) VALUES (?, ?, ?, ?, ?, ?)');
                $insert->bind_param('iisssi', $partnerId, $distributionId, $withdrawalAmount, $today, $note, $adminId);
                if (!$insert->execute()) {
                    throw new RuntimeException('Unable to record all partner withdrawals.');
                }
            }
            logProfitAudit($conn, $adminId, 'distribution_recorded', 'profit_distribution', $distributionId, ['amount' => profitCentsToDecimal($amountCents)]);
            $conn->commit();
            $transactionOpen = false;
            $notice = 'Approved distribution was recorded as partner withdrawals.';
        } else {
            throw new InvalidArgumentException('Unknown finance action.');
        }
        $partners = profitPartners($conn);
        $currentPartner = getProfitPartnerForAdmin($conn, $adminId);
        $config = loadPartnerProfitConfig($conn);
    } catch (Throwable $exception) {
        if ($transactionOpen) {
            $conn->rollback();
        }
        $error = $exception->getMessage();
    }
}

$year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT);
$year = $year && $year >= 2000 && $year <= 2100 ? $year : (int)date('Y');
$view = (string)($_GET['view'] ?? 'month');
$view = in_array($view, ['month', 'year'], true) ? $view : 'month';
$month = (string)($_GET['month'] ?? date('Y-m'));
try {
    $month = profitPeriodMonth($month);
} catch (InvalidArgumentException $exception) {
    $month = date('Y-m-01');
}
$mode = (string)($_GET['mode'] ?? 'real');
$mode = in_array($mode, ['real', 'demo'], true) ? $mode : 'real';
$report = $view === 'year'
    ? calculateProfitYearReport($conn, $year, $mode, $config)
    : profitReportUsingSnapshot(
        loadClosedProfitMonth($conn, $month, $mode),
        static fn(): array => buildProfitMonthReport($conn, $month, $mode, $config)
    );
$report['status'] = $report['status'] ?? (profitPeriodIsClosed($conn, $month, $mode) ? 'closed' : 'draft');
$reportYear = $view === 'year' ? $year : (int)substr($month, 0, 4);
$statement = $report['statement'];
$revenueTotal = profitRevenueSourceTotal($report['revenue_sources']);
$partnerShares = [];
$reportPartners = getProfitPartnersForMode($conn, $mode);
if ($reportPartners) {
    $partnerShares = $report['partner_allocations'] ?? allocatePartnerShares($statement['net_income_cents'], $reportPartners);
}
$yearReport = $view === 'year' ? $report : calculateProfitYearReport($conn, $reportYear, $mode, $config);
$monthlyChart = $yearReport['months'];
$demoEquityReport = $mode === 'demo' ? $yearReport : null;
$historicalProfit = $mode === 'demo'
    ? $demoEquityReport['statement']['net_income_cents']
    : historicalPartnerIncome($conn, $reportYear);
$withdrawalRows = $mode === 'demo' ? [] : historicalPartnerWithdrawals($conn, $reportYear);
$retainedEarnings = $historicalProfit - array_sum($withdrawalRows);
$displayAvailableRetained = $mode === 'demo'
    ? max(0, $retainedEarnings)
    : availableRetainedEarnings($conn);
$historicalShares = !$reportPartners ? [] : (
    $mode === 'demo'
        ? ($demoEquityReport['partner_allocations'] ?? allocatePartnerShares($historicalProfit, $reportPartners))
        : historicalPartnerAllocations($conn, $reportYear, $reportPartners)
);
$equities = [];
foreach ($reportPartners as $partner) {
    $partnerId = (int)$partner['partner_id'];
    $equities[$partnerId] = profitMoneyToCents((string)$partner['capital_contribution'])
        + ($historicalShares[$partnerId] ?? 0)
        - ($withdrawalRows[$partnerId] ?? 0);
}
$chartMax = max(1, ...array_map(static fn(array $item): int => abs($item['net_income_cents']), $monthlyChart));

if (isset($_GET['export'])) {
    $exportType = (string)$_GET['export'];
    if (!in_array($exportType, ['statement', 'equity'], true)) {
        http_response_code(400);
        exit('Choose a valid export type.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="partner-' . $exportType . '-' . $reportYear . '.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create the CSV download.');
    }
    fwrite($output, "\xEF\xBB\xBF");
    if ($exportType === 'statement') {
        fputcsv($output, ['Line item', 'Amount (PHP)']);
        foreach ([
            ['Revenue', $statement['revenue_cents']],
            ...array_map(
                static fn(array $line): array => [$line['label'], $line['amount_cents']],
                profitRevenueDisplayLines($report['revenue_sources'], $mode)
            ),
            ['Cost of services', $statement['cost_of_services_cents']],
            ['Gross profit', $statement['gross_profit_cents']],
            ['Operating expenses', $statement['operating_expenses_cents']],
            ['Income before tax', $statement['income_before_tax_cents']],
            ['Income tax', $statement['income_tax_cents']],
            ['Net income', $statement['net_income_cents']],
        ] as [$label, $amount]) {
            fputcsv($output, [$label, profitCentsToDecimal((int)$amount)]);
        }
    } else {
        fputcsv($output, ['Partner', 'Share percent', 'Capital contribution', 'Profit share for selected period', 'Total equity']);
        foreach ($reportPartners as $partner) {
            $partnerId = (int)$partner['partner_id'];
            fputcsv($output, [
                preg_match('/^[=+\-@]/', (string)$partner['name']) ? "'" . $partner['name'] : $partner['name'],
                $partner['share_percent'],
                (string)$partner['capital_contribution'],
                profitCentsToDecimal($partnerShares[$partnerId] ?? 0),
                profitCentsToDecimal($equities[$partnerId] ?? 0),
            ]);
        }
    }
    fclose($output);
    exit;
}

$periodsResult = $conn->query("SELECT period_id, period_month, net_income, status FROM profit_periods WHERE data_mode='real' AND status='closed' ORDER BY period_month DESC LIMIT 100");
if (!$periodsResult) {
    throw new RuntimeException('Unable to load closed periods for distribution proposals.');
}
$closedPeriods = $periodsResult->fetch_all(MYSQLI_ASSOC);
$distributionResult = $conn->query("SELECT d.*, p.period_month, (SELECT COUNT(*) FROM profit_distribution_votes v WHERE v.distribution_id=d.distribution_id AND v.vote='approved') AS approvals, (SELECT COUNT(*) FROM profit_distribution_votes v WHERE v.distribution_id=d.distribution_id AND v.vote='rejected') AS rejections FROM profit_distributions d JOIN profit_periods p ON p.period_id=d.period_id ORDER BY d.proposed_at DESC LIMIT 50");
if (!$distributionResult) {
    throw new RuntimeException('Unable to load partner distribution proposals.');
}
$distributions = $distributionResult->fetch_all(MYSQLI_ASSOC);
$auditActionsResult = $conn->query('SELECT DISTINCT action FROM profit_audit_log ORDER BY action');
if (!$auditActionsResult) {
    throw new RuntimeException('Unable to load finance audit actions.');
}
$auditActions = array_column($auditActionsResult->fetch_all(MYSQLI_ASSOC), 'action');
$auditAdminInput = is_string($_GET['audit_admin'] ?? null) ? $_GET['audit_admin'] : '';
$auditAdminFilter = filter_var($auditAdminInput, FILTER_VALIDATE_INT);
$auditAdminFilter = $auditAdminFilter !== false && $auditAdminFilter > 0 ? $auditAdminFilter : null;
$auditActionInput = is_string($_GET['audit_action'] ?? null) ? $_GET['audit_action'] : '';
$auditActionFilter = trim($auditActionInput);
if (!in_array($auditActionFilter, $auditActions, true)) {
    $auditActionFilter = '';
}
$auditFromInput = is_string($_GET['audit_from'] ?? null) ? $_GET['audit_from'] : '';
$auditToInput = is_string($_GET['audit_to'] ?? null) ? $_GET['audit_to'] : '';
$auditFromFilter = validAuditDate($auditFromInput) ?? '';
$auditToFilter = validAuditDate($auditToInput) ?? '';
$auditPageInput = is_scalar($_GET['audit_page'] ?? null) ? $_GET['audit_page'] : 1;
$auditPage = max(1, (int)$auditPageInput);
$auditPerPage = 25;
$auditWhere = [];
$auditTypes = '';
$auditParams = [];
if ($auditActionFilter !== '') {
    $auditWhere[] = 'l.action = ?';
    $auditTypes .= 's';
    $auditParams[] = $auditActionFilter;
}
if ($auditAdminFilter !== null) {
    $auditWhere[] = 'l.admin_id = ?';
    $auditTypes .= 'i';
    $auditParams[] = $auditAdminFilter;
}
if ($auditFromFilter !== '') {
    $auditWhere[] = 'l.created_at >= ?';
    $auditTypes .= 's';
    $auditParams[] = $auditFromFilter . ' 00:00:00';
}
if ($auditToFilter !== '') {
    $auditWhere[] = 'l.created_at < ?';
    $auditTypes .= 's';
    $auditParams[] = (new DateTimeImmutable($auditToFilter))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
}
$auditWhereSql = $auditWhere ? ' WHERE ' . implode(' AND ', $auditWhere) : '';
$auditCountStmt = $conn->prepare('SELECT COUNT(*) AS total FROM profit_audit_log l' . $auditWhereSql);
if (!$auditCountStmt) {
    throw new RuntimeException('Unable to prepare finance audit count.');
}
bindAuditParams($auditCountStmt, $auditTypes, $auditParams);
if (!$auditCountStmt->execute()) {
    throw new RuntimeException('Unable to count finance audit entries.');
}
$auditTotal = (int)$auditCountStmt->get_result()->fetch_assoc()['total'];
$auditPages = max(1, (int)ceil($auditTotal / $auditPerPage));
$auditPage = min($auditPage, $auditPages);
$auditOffset = ($auditPage - 1) * $auditPerPage;
$auditListParams = $auditParams;
$auditListParams[] = $auditPerPage;
$auditListParams[] = $auditOffset;
$auditListTypes = $auditTypes . 'ii';
$auditStmt = $conn->prepare(
    'SELECT l.* FROM profit_audit_log l' . $auditWhereSql
    . ' ORDER BY l.created_at DESC, l.audit_id DESC LIMIT ? OFFSET ?'
);
if (!$auditStmt) {
    throw new RuntimeException('Unable to prepare finance audit entries.');
}
bindAuditParams($auditStmt, $auditListTypes, $auditListParams);
if (!$auditStmt->execute()) {
    throw new RuntimeException('Unable to load finance audit entries.');
}
$auditRows = $auditStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$adminNames = [];
foreach ($admins as $admin) {
    $adminLabel = (string)$admin['username'];
    if (!empty($admin['email'])) {
        $adminLabel .= ' (' . (string)$admin['email'] . ')';
    }
    $adminNames[(int)$admin['id']] = $adminLabel;
}
$partnerNames = [];
$partnersByAdmin = [];
foreach ($partners as $partner) {
    $partnerNames[(int)$partner['partner_id']] = (string)$partner['name'];
    if (!empty($partner['user_id'])) {
        $partnersByAdmin[(int)$partner['user_id']] = $partner;
    }
}
$auditFilterParams = array_filter([
    'audit_action' => $auditActionFilter,
    'audit_admin' => $auditAdminFilter,
    'audit_from' => $auditFromFilter,
    'audit_to' => $auditToFilter,
], static fn($value): bool => $value !== null && $value !== '');
$auditPageContext = ['year' => $year, 'view' => $view, 'month' => substr($month, 0, 7), 'mode' => $mode];
$auditNavigationParams = array_merge($auditPageContext, $auditFilterParams);
$auditExportInput = is_string($_GET['audit_export'] ?? null) ? $_GET['audit_export'] : '';
if ($auditExportInput === 'csv') {
    $exportStmt = $conn->prepare(
        'SELECT l.* FROM profit_audit_log l' . $auditWhereSql
        . ' ORDER BY l.created_at DESC, l.audit_id DESC'
    );
    if (!$exportStmt) {
        throw new RuntimeException('Unable to prepare finance audit export.');
    }
    $exportParams = $auditParams;
    bindAuditParams($exportStmt, $auditTypes, $exportParams);
    if (!$exportStmt->execute()) {
        throw new RuntimeException('Unable to export finance audit entries.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="partner-profit-audit.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create finance audit export.');
    }
    fputcsv($output, ['When', 'Admin', 'Partner role', 'Action', 'Record', 'Summary']);
    $exportRows = $exportStmt->get_result();
    $csvSafe = static function ($value): string {
        $text = (string)$value;
        return preg_match('/^[\t\r ]*[=+\-@]/', $text) ? "'" . $text : $text;
    };
    while ($audit = $exportRows->fetch_assoc()) {
        $details = json_decode((string)$audit['details'], true);
        $details = is_array($details) ? $details : [];
        $adminIdForExport = $audit['admin_id'] !== null ? (int)$audit['admin_id'] : null;
        $adminLabel = profitAuditAdminLabel($adminIdForExport, $admins, $partnersByAdmin);
        $partnerRole = $adminIdForExport !== null && isset($partnersByAdmin[$adminIdForExport])
            ? profitAuditRoleLabel((string)$partnersByAdmin[$adminIdForExport]['role'])
            : '';
        $csvRow = [
            (string)$audit['created_at'],
            $adminLabel,
            $partnerRole,
            profitAuditActionLabel((string)$audit['action']),
            profitAuditRecordLabel($audit, $details),
            profitAuditSummary((string)$audit['action'], $details, $adminNames, $partnerNames),
        ];
        fputcsv($output, array_map($csvSafe, $csvRow));
    }
    fclose($output);
    exit;
}
$expenses = $report['expenses'];
$isFinance = profitPartnerHasRole($currentPartner, 'finance');
$isManaging = profitPartnerHasRole($currentPartner, 'managing');
$isPartnerBootstrap = !$partners;
$canEditPartners = $isPartnerBootstrap || $isManaging;
$selectedClosed = $view === 'month' && $report['status'] === 'closed';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Partner Profit &amp; Equity - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <style>
        @media print { .admin-sidebar, .no-print, form, button { display:none !important; } main { margin:0 !important; padding:0 !important; } }
        .finance-card { border:1px solid #e2e8f0; border-radius:14px; background:#fff; padding:18px; }
        .finance-table { width:100%; border-collapse:collapse; }
        .finance-table th,.finance-table td { border-bottom:1px solid #e2e8f0; padding:10px 12px; text-align:left; }
        .finance-table th { background:#f8fafc; font-size:12px; text-transform:uppercase; color:#64748b; }
        .finance-input { width:100%; border:1px solid #cbd5e1; border-radius:8px; padding:8px 10px; }
        .finance-button { border-radius:8px; padding:9px 13px; font-weight:600; background:#ff6b35; color:white; }
        .bar-track { height:130px; display:flex; align-items:flex-end; gap:5px; border-bottom:1px solid #cbd5e1; }
        .bar-item { flex:1; min-width:8px; background:#ff6b35; border-radius:4px 4px 0 0; }
    </style>
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div><h1 class="text-2xl font-bold text-gray-900">Partner Profit &amp; Equity</h1><p class="mt-1 text-sm text-gray-500">Income statement, retained earnings, distributions, and partner equity.</p></div>
        <div class="no-print flex gap-2"><button type="button" class="finance-button" onclick="window.print()">Print / Save PDF</button>
            <a class="rounded-lg border bg-white px-4 py-2 text-sm font-semibold" href="?export=statement&amp;view=<?= h($view) ?>&amp;year=<?= $year ?>&amp;month=<?= h(substr($month, 0, 7)) ?>&amp;mode=<?= h($mode) ?>">Export statement CSV</a>
            <a class="rounded-lg border bg-white px-4 py-2 text-sm font-semibold" href="?export=equity&amp;year=<?= $reportYear ?>&amp;mode=<?= h($mode) ?>">Export equity CSV</a>
        </div>
    </div>
    <?php if ($error !== ''): ?><div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"><?= h($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="mb-4 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-700"><?= h($notice) ?></div><?php endif; ?>
    <?php if (!$partners): ?><div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">Set up four real partner records and map each to a distinct admin account before using real-mode partner voting and equity.</div><?php endif; ?>
    <section class="finance-card mb-5 no-print">
        <form method="get" class="flex flex-wrap items-end gap-3">
            <label class="text-sm font-medium">View<select name="view" class="finance-input mt-1"><option value="month" <?= $view === 'month' ? 'selected' : '' ?>>Month</option><option value="year" <?= $view === 'year' ? 'selected' : '' ?>>Year</option></select></label>
            <label class="text-sm font-medium">Month<input type="month" name="month" value="<?= h(substr($month, 0, 7)) ?>" class="finance-input mt-1"></label>
            <label class="text-sm font-medium">Year<input type="number" name="year" min="2000" max="2100" value="<?= $reportYear ?>" class="finance-input mt-1"></label>
            <label class="text-sm font-medium">Data<select name="mode" class="finance-input mt-1"><option value="real" <?= $mode === 'real' ? 'selected' : '' ?>>Real</option><option value="demo" <?= $mode === 'demo' ? 'selected' : '' ?>>Study demo</option></select></label>
            <button class="finance-button">View report</button>
        </form>
    </section>
    <section class="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <?php foreach ([
            'Revenue' => $statement['revenue_cents'],
            'Cost of services' => $statement['cost_of_services_cents'],
            'Gross profit' => $statement['gross_profit_cents'],
            'Operating expenses' => $statement['operating_expenses_cents'],
            'Income tax' => $statement['income_tax_cents'],
            'Net income' => $statement['net_income_cents'],
            'Retained earnings to year end' => $retainedEarnings,
            ($mode === 'demo' ? 'Demo available retained earnings' : 'Available retained earnings') => $displayAvailableRetained,
        ] as $label => $value): ?>
        <div class="finance-card"><div class="text-sm text-slate-500"><?= h($label) ?></div><div class="mt-2 text-xl font-bold text-slate-900"><?= h(peso($value)) ?></div></div>
        <?php endforeach; ?>
    </section>
    <section class="finance-card mb-5">
        <div class="mb-3 flex items-center justify-between"><h2 class="text-lg font-semibold">Income statement · <?= $view === 'year' ? h((string)$year) : h(date('F Y', strtotime($month))) ?></h2>
            <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $selectedClosed || ($view === 'year' && $report['status'] === 'contains_closed') ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' ?>"><?= $selectedClosed || ($view === 'year' && $report['status'] === 'contains_closed') ? 'Includes closed snapshot' : 'Draft / live figures' ?></span></div>
        <table class="finance-table"><tbody>
            <tr><th>Revenue source</th><th>Amount</th></tr>
            <?php foreach (profitRevenueDisplayLines($report['revenue_sources'], $mode) as $revenueLine): ?>
            <tr><td><?= h($revenueLine['label']) ?></td><td><?= h(peso((int)$revenueLine['amount_cents'])) ?></td></tr>
            <?php endforeach; ?>
            <tr class="font-semibold"><td>Total revenue</td><td><?= h(peso($revenueTotal)) ?></td></tr>
            <tr><td>Cost of services</td><td><?= h(peso($statement['cost_of_services_cents'])) ?></td></tr>
            <tr class="font-semibold"><td>Gross profit</td><td><?= h(peso($statement['gross_profit_cents'])) ?></td></tr>
            <tr><td>Operating expenses</td><td><?= h(peso($statement['operating_expenses_cents'])) ?></td></tr>
            <tr><td>Income before tax</td><td><?= h(peso($statement['income_before_tax_cents'])) ?></td></tr>
            <tr><td>Income tax</td><td><?= h(peso($statement['income_tax_cents'])) ?></td></tr>
            <tr class="text-lg font-bold"><td>Net income</td><td><?= h(peso($statement['net_income_cents'])) ?></td></tr>
        </tbody></table>
    </section>
    <section class="grid gap-5 lg:grid-cols-2">
        <div class="finance-card">
            <h2 class="mb-3 text-lg font-semibold">Profit and equity by partner</h2>
            <?php if (!$reportPartners): ?><p class="text-sm text-slate-500">Configure the four real partner records below.</p><?php else: ?>
            <div class="overflow-x-auto"><table class="finance-table"><thead><tr><th>Partner</th><th>Share</th><th>Period profit</th><th>Total equity</th></tr></thead><tbody>
                <?php foreach ($reportPartners as $partner): $partnerId = (int)$partner['partner_id']; ?>
                <tr><td><?= h((string)$partner['name']) ?></td><td><?= h((string)$partner['share_percent']) ?>%</td><td><?= h(peso($partnerShares[$partnerId] ?? 0)) ?></td><td><?= h(peso($equities[$partnerId] ?? 0)) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
            <p class="mt-3 text-xs text-slate-500">Equity uses capital plus allocated closed net income through year-end, less recorded withdrawals.</p>
        </div>
        <div class="finance-card">
            <h2 class="mb-3 text-lg font-semibold">Monthly net income · <?= $reportYear ?></h2>
            <div class="bar-track" aria-label="Monthly net income chart">
                <?php foreach ($monthlyChart as $bar): $height = max(2, (int)round(abs($bar['net_income_cents']) * 100 / $chartMax)); ?>
                <div class="bar-item" title="<?= h(date('M', strtotime($bar['month']))) ?>: <?= h(peso($bar['net_income_cents'])) ?>" style="height:<?= min(100, $height) ?>%;<?= $bar['closed'] ? 'background:#15803d;' : '' ?>"></div>
                <?php endforeach; ?>
            </div>
            <div class="mt-2 flex justify-between text-xs text-slate-500"><span>Jan</span><span>Jun</span><span>Dec</span></div>
            <p class="mt-2 text-xs text-slate-500">Green bars are closed-period snapshots; orange bars are live draft calculations.</p>
        </div>
    </section>
    <details class="finance-card mt-5 no-print">
        <summary class="cursor-pointer text-lg font-semibold">Financial rates and service prices</summary>
        <p class="my-3 text-sm text-slate-500">All values are stored in the database configuration and applied to live draft calculations. Closed periods retain their saved figures.</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="save_config">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <?php
                $configLabels = [
                    'commission_bulk_percent' => 'Bulk feed commission (%)',
                    'commission_retail_percent' => 'Retail feed commission (%)',
                    'commission_vet_percent' => 'Veterinary medicine commission (%)',
                    'commission_tools_percent' => 'Tools and equipment commission (%)',
                    'commission_other_percent' => 'Other agricultural products commission (%)',
                    'fixed_order_fee' => 'Payment processing fee per completed order (₱)',
                    'cost_of_services_percent' => 'Cost of services (%)',
                    'income_tax_percent' => 'Income tax (%)',
                    'payout_percent' => 'Maximum payout (%)',
                    'ad_sponsored_post' => 'Sponsored Post (₱)',
                    'ad_tiktok_agrishort' => 'TikTok AgriShort (₱)',
                    'ad_featured_banner' => 'Featured Banner (₱)',
                    'ad_category_top_billing' => 'Category Top Billing (₱)',
                    'ad_push_broadcast' => 'Push Broadcast (₱)',
                ];
                foreach ($configLabels as $key => $label):
                ?>
                <label class="text-sm"><?= h($label) ?><input required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" name="config[<?= h($key) ?>]" value="<?= h((string)$config[$key]) ?>" class="finance-input mt-1" <?= $isManaging ? '' : 'disabled' ?>></label>
                <?php endforeach; ?>
            </div>
            <?php if ($isManaging): ?>
            <label class="mt-3 block text-sm">Reason (optional)<input name="reason" maxlength="500" class="finance-input mt-1"></label>
            <button class="finance-button mt-3">Save rates and service prices</button>
            <?php else: ?>
            <p class="mt-3 text-sm text-slate-500">Only the Managing Partner can change rates.</p>
            <?php endif; ?>
        </form>
    </details>
    <section class="finance-card mt-5">
        <div class="mb-3 flex items-center justify-between"><h2 class="text-lg font-semibold">Operating expenses</h2><span class="text-xs text-slate-500"><?= $isFinance ? 'Finance Partner access' : 'Finance Partner role required to edit' ?></span></div>
        <div class="mb-3 overflow-x-auto"><table class="finance-table"><thead><tr><th>Month</th><th>Category</th><th>Description</th><th>Amount</th><?php if ($isFinance && $mode === 'real'): ?><th class="no-print">Action</th><?php endif; ?></tr></thead><tbody>
            <?php foreach ($expenses as $index => $expense): $expenseFormId = 'expense-form-' . (int)($expense['expense_id'] ?? $index); ?><tr>
                <td><?= h(date('M Y', strtotime($expense['period_month'] ?? $report['period_month']))) ?></td>
                <?php if ($isFinance && $mode === 'real' && !empty($expense['expense_id'])): ?>
                <td><input form="<?= h($expenseFormId) ?>" name="category" required maxlength="120" value="<?= h($expense['category']) ?>" class="finance-input"></td>
                <td><input form="<?= h($expenseFormId) ?>" name="description" maxlength="500" value="<?= h($expense['description']) ?>" class="finance-input"></td>
                <td><input form="<?= h($expenseFormId) ?>" name="amount" required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" value="<?= h(profitCentsToDecimal($expense['amount_cents'])) ?>" class="finance-input"></td>
                    <td class="no-print"><form id="<?= h($expenseFormId) ?>" method="post" class="inline-flex flex-wrap items-center gap-2"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="period_month" value="<?= h((string)$expense['period_month']) ?>"><input type="hidden" name="expense_id" value="<?= (int)$expense['expense_id'] ?>"><button name="action" value="save_expense" class="text-blue-700">Save</button><button name="action" value="delete_expense" class="text-red-600" onclick="return confirm('Delete this expense?')">Delete</button><label class="text-xs"><input type="checkbox" name="admin_override" value="1"> Override</label><input name="override_reason" maxlength="500" placeholder="Reason if closed" class="w-32 rounded border px-2 py-1 text-xs"></form></td>
                <?php else: ?><td><?= h($expense['category']) ?></td><td><?= h($expense['description']) ?></td><td><?= h(peso($expense['amount_cents'])) ?></td><?php if ($isFinance && $mode === 'real'): ?><td class="no-print"></td><?php endif; ?><?php endif; ?>
            </tr><?php endforeach; ?>
            <?php if (!$expenses): ?><tr><td colspan="5" class="text-slate-500">No expense entries for this period.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($isFinance && $mode === 'real'): ?>
        <form method="post" class="no-print grid gap-3 md:grid-cols-5">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="save_expense"><input type="hidden" name="data_mode" value="real">
            <label class="text-sm">Month<input required type="month" name="period_month" value="<?= h(substr($month, 0, 7)) ?>" class="finance-input mt-1"></label>
            <label class="text-sm">Category<input required maxlength="120" name="category" class="finance-input mt-1"></label>
            <label class="text-sm">Amount (₱)<input required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" name="amount" class="finance-input mt-1"></label>
            <label class="text-sm">Description<input maxlength="500" name="description" class="finance-input mt-1"></label>
            <button class="finance-button self-end">Add expense</button>
            <label class="text-sm md:col-span-2"><input type="checkbox" name="admin_override" value="1"> Admin override for a closed period</label>
            <label class="text-sm md:col-span-3">Override reason<input name="override_reason" maxlength="500" class="finance-input mt-1"></label>
        </form>
        <?php endif; ?>
    </section>
    <section class="finance-card mt-5">
        <div class="mb-3 flex items-center justify-between"><h2 class="text-lg font-semibold">Period closing</h2><span class="text-sm text-slate-500"><?= $selectedClosed ? 'This month is locked.' : 'Closing snapshots and locks the selected month.' ?></span></div>
        <?php if ($view === 'month' && !$selectedClosed): ?>
        <form method="post" class="no-print flex flex-wrap items-end gap-3" onsubmit="return confirm('Close this period? Closing snapshots the figures.')">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="close_period"><input type="hidden" name="period_month" value="<?= h($month) ?>"><input type="hidden" name="data_mode" value="<?= h($mode) ?>">
            <button class="finance-button">Close <?= h(date('F Y', strtotime($month))) ?></button>
        </form>
        <?php elseif ($view === 'month' && $selectedClosed): ?><div class="text-sm text-slate-600">Closed <?= h((string)($report['closed_at'] ?? '')) ?>. Existing figures are preserved as a snapshot.</div><?php endif; ?>
    </section>
    <?php if ($mode === 'real'): ?>
    <section class="finance-card mt-5">
        <h2 class="mb-3 text-lg font-semibold">Advertising services</h2>
        <?php if ($isFinance): ?>
        <form method="post" class="no-print mb-4 grid gap-3 md:grid-cols-6">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="save_advertising"><input type="hidden" name="data_mode" value="real">
            <label class="text-sm">Service month<input required type="month" name="billing_month" value="<?= h(substr($month, 0, 7)) ?>" class="finance-input mt-1"></label>
            <label class="text-sm">Store<select required name="merchant_id" class="finance-input mt-1"><option value="">Select</option><?php foreach ($merchants as $merchant): ?><option value="<?= (int)$merchant['merchant_id'] ?>"><?= h($merchant['business_name']) ?></option><?php endforeach; ?></select></label>
            <label class="text-sm">Service<select name="service" class="finance-input mt-1"><?php foreach (['Sponsored Post','TikTok AgriShort','Featured Banner','Category Top Billing','Push Broadcast'] as $service): ?><option value="<?= h($service) ?>"><?= h($service) ?></option><?php endforeach; ?></select></label>
            <label class="text-sm">Configured amount<input required inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" name="amount" class="finance-input mt-1"></label>
            <button class="finance-button self-end">Record advertising entry</button>
            <label class="text-sm md:col-span-2"><input type="checkbox" name="admin_override" value="1"> Admin override for closed period</label>
            <label class="text-sm md:col-span-4">Override reason<input name="override_reason" maxlength="500" class="finance-input mt-1"></label>
        </form>
        <?php else: ?><p class="mb-4 text-sm text-slate-500">Assign the Finance Partner role to record advertising entries.</p><?php endif; ?>
        <div>
            <h3 class="mb-2 font-semibold">Advertising revenue</h3><div class="overflow-x-auto"><table class="finance-table"><thead><tr><th>Date</th><th>Store</th><th>Service</th><th>Amount</th></tr></thead><tbody>
            <?php
            $start = $view === 'year' ? sprintf('%04d-01-01', $year) : $month;
            $end = (new DateTimeImmutable($start))->modify($view === 'year' ? '+1 year' : '+1 month')->format('Y-m-d');
            $billingStmt = $conn->prepare('SELECT entry.service_date AS entry_date, entry.amount, entry.service, ps.business_name FROM profit_advertisements entry JOIN partner_stores ps ON ps.merchant_id=entry.merchant_id WHERE entry.service_date >= ? AND entry.service_date < ? AND entry.demo_id IS NULL ORDER BY entry.service_date DESC LIMIT 100');
            if (!$billingStmt) {
                throw new RuntimeException('Unable to prepare advertising report.');
            }
            $billingStmt->bind_param('ss', $start, $end);
            if (!$billingStmt->execute()) {
                throw new RuntimeException('Unable to load advertising entries.');
            }
            $billingRows = $billingStmt->get_result();
            while ($billing = $billingRows->fetch_assoc()):
            ?><tr><td><?= h((string)$billing['entry_date']) ?></td><td><?= h($billing['business_name']) ?></td><td><?= h($billing['service']) ?></td><td><?= h(peso(profitMoneyToCents((string)$billing['amount']))) ?></td></tr><?php endwhile; ?>
            </tbody></table></div></div>
    </section>
    <?php endif; ?>
    <section class="finance-card mt-5">
        <h2 class="mb-3 text-lg font-semibold">Partner records and roles</h2>
        <?php if (count($partners) !== 4): ?><p class="mb-3 text-sm text-amber-700">The business has four partners. Enter all four together, map a distinct admin login to each, and keep shares totaling exactly 100%.</p><?php endif; ?>
        <?php if (!$canEditPartners): ?>
        <p class="mb-3 text-sm text-slate-500">Only the Managing Partner can change partner records.</p>
        <?php else: ?>
        <form method="post" class="no-print">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="save_partners">
            <div class="overflow-x-auto"><table class="finance-table"><thead><tr><th>Partner name</th><th>Admin login</th><th>Share %</th><th>Capital (₱)</th><th>Role</th></tr></thead><tbody>
                <?php for ($index = 0; $index < 4; $index++): $partner = $partners[$index] ?? null; ?>
                <tr>
                    <td><input name="partner_name[]" required maxlength="150" value="<?= h((string)($partner['name'] ?? '')) ?>" class="finance-input"></td>
                    <td><select name="user_id[]" required class="finance-input"><option value="">Select admin</option><?php foreach ($admins as $admin): ?><option value="<?= (int)$admin['id'] ?>" <?= (int)($partner['user_id'] ?? 0) === (int)$admin['id'] ? 'selected' : '' ?>><?= h($admin['username']) ?><?= $admin['email'] ? ' · ' . h($admin['email']) : '' ?></option><?php endforeach; ?></select></td>
                    <td><input name="share_percent[]" required value="<?= h((string)($partner['share_percent'] ?? '25.00')) ?>" class="finance-input"></td>
                    <td><input name="capital_contribution[]" required value="<?= h((string)($partner['capital_contribution'] ?? '750000.00')) ?>" class="finance-input"></td>
                    <td><select name="role[]" class="finance-input"><?php foreach (['partner' => 'Partner', 'finance' => 'Finance Partner', 'managing' => 'Managing Partner', 'finance_managing' => 'Finance + Managing'] as $role => $roleLabel): ?><option value="<?= h($role) ?>" <?= ($partner['role'] ?? 'partner') === $role ? 'selected' : '' ?>><?= h($roleLabel) ?></option><?php endforeach; ?></select></td>
                    <input type="hidden" name="partner_id[]" value="<?= (int)($partner['partner_id'] ?? 0) ?>">
                </tr>
                <?php endfor; ?>
            </tbody></table></div>
            <?php if (!$isPartnerBootstrap): ?>
            <label class="mt-3 block text-sm">Reason for partner changes<input name="reason" required maxlength="500" class="finance-input mt-1"></label>
            <?php else: ?>
            <label class="mt-3 block text-sm">Reason (optional)<input name="reason" maxlength="500" class="finance-input mt-1"></label>
            <?php endif; ?>
            <button class="finance-button mt-3">Save four partners</button>
        </form>
        <?php endif; ?>
        <p class="mt-2 text-xs text-slate-500">Partner votes use distinct mapped accounts. Finance Partner can edit expenses and record advertising entries; Managing Partner can propose and record approved distributions.</p>
    </section>
    <?php if ($mode === 'real'): ?>
    <section class="finance-card mt-5">
        <h2 class="mb-3 text-lg font-semibold">Distributions and withdrawals</h2>
        <?php if ($isManaging && $closedPeriods): ?>
        <form method="post" class="no-print mb-4 grid gap-3 md:grid-cols-4">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="propose_distribution">
            <label class="text-sm md:col-span-2">Closed period<select name="period_id" required class="finance-input mt-1"><?php foreach ($closedPeriods as $period): ?><option value="<?= (int)$period['period_id'] ?>"><?= h(date('F Y', strtotime($period['period_month']))) ?> · <?= h(peso(profitMoneyToCents((string)$period['net_income']))) ?></option><?php endforeach; ?></select></label>
            <label class="text-sm">Proposed amount (₱)<input required inputmode="decimal" name="proposed_amount" class="finance-input mt-1"></label>
            <label class="text-sm">Reason / note<input required maxlength="500" name="note" class="finance-input mt-1"></label>
            <button class="finance-button md:col-span-4">Propose distribution · max payout <?= h($config['payout_percent']) ?>%</button>
        </form>
        <?php elseif (!$isManaging): ?><p class="mb-4 text-sm text-slate-500">Assign the Managing Partner role to propose or record distributions.</p><?php endif; ?>
        <div class="space-y-3">
            <?php foreach ($distributions as $distribution): ?>
            <article class="rounded-lg border border-slate-200 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2"><div><strong><?= h(date('F Y', strtotime($distribution['period_month']))) ?></strong> · <?= h(peso(profitMoneyToCents((string)$distribution['proposed_amount']))) ?> · <?= h(ucfirst($distribution['status'])) ?></div><div class="text-sm text-slate-500">Votes: <?= (int)$distribution['approvals'] ?> approve / <?= (int)$distribution['rejections'] ?> reject</div></div>
                <p class="my-2 text-sm"><?= h($distribution['note']) ?></p>
                <?php if ($currentPartner && $distribution['status'] === 'pending'): ?><form method="post" class="no-print inline-flex gap-2"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="vote_distribution"><input type="hidden" name="distribution_id" value="<?= (int)$distribution['distribution_id'] ?>"><button name="vote" value="approved" class="rounded border border-green-300 px-3 py-1 text-sm text-green-800">Approve</button><button name="vote" value="rejected" class="rounded border border-red-300 px-3 py-1 text-sm text-red-800">Reject</button></form><?php endif; ?>
                <?php if ($isManaging && $distribution['status'] === 'approved'): ?><form method="post" class="no-print mt-2" onsubmit="return confirm('Record withdrawals for all partners?')"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="record_distribution"><input type="hidden" name="distribution_id" value="<?= (int)$distribution['distribution_id'] ?>"><button class="finance-button">Record approved withdrawals</button></form><?php endif; ?>
            </article>
            <?php endforeach; ?>
            <?php if (!$distributions): ?><p class="text-sm text-slate-500">No distribution proposals yet.</p><?php endif; ?>
        </div>
        <p class="mt-3 text-xs text-slate-500">A proposal needs three approving partner votes. Recording it allocates withdrawals by current share; withdrawals are blocked above available retained earnings.</p>
    </section>
    <?php endif; ?>
    <section class="finance-card mt-5">
        <h2 class="mb-3 text-lg font-semibold">Recent audit log</h2>
        <form method="get" class="mb-4 grid gap-3 md:grid-cols-5">
            <?php foreach ($auditPageContext as $contextKey => $contextValue): ?><input type="hidden" name="<?= h((string)$contextKey) ?>" value="<?= h((string)$contextValue) ?>"><?php endforeach; ?>
            <label class="text-sm">Action
                <select name="audit_action" class="finance-input mt-1">
                    <option value="">All actions</option>
                    <?php foreach ($auditActions as $actionOption): ?><option value="<?= h((string)$actionOption) ?>" <?= $auditActionFilter === $actionOption ? 'selected' : '' ?>><?= h(profitAuditActionLabel((string)$actionOption)) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="text-sm">Admin
                <select name="audit_admin" class="finance-input mt-1">
                    <option value="">All admins</option>
                    <?php foreach ($admins as $adminOption): ?>
                        <?php $adminOptionId = (int)$adminOption['id']; ?>
                        <option value="<?= $adminOptionId ?>" <?= $auditAdminFilter === $adminOptionId ? 'selected' : '' ?>><?= h(profitAuditAdminLabel($adminOptionId, $admins, $partnersByAdmin)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="text-sm">From
                <input type="date" name="audit_from" value="<?= h($auditFromFilter) ?>" class="finance-input mt-1">
            </label>
            <label class="text-sm">To
                <input type="date" name="audit_to" value="<?= h($auditToFilter) ?>" class="finance-input mt-1">
            </label>
            <div class="flex items-end gap-2">
                <button class="finance-button">Filter</button>
                <a class="finance-button" href="?<?= h(http_build_query($auditPageContext)) ?>">Reset</a>
            </div>
        </form>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600">
            <span><?= number_format($auditTotal) ?> entr<?= $auditTotal === 1 ? 'y' : 'ies' ?> · page <?= $auditPage ?> of <?= $auditPages ?></span>
            <a class="finance-button" href="?<?= h(http_build_query(array_merge($auditNavigationParams, ['audit_export' => 'csv']))) ?>">Export filtered CSV</a>
        </div>
        <div class="overflow-x-auto"><table class="finance-table"><thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Record</th><th>Summary / Details</th></tr></thead><tbody>
            <?php foreach ($auditRows as $audit): ?>
                <?php
                $auditDetails = json_decode((string)$audit['details'], true);
                $auditDetails = is_array($auditDetails) ? $auditDetails : [];
                $oldAuditValues = is_array($auditDetails['old_values'] ?? null) ? $auditDetails['old_values'] : [];
                $newAuditValues = is_array($auditDetails['new_values'] ?? null) ? $auditDetails['new_values'] : [];
                $auditDiffRows = profitAuditDiffRows($oldAuditValues, $newAuditValues);
                $firstTimePartnerSetup = $audit['action'] === 'partners_updated' && !$oldAuditValues && $newAuditValues;
                if (!$auditDiffRows && !$firstTimePartnerSetup) {
                    foreach ($auditDetails as $detailKey => $detailValue) {
                        if (in_array((string)$detailKey, ['old_values', 'new_values', 'reason'], true)
                            || profitAuditIsSensitiveField((string)$detailKey)) {
                            continue;
                        }
                        if (is_scalar($detailValue) || $detailValue === null) {
                            $auditDiffRows[] = [
                                'field' => profitAuditFieldLabel((string)$detailKey),
                                'key' => (string)$detailKey,
                                'old' => null,
                                'new' => $detailValue,
                            ];
                        }
                    }
                }
                ?>
                <tr>
                    <td><?= h((string)$audit['created_at']) ?></td>
                    <?php $auditAdminDisplay = profitAuditAdminInfo($audit['admin_id'] !== null ? (int)$audit['admin_id'] : null, $admins, $partnersByAdmin); ?>
                    <td><strong><?= h($auditAdminDisplay['email']) ?></strong><br><small class="text-slate-500"><?= h($auditAdminDisplay['partner']) ?></small></td>
                    <td><?= h(profitAuditActionLabel((string)$audit['action'])) ?></td>
                    <td><?= h(profitAuditRecordLabel($audit, $auditDetails)) ?></td>
                    <td>
                        <strong><?= h(profitAuditSummary((string)$audit['action'], $auditDetails, $adminNames, $partnerNames)) ?></strong>
                        <details class="mt-1">
                            <summary class="cursor-pointer text-sm text-blue-700">View details</summary>
                            <div class="mt-2 space-y-3">
                                <?php if ($firstTimePartnerSetup): ?>
                                    <div class="overflow-x-auto">
                                        <table class="finance-table">
                                            <thead><tr><th>Name</th><th>Admin account</th><th>Share</th><th>Capital</th><th>Role</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($newAuditValues as $newPartner): ?>
                                                    <?php
                                                    if (!is_array($newPartner)) {
                                                        continue;
                                                    }
                                                    $mappedAdminId = isset($newPartner['admin_id']) ? (int)$newPartner['admin_id'] : null;
                                                    ?>
                                                    <tr>
                                                        <td><?= h((string)($newPartner['name'] ?? '')) ?></td>
                                                        <td><?= h(profitAuditResolveId($mappedAdminId, $adminNames)) ?></td>
                                                        <td><?= h(profitAuditFormatValue('share_percent', $newPartner['share_percent'] ?? null)) ?></td>
                                                        <td><?= h(profitAuditFormatValue('capital_contribution', $newPartner['capital_contribution'] ?? null)) ?></td>
                                                        <td><?= h(profitAuditRoleLabel((string)($newPartner['role'] ?? ''))) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php elseif ($auditDiffRows): ?>
                                    <div class="overflow-x-auto">
                                        <table class="finance-table">
                                            <thead><tr><th>Field</th><th>Old</th><th>New</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($auditDiffRows as $diff): ?>
                                                    <?php
                                                    $fieldKey = (string)$diff['key'];
                                                    $formatAuditDiffValue = static function ($value) use ($fieldKey, $adminNames, $partnerNames): string {
                                                        if ($fieldKey === 'admin_id') {
                                                            return profitAuditResolveId($value !== null ? (string)$value : null, $adminNames);
                                                        }
                                                        if ($fieldKey === 'partner_id') {
                                                            return profitAuditResolveId($value !== null ? (string)$value : null, $partnerNames);
                                                        }
                                                        return profitAuditFormatValue($fieldKey, $value);
                                                    };
                                                    ?>
                                                    <tr>
                                                        <td><?= h((string)$diff['field']) ?></td>
                                                        <td><?= h($formatAuditDiffValue($diff['old'])) ?></td>
                                                        <td><?= h($formatAuditDiffValue($diff['new'])) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <p class="text-sm text-slate-500">No changed fields were recorded.</p>
                                <?php endif; ?>
                                <?php if (trim((string)($auditDetails['reason'] ?? '')) !== ''): ?>
                                    <p class="text-sm"><strong>Reason:</strong> <?= h((string)$auditDetails['reason']) ?></p>
                                <?php endif; ?>
                                <details>
                                    <summary class="cursor-pointer text-sm text-slate-600">Technical details (raw JSON)</summary>
                                    <pre class="mt-1 whitespace-pre-wrap break-words text-xs"><?= h(formatProfitAuditDetails((string)$audit['details'], $adminNames, $partnerNames)) ?></pre>
                                </details>
                            </div>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$auditRows): ?><tr><td colspan="5" class="text-slate-500">No changes recorded yet.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($auditPages > 1): ?>
            <nav class="mt-4 flex items-center justify-between text-sm" aria-label="Audit log pages">
                <?php if ($auditPage > 1): ?>
                    <a class="finance-button" href="?<?= h(http_build_query(array_merge($auditNavigationParams, ['audit_page' => $auditPage - 1]))) ?>">Previous</a>
                <?php else: ?><span></span><?php endif; ?>
                <?php if ($auditPage < $auditPages): ?>
                    <a class="finance-button" href="?<?= h(http_build_query(array_merge($auditNavigationParams, ['audit_page' => $auditPage + 1]))) ?>">Next</a>
                <?php else: ?><span></span><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
