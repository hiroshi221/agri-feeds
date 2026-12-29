<?php

require_once __DIR__ . '/../partner_profit_equity_service.php';

function expectProfit(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
    }
}

function expectProfitException(callable $callback, string $message, array &$failures): void
{
    try {
        $callback();
        $failures[] = $message;
    } catch (DomainException|InvalidArgumentException $exception) {
    }
}

$failures = [];
$yearOne = calculatePartnerIncomeStatement(
    profitMoneyToCents('3186000.00'),
    profitMoneyToCents('1497118.33'),
    '20.00',
    '20.00'
);
expectProfit($yearOne['gross_profit_cents'] === 254880000, 'Year 1 gross profit is ₱2,548,800.00', $failures);
expectProfit($yearOne['income_before_tax_cents'] === 105168167, 'Year 1 income before tax is ₱1,051,681.67', $failures);
expectProfit($yearOne['income_tax_cents'] === 21033633, 'Year 1 income tax is ₱210,336.33', $failures);
expectProfit($yearOne['net_income_cents'] === 84134534, 'Year 1 net income rounds to ₱841,345.34', $failures);

$partners = [
    ['partner_id' => 1, 'share_percent' => '25.00'],
    ['partner_id' => 2, 'share_percent' => '25.00'],
    ['partner_id' => 3, 'share_percent' => '25.00'],
    ['partner_id' => 4, 'share_percent' => '25.00'],
];
$shares = allocatePartnerShares($yearOne['net_income_cents'], $partners);
expectProfit($shares === [1 => 21033634, 2 => 21033634, 3 => 21033633, 4 => 21033633], 'Largest-remainder allocation yields partner profits of ₱210,336.34 / ₱210,336.33', $failures);
expectProfit(array_sum($shares) === $yearOne['net_income_cents'], 'Partner shares sum exactly to net income', $failures);
$equities = [];
foreach ($partners as $partner) {
    $equities[$partner['partner_id']] = profitMoneyToCents('750000.00') + $shares[$partner['partner_id']];
}
expectProfit($equities === [1 => 96033634, 2 => 96033634, 3 => 96033633, 4 => 96033633], 'Year 1 partner equity includes capital and allocated profit', $failures);

