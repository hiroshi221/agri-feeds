<?php

require_once __DIR__ . '/partner_profit_config.php';

function profitMoneyToCents(string|int $value): int
{
    $text = trim((string)$value);
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $text, $matches)) {
        throw new InvalidArgumentException('Money values must have no more than two decimal places.');
    }
    $fraction = str_pad($matches[3] ?? '', 2, '0');
    $cents = ((int)$matches[2] * 100) + (int)$fraction;
    return ($matches[1] ?? '') === '-' ? -$cents : $cents;
}

function profitCentsToDecimal(int $cents): string
{
    $sign = $cents < 0 ? '-' : '';
    $absolute = abs($cents);
    return $sign . intdiv($absolute, 100) . '.' . str_pad((string)($absolute % 100), 2, '0', STR_PAD_LEFT);
}

function profitRateToBasisPoints(string|int $percent): int
{
    $text = trim((string)$percent);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $text)) {
        throw new InvalidArgumentException('Percentages must have no more than two decimal places.');
    }
    [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
    return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
}

function profitRoundRatioHalfUp(int $amount, int $numerator, int $denominator): int
{
    if ($denominator < 1 || $numerator < 0) {
        throw new InvalidArgumentException('Invalid financial calculation ratio.');
    }
    $negative = $amount < 0;
    $absolute = abs($amount);
    $base = intdiv($absolute, $denominator) * $numerator;
    $remainderProduct = ($absolute % $denominator) * $numerator;
    $rounded = $base + intdiv($remainderProduct, $denominator);
    if (($remainderProduct % $denominator) * 2 >= $denominator) {
        $rounded++;
    }
    return $negative ? -$rounded : $rounded;
}

function calculatePartnerIncomeStatement(
    int $revenueCents,
    int $operatingExpenseCents,
    string|int $costPercent,
    string|int $taxPercent
): array {
    if ($revenueCents < 0 || $operatingExpenseCents < 0) {
        throw new InvalidArgumentException('Revenue and operating expenses cannot be negative.');
    }
    $costBps = profitRateToBasisPoints($costPercent);
    $taxBps = profitRateToBasisPoints($taxPercent);
    $cost = profitRoundRatioHalfUp($revenueCents, $costBps, 10000);
    $gross = $revenueCents - $cost;
    $beforeTax = $gross - $operatingExpenseCents;
    $tax = $beforeTax > 0 ? profitRoundRatioHalfUp($beforeTax, $taxBps, 10000) : 0;
    // The study's net figure is one centavo lower because it retained unrounded amortization.
    $net = $beforeTax - $tax;

    return [
        'revenue_cents' => $revenueCents,
        'cost_of_services_cents' => $cost,
        'gross_profit_cents' => $gross,
        'operating_expenses_cents' => $operatingExpenseCents,
        'income_before_tax_cents' => $beforeTax,
        'income_tax_cents' => $tax,
        'net_income_cents' => $net,
    ];
}

function allocatePartnerShares(int $netIncomeCents, array $partners): array
{
    if (!$partners) {
        throw new InvalidArgumentException('At least one partner is required to allocate income.');
    }
    $weighted = [];
    $totalBasisPoints = 0;
    foreach ($partners as $partner) {
        $id = (int)($partner['partner_id'] ?? 0);
        $share = profitRateToBasisPoints((string)($partner['share_percent'] ?? '0'));
        if ($id < 1 || $share < 0) {
            throw new InvalidArgumentException('Partner IDs and shares must be valid.');
        }
        $totalBasisPoints += $share;
        $weighted[] = ['partner_id' => $id, 'share_bps' => $share];
    }
    if ($totalBasisPoints !== 10000) {
        throw new InvalidArgumentException('Partner shares must total exactly 100.00%.');
    }

    $absoluteNet = abs($netIncomeCents);
    $allocatedTotal = 0;
    foreach ($weighted as &$partner) {
        $wholeNet = intdiv($absoluteNet, 10000);
        $fractionalNet = $absoluteNet % 10000;
        $fractionalShare = $fractionalNet * $partner['share_bps'];
        $partner['allocated_cents'] = ($wholeNet * $partner['share_bps'])
            + intdiv($fractionalShare, 10000);
        $partner['remainder'] = $fractionalShare % 10000;
        $allocatedTotal += $partner['allocated_cents'];
    }
    unset($partner);

    $extraCents = $absoluteNet - $allocatedTotal;
    usort($weighted, static function (array $left, array $right): int {
        return ($right['remainder'] <=> $left['remainder'])
            ?: ($left['partner_id'] <=> $right['partner_id']);
    });
    for ($index = 0; $index < $extraCents; $index++) {
        $weighted[$index % count($weighted)]['allocated_cents']++;
    }

    $result = [];
    foreach ($weighted as $partner) {
        $result[$partner['partner_id']] = $netIncomeCents < 0
            ? -$partner['allocated_cents']
            : $partner['allocated_cents'];
    }
    ksort($result);
    return $result;
}