expectProfit(
    calculateRevenueCommissionCents(100000, 'Commercial Feeds (Bulk)', [
        'commission_bulk_percent' => '3.75',
        'fixed_order_fee' => '10.00',
    ]) === 3750,
    'Bulk commission uses the product subtotal without combining payment fees',
    $failures
);
expectProfit(
    calculateRevenueCommissionCents(10000, 'Other Agricultural Products', [
        'commission_other_percent' => '2.00',
        'fixed_order_fee' => '0.00',
    ]) === 200,
    'Other agricultural product commission is configurable',
    $failures
);
expectProfit(
    calculatePaymentProcessingFeesCents(3, '10.00') === 3000,
    'Payment processing revenue applies the configured fixed fee once per completed order',
    $failures
);
expectProfit(
    profitDemoRevenueSourceKey('feed_sales_commission') === 'commission'
        && profitDemoRevenueSourceKey('delivery_fees') === 'delivery'
        && profitDemoRevenueSourceKey('advertising_services') === 'advertising'
        && profitDemoRevenueSourceKey('payment_processing_fees') === 'payment_processing'
        && profitDemoRevenueSourceKey('demo_revenue') === 'demo',
    'Demo stream source values map directly to report streams when supplied',
    $failures
);
expectProfit(
    !array_intersect(['subscription_basic', 'subscription_pro', 'subscription_enterprise'], array_keys(partnerProfitConfigDefaults())),
    'Subscription pricing fields are not part of active profit configuration',
    $failures
);
expectProfit(
    profitAuditFieldLabel('subscription_pro') === 'Pro subscription (legacy config)',
    'Old subscription configuration audit fields remain identifiable as legacy',
    $failures
);
expectProfit(
    profitRevenueSourceTotal([
        'commission' => 10000,
        'delivery' => 2000,
        'advertising' => 3000,
        'payment_processing' => 4000,
    ]) === 19000,
    'Revenue total equals the sum of the four revenue streams',
    $failures
);
$realRevenueLines = profitRevenueDisplayLines([
    'commission' => 10000,
    'delivery' => 2000,
    'advertising' => 3000,
    'payment_processing' => 4000,
    'subscription_legacy' => 0,
    'demo' => 0,
], 'real');
expectProfit(
    array_column($realRevenueLines, 'label') === array_values(profitRevenueStreamLabels())
        && !str_contains(json_encode($realRevenueLines), 'subscription'),
    'Real report and statement CSV lines contain only the four streams',
    $failures
);
$demoRevenueLines = profitRevenueDisplayLines([
    'commission' => 0,
    'delivery' => 0,
    'advertising' => 0,
    'payment_processing' => 0,
    'subscription_legacy' => 0,
    'demo' => 318600000,
], 'demo');
expectProfit(
    end($demoRevenueLines) === [
        'label' => 'Study forecast total (not split by stream)',
        'amount_cents' => 318600000,
    ],
    'Demo mode keeps the aggregate study forecast separate from the four streams',
    $failures
);
$legacySnapshotSources = profitClosedRevenueSources([
    'revenue_commission' => '100.00',
    'revenue_delivery' => '20.00',
    'revenue_advertising' => '30.00',
    'revenue_payment_processing' => '10.00',
    'revenue_demo' => '0.00',
    'revenue_subscription' => '50.00',
]);
$legacySnapshotLines = profitRevenueDisplayLines($legacySnapshotSources, 'real');
expectProfit(
    end($legacySnapshotLines) === ['label' => 'Subscriptions (legacy)', 'amount_cents' => 5000]
        && profitRevenueSourceTotal($legacySnapshotSources) === 21000,
    'Closed snapshots retain and total legacy subscription revenue under its legacy label',
    $failures
);
expectProfit(profitRoundRatioHalfUp(1, 5000, 10000) === 1, 'Half-up rounding retains a half-centavo result', $failures);
expectProfit(profitRoundRatioHalfUp(99999999999999, 2000, 10000) === 20000000000000, 'Large money ratios avoid integer multiplication overflow', $failures);

expectProfitException(static function (): void {
    allocatePartnerShares(100, [
        ['partner_id' => 1, 'share_percent' => '25.00'],
        ['partner_id' => 2, 'share_percent' => '25.00'],
        ['partner_id' => 3, 'share_percent' => '25.00'],
        ['partner_id' => 4, 'share_percent' => '24.99'],
    ]);
}, 'Shares not totaling 100% are rejected', $failures);
expectProfitException(static function (): void {
    validateProfitDistributionAmount(10001, 100000, '10.00', 50000);
}, 'Distribution proposals above payout percentage are rejected', $failures);
expectProfitException(static function (): void {
    validateProfitDistributionAmount(50001, 100000, '100.00', 50000);
}, 'Withdrawals above available retained earnings are rejected', $failures);
validateProfitDistributionAmount(10000, 100000, '10.00', 10000);

validateProfitPeriodEdit(false, false, '');
expectProfitException(static function (): void {
    validateProfitPeriodEdit(true, false, '');
}, 'Closed periods cannot be edited without override', $failures);
expectProfitException(static function (): void {
    validateProfitPeriodEdit(true, true, '');
}, 'Closed period override requires an audit reason', $failures);
validateProfitPeriodEdit(true, true, 'Correcting a verified entry');

expectProfit(profitSessionCanView('admin'), 'Admin accounts can access the module', $failures);
expectProfit(!profitSessionCanView('customer'), 'Customer accounts are denied module access', $failures);
expectProfit(!profitSessionCanView('driver'), 'Driver accounts are denied module access', $failures);
expectProfit(!profitSessionCanView('merchant'), 'Merchant accounts are denied module access', $failures);
expectProfit(profitPartnerHasRole(['role' => 'finance'], 'finance'), 'Finance partners may perform finance actions', $failures);
expectProfit(!profitPartnerHasRole(['role' => 'partner'], 'finance'), 'Ordinary partners cannot edit finance entries', $failures);
expectProfit(!profitPartnerHasRole(['role' => 'finance'], 'managing'), 'Finance partners cannot perform managing-partner actions', $failures);
expectProfitException(static function (): void {
    assertProfitConfigPermission(null);
}, 'A non-partner admin cannot save financial rates', $failures);
expectProfitException(static function (): void {
    assertProfitConfigPermission(['role' => 'finance']);
}, 'A Finance-only partner cannot save financial rates', $failures);
assertProfitConfigPermission(['role' => 'managing']);
assertProfitConfigPermission(['role' => 'finance_managing']);