function calculateRevenueCommissionCents(int $orderSubtotalCents, string $categoryName, array $config): int
{
    $rates = [
        'Commercial Feeds (Bulk)' => $config['commission_bulk_percent'] ?? '0',
        'Retail Feeds & Supplements' => $config['commission_retail_percent'] ?? '0',
        'Veterinary Medicines' => $config['commission_vet_percent'] ?? '0',
        'Farm Tools & Equipment' => $config['commission_tools_percent'] ?? '0',
        'Other Agricultural Products' => $config['commission_other_percent'] ?? '0',
    ];
    $rate = $rates[$categoryName] ?? '0';
    return profitRoundRatioHalfUp($orderSubtotalCents, profitRateToBasisPoints($rate), 10000);
}

function calculatePaymentProcessingFeesCents(int $completedOrderCount, string|int $feePerOrder): int
{
    if ($completedOrderCount < 0) {
        throw new InvalidArgumentException('Completed order count cannot be negative.');
    }
    return $completedOrderCount * profitMoneyToCents((string)$feePerOrder);
}

function profitRevenueStreamLabels(): array
{
    return [
        'commission' => 'Profit from Feed Sales Commissions',
        'delivery' => 'Profit from Delivery Fees',
        'advertising' => 'Profit from Advertising Services',
        'payment_processing' => 'Profit from Payment Processing Fees',
    ];
}

function profitRevenueDisplayLines(array $sources, string $mode): array
{
    $lines = [];
    foreach (profitRevenueStreamLabels() as $key => $label) {
        $lines[] = ['label' => $label, 'amount_cents' => (int)($sources[$key] ?? 0)];
    }
    if ($mode === 'demo') {
        $lines[] = ['label' => 'Study forecast total (not split by stream)', 'amount_cents' => (int)($sources['demo'] ?? 0)];
    }
    if ((int)($sources['subscription_legacy'] ?? 0) !== 0) {
        $lines[] = ['label' => 'Subscriptions (legacy)', 'amount_cents' => (int)$sources['subscription_legacy']];
    }
    return $lines;
}

function profitRevenueSourceTotal(array $sources): int
{
    return array_sum(array_map('intval', $sources));
}

function profitDemoRevenueSourceKey(string $source): ?string
{
    return [
        'feed_sales_commission' => 'commission',
        'delivery_fees' => 'delivery',
        'advertising_services' => 'advertising',
        'payment_processing_fees' => 'payment_processing',
        'demo_revenue' => 'demo',
    ][$source] ?? null;
}

function profitClosedRevenueSources(array $row): array
{
    return [
        'commission' => profitMoneyToCents((string)($row['revenue_commission'] ?? '0.00')),
        'delivery' => profitMoneyToCents((string)($row['revenue_delivery'] ?? '0.00')),
        'advertising' => profitMoneyToCents((string)($row['revenue_advertising'] ?? '0.00')),
        'payment_processing' => profitMoneyToCents((string)($row['revenue_payment_processing'] ?? '0.00')),
        'demo' => profitMoneyToCents((string)($row['revenue_demo'] ?? '0.00')),
        'subscription_legacy' => profitMoneyToCents((string)($row['revenue_subscription'] ?? '0.00')),
    ];
}

function profitPeriodMonth(string $yearMonth): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m', $yearMonth);
    if (!$date || $date->format('Y-m') !== $yearMonth) {
        throw new InvalidArgumentException('Choose a valid accounting month.');
    }
    return $date->format('Y-m-01');
}

function profitPeriodIsClosed(mysqli $conn, string $month, string $mode): bool
{
    $stmt = $conn->prepare("SELECT period_id FROM profit_periods WHERE period_month = ? AND data_mode = ? AND status = 'closed' LIMIT 1");
    if (!$stmt) {
        throw new RuntimeException('Unable to check accounting period status.');
    }
    $stmt->bind_param('ss', $month, $mode);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to check accounting period status.');
    }
    return $stmt->get_result()->num_rows > 0;
}

function validateProfitPeriodEdit(bool $closed, bool $adminOverride, string $overrideReason): void
{
    if ($closed && (!$adminOverride || trim($overrideReason) === '')) {
        throw new DomainException('This period is closed. An admin override and audit reason are required to edit it.');
    }
}

function validateProfitDistributionAmount(
    int $amountCents,
    int $periodNetIncomeCents,
    string $payoutPercent,
    int $availableRetainedEarningsCents
): void {
    $allowedCents = profitRoundRatioHalfUp(
        $periodNetIncomeCents,
        profitRateToBasisPoints($payoutPercent),
        10000
    );
    if ($amountCents < 1 || $amountCents > $allowedCents || $amountCents > $availableRetainedEarningsCents) {
        throw new DomainException('The proposal exceeds the configured payout limit or available retained earnings.');
    }
}

function logProfitAudit(mysqli $conn, ?int $adminId, string $action, string $entityType, ?int $entityId, array $details): void
{
    $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Unable to encode finance audit details.');
    }
    $stmt = $conn->prepare('INSERT INTO profit_audit_log (admin_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare finance audit entry.');
    }
    $stmt->bind_param('issis', $adminId, $action, $entityType, $entityId, $json);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to save finance audit entry.');
    }
}

function profitAuditResolveId(int|string|null $id, array $names): string
{
    if ($id === null || $id === '') {
        return 'Unknown';
    }
    if ((int)$id < 1) {
        return 'Unknown (id ' . (int)$id . ')';
    }
    return isset($names[(int)$id]) ? (string)$names[(int)$id] : 'Unknown (id ' . (int)$id . ')';
}

function profitAuditIsSensitiveField(string $field): bool
{
    return preg_match('/password|passwd|token|secret|credential|authorization|api[_-]?key/i', $field) === 1;
}

function profitAuditSafeDetails(array $details, array $adminNames = [], array $partnerNames = []): array
{
    $clean = [];
    foreach ($details as $key => $value) {
        if (profitAuditIsSensitiveField((string)$key)) {
            continue;
        }
        if (is_array($value)) {
            $clean[$key] = profitAuditSafeDetails($value, $adminNames, $partnerNames);
        } elseif ($key === 'admin_id') {
            $clean[$key] = profitAuditResolveId(is_scalar($value) ? (string)$value : null, $adminNames);
        } elseif ($key === 'partner_id') {
            $clean[$key] = profitAuditResolveId(is_scalar($value) ? (string)$value : null, $partnerNames);
        } else {
            $clean[$key] = $value;
        }
    }
    return $clean;
}

function profitAuditIsList(array $values): bool
{
    $index = 0;
    foreach (array_keys($values) as $key) {
        if ($key !== $index++) {
            return false;
        }
    }
    return true;
}

function profitAuditDiffRows(array $oldValues, array $newValues): array
{
    $oldList = $oldValues === [] ? profitAuditIsList($newValues) : profitAuditIsList($oldValues);
    $newList = $newValues === [] ? profitAuditIsList($oldValues) : profitAuditIsList($newValues);
    if ($oldList || $newList) {
        $oldById = [];
        foreach ($oldValues as $index => $row) {
            if (is_array($row)) {
                $oldById[(string)($row['partner_id'] ?? $row['id'] ?? $index)] = $row;
            }
        }
        $rows = [];
        foreach ($newValues as $index => $newRow) {
            if (!is_array($newRow)) {
                continue;
            }
            $id = (string)($newRow['partner_id'] ?? $newRow['id'] ?? $index);
            $oldRow = $oldById[$id] ?? [];
            $name = (string)($newRow['name'] ?? $oldRow['name'] ?? 'Record ' . $id);
            foreach ($newRow as $field => $newValue) {
                if (in_array($field, ['partner_id', 'id'], true) || profitAuditIsSensitiveField((string)$field)) {
                    continue;
                }
                if (!array_key_exists($field, $oldRow) || (string)$oldRow[$field] !== (string)$newValue) {
                    $rows[] = [
                        'field' => $name . ' · ' . profitAuditFieldLabel((string)$field),
                        'old' => $oldRow[$field] ?? null,
                        'new' => $newValue,
                        'key' => (string)$field,
                    ];
                }
            }
        }
        return $rows;
    }

    $rows = [];
    foreach ($newValues as $field => $newValue) {
        if (!profitAuditIsSensitiveField((string)$field)
            && (!array_key_exists($field, $oldValues) || (string)$oldValues[$field] !== (string)$newValue)) {
            $rows[] = [
                'field' => profitAuditFieldLabel((string)$field),
                'old' => $oldValues[$field] ?? null,
                'new' => $newValue,
                'key' => (string)$field,
            ];
        }
    }
    return $rows;
}