$bootstrapAllowed = assertProfitPartnerSavePermission([], null, '');
expectProfit($bootstrapAllowed, 'An admin may save the initial four-partner setup', $failures);
expectProfitException(static function (): void {
    assertProfitPartnerSavePermission(
        [['role' => 'managing'], ['role' => 'finance']],
        ['role' => 'finance'],
        'Update partner records'
    );
}, 'A non-managing admin cannot change partners after bootstrap', $failures);
expectProfit(
    !assertProfitPartnerSavePermission(
        [['role' => 'managing'], ['role' => 'finance']],
        ['role' => 'managing'],
        'Correct partner capital'
    ),
    'The Managing Partner may change partners with a reason',
    $failures
);
expectProfitException(static function (): void {
    assertProfitPartnerSavePermission(
        [['role' => 'managing']],
        ['role' => 'managing'],
        ''
    );
}, 'Partner changes after bootstrap require a reason', $failures);
expectProfitException(static function (): void {
    validateProfitPartnerRoleCoverage([
        ['role' => 'partner'],
        ['role' => 'finance'],
    ]);
}, 'Removing the last Managing Partner role is rejected', $failures);
expectProfitException(static function (): void {
    validateProfitPartnerRoleCoverage([
        ['role' => 'managing'],
        ['role' => 'partner'],
    ]);
}, 'Removing the last Finance Partner role is rejected', $failures);

$auditDetails = profitAuditChangeDetails(
    ['commission_bulk_percent' => '3.75'],
    ['commission_bulk_percent' => '4.00'],
    'Annual rate update'
);
expectProfit(
    $auditDetails['old_values']['commission_bulk_percent'] === '3.75'
        && $auditDetails['new_values']['commission_bulk_percent'] === '4.00'
        && $auditDetails['reason'] === 'Annual rate update',
    'Audit change details include old values, new values, and reason',
    $failures
);