function profitAuditFieldLabel(string $field): string
{
    $labels = [
        'name' => 'Name',
        'admin_id' => 'Admin account',
        'share_percent' => 'Share',
        'capital_contribution' => 'Capital',
        'role' => 'Role',
        'commission_bulk_percent' => 'Bulk commission',
        'commission_retail_percent' => 'Retail commission',
        'commission_vet_percent' => 'Veterinary commission',
        'commission_tools_percent' => 'Tools commission',
        'commission_other_percent' => 'Other commission',
        'cost_of_services_percent' => 'Cost of services',
        'income_tax_percent' => 'Income tax',
        'fixed_order_fee' => 'Payment processing fee per completed order',
        'subscription_basic' => 'Basic subscription (legacy config)',
        'subscription_pro' => 'Pro subscription (legacy config)',
        'subscription_enterprise' => 'Enterprise subscription (legacy config)',
        'payout_percent' => 'Payout rate',
    ];
    return $labels[$field] ?? ucwords(str_replace('_', ' ', $field));
}

function profitAuditRoleLabel(string $role): string
{
    $labels = [
        'partner' => 'Partner',
        'finance' => 'Finance Partner',
        'managing' => 'Managing Partner',
        'finance_managing' => 'Finance + Managing Partner',
    ];
    return $labels[$role] ?? $role;
}

function profitAuditActionLabel(string $action): string
{
    $labels = [
        'partners_updated' => 'Partners updated',
        'config_updated' => 'Rates updated',
        'period_closed' => 'Period closed',
        'closed_period_override' => 'Closed period override',
        'expense_created' => 'Expense added',
        'expense_updated' => 'Expense updated',
        'expense_deleted' => 'Expense deleted',
        'billing_created' => 'Billing added',
        'advertising_created' => 'Advertising entry added',
        'distribution_proposed' => 'Distribution proposed',
        'distribution_voted' => 'Distribution voted',
        'distribution_recorded' => 'Distribution recorded',
    ];
    return $labels[$action] ?? $action;
}

function profitAuditAdminDisplay(?array $admin, ?array $partner): array
{
    $email = trim((string)($admin['email'] ?? ''));
    if ($email === '') {
        $email = trim((string)($admin['username'] ?? 'Unknown admin'));
    }

    return [
        'email' => $email !== '' ? $email : 'Unknown admin',
        'partner' => $partner !== null
            ? trim((string)($partner['name'] ?? '')) . ' · ' . profitAuditRoleLabel((string)($partner['role'] ?? ''))
            : 'Not a partner',
    ];
}

function profitAuditFormatValue(string $field, mixed $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    if (str_contains($field, 'percent')) {
        return number_format((float)$value, 2, '.', ',') . '%';
    }
    if (str_contains($field, 'amount') || str_contains($field, 'capital') || str_contains($field, 'fee')) {
        return '₱' . number_format((float)$value, 2, '.', ',');
    }
    if ($field === 'role') {
        return profitAuditRoleLabel((string)$value);
    }
    return (string)$value;
}

function profitAuditSummary(string $action, array $details, array $adminNames = [], array $partnerNames = []): string
{
    $old = is_array($details['old_values'] ?? null) ? $details['old_values'] : [];
    $new = is_array($details['new_values'] ?? null) ? $details['new_values'] : [];
    $changes = profitAuditDiffRows($old, $new);
    $period = (string)($details['period_month'] ?? '');

    if ($action === 'partners_updated') {
        if (!$old && $new) {
            return 'Set up ' . count($new) . ' partners (first-time setup)';
        }
        if ($changes) {
            $change = $changes[0];
            $field = $change['key'];
            $oldValue = $field === 'admin_id'
                ? profitAuditResolveId($change['old'] !== null ? (string)$change['old'] : null, $adminNames)
                : profitAuditFormatValue($field, $change['old']);
            $newValue = $field === 'admin_id'
                ? profitAuditResolveId($change['new'] !== null ? (string)$change['new'] : null, $adminNames)
                : profitAuditFormatValue($field, $change['new']);
            $fieldLabel = strtolower(profitAuditFieldLabel($field));
            $name = preg_replace('/ · .+$/', '', $change['field']);
            return 'Changed ' . $name . "'s " . $fieldLabel . ' ' . $oldValue . ' → ' . $newValue;
        }
        return 'Updated partner records';
    }
    if ($action === 'config_updated') {
        if ($changes) {
            $change = $changes[0];
            return 'Changed ' . profitAuditFieldLabel($change['key']) . ' '
                . profitAuditFormatValue($change['key'], $change['old']) . ' → '
                . profitAuditFormatValue($change['key'], $change['new']);
        }
        return 'Updated financial rates';
    }
    if ($action === 'period_closed') {
        return 'Closed period ' . ($period !== '' ? substr($period, 0, 7) : 'recorded');
    }
    if ($action === 'closed_period_override') {
        return 'Overrode closed period ' . ($period !== '' ? substr($period, 0, 7) : 'edit');
    }
    if ($action === 'expense_created' || $action === 'expense_updated' || $action === 'expense_deleted') {
        $verb = ['expense_created' => 'Added', 'expense_updated' => 'Updated', 'expense_deleted' => 'Deleted'][$action];
        $category = trim((string)($details['category'] ?? 'expense'));
        return $verb . ' ' . $category . ($period !== '' ? ' for ' . substr($period, 0, 7) : '');
    }
    if ($action === 'advertising_created') {
        $service = trim((string)($details['service'] ?? 'advertising'));
        return 'Added ' . $service . ' advertising' . ($period !== '' ? ' for ' . substr($period, 0, 7) : '');
    }
    if ($action === 'billing_created') {
        $service = trim((string)($details['service'] ?? 'billing'));
        $description = in_array($service, ['Basic', 'Pro', 'Enterprise'], true)
            ? $service . ' subscription (legacy)'
            : $service . ' advertising';
        return 'Added ' . $description . ($period !== '' ? ' for ' . substr($period, 0, 7) : '');
    }
    if ($action === 'distribution_proposed') {
        return 'Proposed distribution of ' . profitAuditFormatValue('amount', $details['amount'] ?? null);
    }
    if ($action === 'distribution_voted') {
        return 'Voted ' . (string)($details['vote'] ?? 'on') . ' distribution'
            . (isset($details['result']) ? ' (' . (string)$details['result'] . ')' : '');
    }
    if ($action === 'distribution_recorded') {
        return 'Recorded distribution of ' . profitAuditFormatValue('amount', $details['amount'] ?? null);
    }
    return $action;
}