$initialPartners = [
    ['partner_id' => 1, 'name' => 'Jason', 'admin_id' => 11, 'share_percent' => '25.00', 'capital_contribution' => '1000.00', 'role' => 'managing'],
    ['partner_id' => 2, 'name' => 'Alex', 'admin_id' => 12, 'share_percent' => '25.00', 'capital_contribution' => '1000.00', 'role' => 'finance'],
    ['partner_id' => 3, 'name' => 'Sam', 'admin_id' => 13, 'share_percent' => '25.00', 'capital_contribution' => '1000.00', 'role' => 'partner'],
    ['partner_id' => 4, 'name' => 'Lee', 'admin_id' => 14, 'share_percent' => '25.00', 'capital_contribution' => '1000.00', 'role' => 'partner'],
];
expectProfit(
    profitAuditSummary('partners_updated', ['old_values' => [], 'new_values' => $initialPartners])
        === 'Set up 4 partners (first-time setup)',
    'Partner audit summary describes first-time setup',
    $failures
);
expectProfit(
    profitAuditSummary('partners_updated', [
        'old_values' => [['partner_id' => 1, 'name' => 'Jason', 'share_percent' => '25.00']],
        'new_values' => [['partner_id' => 1, 'name' => 'Jason', 'share_percent' => '20.00']],
    ]) === "Changed Jason's share 25.00% → 20.00%",
    'Partner audit summary describes a share change',
    $failures
);
expectProfit(
    profitAuditSummary('config_updated', [
        'old_values' => ['income_tax_percent' => '20.00'],
        'new_values' => ['income_tax_percent' => '22.00'],
    ]) === 'Changed Income tax 20.00% → 22.00%',
    'Configuration audit summary describes a rate change',
    $failures
);
expectProfit(
    profitAuditSummary('future_action', []) === 'future_action',
    'Unknown audit actions fall back to their action name',
    $failures
);
expectProfit(
    profitAuditRoleLabel('partner') === 'Partner'
        && profitAuditRoleLabel('finance') === 'Finance Partner'
        && profitAuditRoleLabel('managing') === 'Managing Partner'
        && profitAuditRoleLabel('finance_managing') === 'Finance + Managing Partner'
        && profitAuditRoleLabel('future_role') === 'future_role',
    'Audit role codes map to readable labels and unknown roles fall back unchanged',
    $failures
);
expectProfit(
    profitAuditActionLabel('partners_updated') === 'Partners updated'
        && profitAuditActionLabel('config_updated') === 'Rates updated'
        && profitAuditActionLabel('advertising_created') === 'Advertising entry added'
        && profitAuditActionLabel('future_action') === 'future_action',
    'Audit action codes map to readable labels and unknown actions fall back unchanged',
    $failures
);
expectProfit(
    profitAuditSummary('advertising_created', ['service' => 'Sponsored Post', 'period_month' => '2026-03-01'])
        === 'Added Sponsored Post advertising for 2026-03'
        && profitAuditSummary('billing_created', ['service' => 'Pro'])
            === 'Added Pro subscription (legacy)',
    'New advertising audit summaries omit subscriptions while old subscription entries remain readable',
    $failures
);
$unmappedAdminDisplay = profitAuditAdminDisplay(
    ['username' => 'Taylor', 'email' => 'taylor@example.com'],
    null
);
expectProfit(
    $unmappedAdminDisplay['email'] === 'taylor@example.com'
        && $unmappedAdminDisplay['partner'] === 'Not a partner',
    'Unmapped audit admins show their email and Not a partner',
    $failures
);
expectProfit(
    profitAuditResolveId(98, [1 => 'Jason']) === 'Unknown (id 98)',
    'Missing audit IDs have a readable unknown label',
    $failures
);
expectProfit(
    profitAuditResolveId(11, [11 => 'Jason (jason@example.com)']) === 'Jason (jason@example.com)',
    'Known audit IDs resolve to names',
    $failures
);
$safeAuditDetails = profitAuditSafeDetails([
    'admin_id' => 98,
    'partner_id' => 72,
    'access_token' => 'do-not-display',
    'nested' => ['password_hash' => 'do-not-display-either'],
], [], []);
expectProfit(
    $safeAuditDetails['admin_id'] === 'Unknown (id 98)'
        && $safeAuditDetails['partner_id'] === 'Unknown (id 72)'
        && !isset($safeAuditDetails['access_token'])
        && !isset($safeAuditDetails['nested']['password_hash']),
    'Audit details map missing IDs and omit credential fields',
    $failures
);
$auditDiff = profitAuditDiffRows(
    ['share_percent' => '25.00', 'role' => 'partner'],
    ['share_percent' => '20.00', 'role' => 'partner']
);
expectProfit(
    count($auditDiff) === 1
        && $auditDiff[0]['field'] === 'Share'
        && $auditDiff[0]['old'] === '25.00'
        && $auditDiff[0]['new'] === '20.00',
    'Audit diff contains only changed fields',
    $failures
);

$closedSnapshot = [
    'status' => 'closed',
    'statement' => ['cost_of_services_cents' => 2000, 'net_income_cents' => 8000],
    'revenue_sources' => ['commission' => 10000],
];
$draftBuilt = false;
$selectedPeriod = profitReportUsingSnapshot($closedSnapshot, static function () use (&$draftBuilt): array {
    $draftBuilt = true;
    return ['status' => 'draft', 'statement' => ['cost_of_services_cents' => 4000, 'net_income_cents' => 6000]];
});
expectProfit(
    $selectedPeriod === $closedSnapshot && !$draftBuilt,
    'Closed-period reports retain their stored snapshot after configuration changes',
    $failures
);

if ($failures) {
    fwrite(STDERR, 'Failed: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}

echo 'Partner profit and equity checks passed.' . PHP_EOL;