function profitSessionCanView(string $sessionType): bool
{
    return $sessionType === 'admin';
}

function getProfitPartnerForAdmin(mysqli $conn, int $adminId, bool $forUpdate = false): ?array
{
    $stmt = $conn->prepare('SELECT partner_id, name, role, share_percent, capital_contribution FROM profit_partners WHERE user_id = ? AND demo_id IS NULL LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
    if (!$stmt) {
        throw new RuntimeException('Unable to load the partner role for this account.');
    }
    $stmt->bind_param('i', $adminId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load the partner role for this account.');
    }
    $partner = $stmt->get_result()->fetch_assoc();
    return $partner ?: null;
}

function getProfitPartnersForMode(mysqli $conn, string $mode): array
{
    if ($mode === 'demo') {
        $result = $conn->query("SELECT partner_id, name, share_percent, capital_contribution FROM profit_partners WHERE demo_id='feasibility-study-year1' ORDER BY partner_id");
    } elseif ($mode === 'real') {
        $result = $conn->query('SELECT partner_id, name, share_percent, capital_contribution FROM profit_partners WHERE demo_id IS NULL ORDER BY partner_id');
    } else {
        throw new InvalidArgumentException('Choose a valid profit data mode.');
    }
    if (!$result) {
        throw new RuntimeException('Unable to load partner allocations.');
    }
    return $result->fetch_all(MYSQLI_ASSOC);
}

function profitPartnerHasRole(?array $partner, string $role): bool
{
    if ($partner === null) {
        return false;
    }
    return $partner['role'] === $role || $partner['role'] === 'finance_managing';
}

function assertProfitConfigPermission(?array $partner): void
{
    if (!profitPartnerHasRole($partner, 'managing')) {
        throw new DomainException('Only the Managing Partner can change rates.');
    }
}

function assertProfitPartnerSavePermission(array $currentPartners, ?array $currentPartner, string $reason): bool
{
    if (!$currentPartners) {
        return true;
    }
    if (!profitPartnerHasRole($currentPartner, 'managing')) {
        throw new DomainException('Only the Managing Partner can change partner records.');
    }
    if (trim($reason) === '') {
        throw new DomainException('Enter a reason for changing partner records.');
    }
    return false;
}

function validateProfitPartnerRoleCoverage(array $partners): void
{
    $hasManaging = false;
    $hasFinance = false;
    foreach ($partners as $partner) {
        $hasManaging = $hasManaging || profitPartnerHasRole($partner, 'managing');
        $hasFinance = $hasFinance || profitPartnerHasRole($partner, 'finance');
    }
    if (!$hasManaging) {
        throw new DomainException('At least one Managing Partner role must remain assigned.');
    }
    if (!$hasFinance) {
        throw new DomainException('At least one Finance Partner role must remain assigned.');
    }
}

function profitAuditChangeDetails(array $oldValues, array $newValues, string $reason): array
{
    return [
        'old_values' => $oldValues,
        'new_values' => $newValues,
        'reason' => trim($reason),
    ];
}

function profitReportUsingSnapshot(?array $closedSnapshot, callable $buildDraft): array
{
    return $closedSnapshot ?? $buildDraft();
}

function assertProfitPeriodEditable(
    mysqli $conn,
    string $month,
    string $mode,
    bool $adminOverride,
    int $adminId,
    string $overrideReason = ''
): void {
    $stmt = $conn->prepare('SELECT period_id FROM profit_periods WHERE period_month = ? AND data_mode = ? AND status = \'closed\' LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Unable to check if the accounting period is closed.');
    }
    $stmt->bind_param('ss', $month, $mode);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to check if the accounting period is closed.');
    }
    $closedPeriod = $stmt->get_result()->fetch_assoc();
    if (!$closedPeriod) {
        return;
    }
    validateProfitPeriodEdit(true, $adminOverride, $overrideReason);
    logProfitAudit($conn, $adminId, 'closed_period_override', 'profit_period', (int)$closedPeriod['period_id'], [
        'period_month' => $month,
        'data_mode' => $mode,
        'reason' => trim($overrideReason),
    ]);
}

function getProfitMonthRevenue(mysqli $conn, string $month, string $mode, array $config): array
{
    $start = profitPeriodMonth(substr($month, 0, 7));
    $end = (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
    $sources = [
        'commission' => 0,
        'delivery' => 0,
        'advertising' => 0,
        'payment_processing' => 0,
        'demo' => 0,
        'subscription_legacy' => 0,
    ];

    if ($mode === 'demo') {
        $stmt = $conn->prepare('SELECT source, COALESCE(SUM(amount), 0) AS total FROM profit_revenue_entries WHERE period_month >= ? AND period_month < ? AND demo_id = ? GROUP BY source');
        if (!$stmt) {
            throw new RuntimeException('Unable to load demo revenue entries.');
        }
        $demoId = 'feasibility-study-year1';
        $stmt->bind_param('sss', $start, $end, $demoId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Unable to load demo revenue entries.');
        }
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $sourceKey = profitDemoRevenueSourceKey((string)$row['source']);
            if ($sourceKey !== null) {
                $sources[$sourceKey] += profitMoneyToCents((string)$row['total']);
            }
        }
        return $sources;
    }

    $orderBase = "
        FROM customer_orders co
        INNER JOIN product p ON p.product_id = CAST(co.product_id AS UNSIGNED)
        LEFT JOIN product_category pc ON pc.category_id = p.category_id
        INNER JOIN partner_stores ps
            ON ps.merchant_id = COALESCE(NULLIF(co.store_id, 0), NULLIF(co.merchant_id, 0), p.merchant_id)
        WHERE co.status = 'Completed'
            AND COALESCE(co.delivered_at, co.updated_at, co.created_at) >= ?
            AND COALESCE(co.delivered_at, co.updated_at, co.created_at) < ?
    ";
    $commissionStmt = $conn->prepare("
        SELECT COALESCE(NULLIF(co.batch_id, ''), CONCAT('order-', co.id)) AS order_key,
               COALESCE(pc.category_name, '') AS category_name,
               SUM(co.price * co.quantity) AS subtotal
        $orderBase
        GROUP BY order_key, category_name
        ORDER BY order_key, category_name
    ");
    if (!$commissionStmt) {
        throw new RuntimeException('Unable to prepare completed-order commission report.');
    }
    $commissionStmt->bind_param('ss', $start, $end);
    if (!$commissionStmt->execute()) {
        throw new RuntimeException('Unable to load completed-order commissions.');
    }
    $chargedOrderFees = [];
    $commissionResult = $commissionStmt->get_result();
    while ($order = $commissionResult->fetch_assoc()) {
        $orderKey = (string)$order['order_key'];
        $sources['commission'] += calculateRevenueCommissionCents(
            profitMoneyToCents((string)$order['subtotal']),
            (string)$order['category_name'],
            $config
        );
        if (!isset($chargedOrderFees[$orderKey])) {
            $sources['payment_processing'] += calculatePaymentProcessingFeesCents(
                1,
                (string)($config['fixed_order_fee'] ?? '0.00')
            );
        }
        $chargedOrderFees[$orderKey] = true;
    }

    $deliveryStmt = $conn->prepare("
        SELECT COALESCE(SUM(order_delivery.delivery_fee), 0) AS total_delivery
        FROM (
            SELECT COALESCE(NULLIF(co.batch_id, ''), CONCAT('order-', co.id)) AS order_key,
                   MAX(co.delivery_fee) AS delivery_fee
            $orderBase
            GROUP BY order_key
        ) AS order_delivery
    ");
    if (!$deliveryStmt) {
        throw new RuntimeException('Unable to prepare completed-order delivery revenue report.');
    }
    $deliveryStmt->bind_param('ss', $start, $end);
    if (!$deliveryStmt->execute()) {
        throw new RuntimeException('Unable to load completed-order delivery fees.');
    }
    $sources['delivery'] = profitMoneyToCents((string)$deliveryStmt->get_result()->fetch_assoc()['total_delivery']);

    $advertisingStmt = $conn->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM profit_advertisements WHERE service_date >= ? AND service_date < ? AND demo_id IS NULL');
    if (!$advertisingStmt) {
        throw new RuntimeException('Unable to prepare advertising revenue report.');
    }
    $advertisingStmt->bind_param('ss', $start, $end);
    if (!$advertisingStmt->execute()) {
        throw new RuntimeException('Unable to load advertising revenue.');
    }
    $sources['advertising'] = profitMoneyToCents((string)$advertisingStmt->get_result()->fetch_assoc()['total']);
    return $sources;
}

function getProfitMonthExpenses(mysqli $conn, string $month, string $mode): array
{
    $start = profitPeriodMonth(substr($month, 0, 7));
    $end = (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
    if ($mode === 'demo') {
        $stmt = $conn->prepare('SELECT expense_id, period_month, category, amount, description FROM profit_expenses WHERE period_month >= ? AND period_month < ? AND demo_id = ? ORDER BY category, expense_id');
        $demoId = 'feasibility-study-year1';
        if (!$stmt) {
            throw new RuntimeException('Unable to load demo operating expenses.');
        }
        $stmt->bind_param('sss', $start, $end, $demoId);
    } else {
        $stmt = $conn->prepare('SELECT expense_id, period_month, category, amount, description FROM profit_expenses WHERE period_month >= ? AND period_month < ? AND demo_id IS NULL ORDER BY category, expense_id');
        if (!$stmt) {
            throw new RuntimeException('Unable to load operating expenses.');
        }
        $stmt->bind_param('ss', $start, $end);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load operating expenses.');
    }
    $expenses = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $expenses[] = [
            'expense_id' => (int)$row['expense_id'],
            'period_month' => (string)$row['period_month'],
            'category' => (string)$row['category'],
            'amount_cents' => profitMoneyToCents((string)$row['amount']),
            'description' => (string)($row['description'] ?? ''),
        ];
    }
    return $expenses;
}

function buildProfitMonthReport(mysqli $conn, string $month, string $mode, array $config): array
{
    $month = profitPeriodMonth(substr($month, 0, 7));
    $revenueSources = getProfitMonthRevenue($conn, $month, $mode, $config);
    $expenses = getProfitMonthExpenses($conn, $month, $mode);
    $expenseTotal = array_sum(array_column($expenses, 'amount_cents'));
    $revenueTotal = array_sum($revenueSources);
    $statement = calculatePartnerIncomeStatement(
        $revenueTotal,
        $expenseTotal,
        $config['cost_of_services_percent'],
        $config['income_tax_percent']
    );
    return [
        'period_month' => $month,
        'data_mode' => $mode,
        'revenue_sources' => $revenueSources,
        'expenses' => $expenses,
        'statement' => $statement,
    ];
}

function saveClosedProfitMonth(mysqli $conn, array $report, int $adminId): int
{
    $month = $report['period_month'];
    $mode = $report['data_mode'];
    $sources = $report['revenue_sources'];
    $priorSnapshot = loadClosedProfitMonth($conn, $month, $mode);
    $sources['subscription_legacy'] = (int)($priorSnapshot['revenue_sources']['subscription_legacy'] ?? 0);
    $config = loadPartnerProfitConfig($conn);
    $statement = $report['statement'];
    if ($sources['subscription_legacy'] !== 0) {
        $statement = calculatePartnerIncomeStatement(
            profitRevenueSourceTotal($sources),
            array_sum(array_column($report['expenses'], 'amount_cents')),
            $config['cost_of_services_percent'],
            $config['income_tax_percent']
        );
    }
    $partners = getProfitPartnersForMode($conn, $mode);
    if (count($partners) !== 4) {
        throw new DomainException('Configure the four partners and their 100% combined shares before closing a period.');
    }
    $partnerAllocations = allocatePartnerShares($statement['net_income_cents'], $partners);
    $sourceValues = [
        profitCentsToDecimal($sources['commission']),
        profitCentsToDecimal($sources['delivery']),
        profitCentsToDecimal($sources['subscription_legacy']),
        profitCentsToDecimal($sources['payment_processing']),
        profitCentsToDecimal($sources['advertising']),
        profitCentsToDecimal($sources['demo']),
        profitCentsToDecimal($statement['revenue_cents']),
        profitCentsToDecimal($statement['cost_of_services_cents']),
        profitCentsToDecimal($statement['gross_profit_cents']),
        profitCentsToDecimal($statement['operating_expenses_cents']),
        profitCentsToDecimal($statement['income_before_tax_cents']),
        profitCentsToDecimal($statement['income_tax_cents']),
        profitCentsToDecimal($statement['net_income_cents']),
    ];
    $stmt = $conn->prepare("
        INSERT INTO profit_periods
            (period_month, data_mode, revenue_commission, revenue_delivery, revenue_subscription, revenue_payment_processing,
             revenue_advertising, revenue_demo, revenue, cost_of_services, gross_profit, operating_expenses, income_before_tax, income_tax,
             net_income, cost_rate_percent, tax_rate_percent, expense_breakdown_json, partner_allocation_json, demo_id, status, closed_by, closed_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'closed', ?, NOW())
        ON DUPLICATE KEY UPDATE
            revenue_commission = VALUES(revenue_commission),
            revenue_delivery = VALUES(revenue_delivery),
            revenue_subscription = VALUES(revenue_subscription),
            revenue_payment_processing = VALUES(revenue_payment_processing),
            revenue_advertising = VALUES(revenue_advertising),
            revenue_demo = VALUES(revenue_demo),
            revenue = VALUES(revenue),
            cost_of_services = VALUES(cost_of_services),
            gross_profit = VALUES(gross_profit),
            operating_expenses = VALUES(operating_expenses),
            income_before_tax = VALUES(income_before_tax),
            income_tax = VALUES(income_tax),
            net_income = VALUES(net_income),
            cost_rate_percent = VALUES(cost_rate_percent),
            tax_rate_percent = VALUES(tax_rate_percent),
            expense_breakdown_json = VALUES(expense_breakdown_json),
            partner_allocation_json = VALUES(partner_allocation_json),
            demo_id = VALUES(demo_id),
            status = 'closed',
            closed_by = VALUES(closed_by),
            closed_at = NOW()
    ");
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare period close.');
    }
    $costRate = (string)$config['cost_of_services_percent'];
    $taxRate = (string)$config['income_tax_percent'];
    $demoId = $mode === 'demo' ? 'feasibility-study-year1' : null;
    $expenseBreakdown = json_encode($report['expenses'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $partnerAllocationSnapshot = json_encode($partnerAllocations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($expenseBreakdown === false || $partnerAllocationSnapshot === false) {
        throw new RuntimeException('Unable to snapshot closed-period details.');
    }
    $stmt->bind_param(
        str_repeat('s', 20) . 'i',
        $month,
        $mode,
        $sourceValues[0],
        $sourceValues[1],
        $sourceValues[2],
        $sourceValues[3],
        $sourceValues[4],
        $sourceValues[5],
        $sourceValues[6],
        $sourceValues[7],
        $sourceValues[8],
        $sourceValues[9],
        $sourceValues[10],
        $sourceValues[11],
        $sourceValues[12],
        $costRate,
        $taxRate,
        $expenseBreakdown,
        $partnerAllocationSnapshot,
        $demoId,
        $adminId
    );
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to close the selected period.');
    }
    return (int)$stmt->insert_id;
}

function loadClosedProfitMonth(mysqli $conn, string $month, string $mode): ?array
{
    $stmt = $conn->prepare("SELECT * FROM profit_periods WHERE period_month = ? AND data_mode = ? AND status = 'closed' LIMIT 1");
    if (!$stmt) {
        throw new RuntimeException('Unable to load the closed accounting period.');
    }
    $stmt->bind_param('ss', $month, $mode);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load the closed accounting period.');
    }
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return null;
    }
    $sources = profitClosedRevenueSources($row);
    $statement = [];
    foreach ([
        'revenue' => 'revenue',
        'cost_of_services' => 'cost_of_services',
        'gross_profit' => 'gross_profit',
        'operating_expenses' => 'operating_expenses',
        'income_before_tax' => 'income_before_tax',
        'income_tax' => 'income_tax',
        'net_income' => 'net_income',
    ] as $key => $column) {
        $statement[$key . '_cents'] = profitMoneyToCents((string)$row[$column]);
    }
    $partnerAllocations = json_decode((string)($row['partner_allocation_json'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($partnerAllocations)) {
        throw new RuntimeException('The closed period has invalid partner-allocation data.');
    }
    return [
        'period_month' => $month,
        'data_mode' => $mode,
        'status' => 'closed',
        'revenue_sources' => $sources,
        'expenses' => json_decode((string)($row['expense_breakdown_json'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR),
        'partner_allocations' => array_map('intval', $partnerAllocations),
        'statement' => $statement,
        'closed_at' => $row['closed_at'],
    ];
}
