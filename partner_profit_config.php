<?php

function partnerProfitConfigDefaults(): array
{
    return [
        'commission_bulk_percent' => '3.75',
        'commission_retail_percent' => '6.50',
        'commission_vet_percent' => '6.00',
        'commission_tools_percent' => '5.00',
        'commission_other_percent' => '0.00',
        'fixed_order_fee' => '10.00',
        'cost_of_services_percent' => '20.00',
        'income_tax_percent' => '20.00',
        'payout_percent' => '0.00',
        'ad_sponsored_post' => '250.00',
        'ad_tiktok_agrishort' => '500.00',
        'ad_featured_banner' => '1500.00',
        'ad_category_top_billing' => '800.00',
        'ad_push_broadcast' => '350.00',
    ];
}

function partnerProfitValueToCents(string $value): int
{
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
}

function loadPartnerProfitConfig(mysqli $conn, bool $forUpdate = false): array
{
    $result = $conn->query('SELECT * FROM partner_profit_config WHERE config_id = 1 LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
    if (!$result) {
        throw new RuntimeException('Unable to load partner profit configuration.');
    }
    $row = $result->fetch_assoc();
    if (!$row) {
        throw new RuntimeException('Partner profit configuration is missing. Apply the profit and equity migration.');
    }

    $config = [];
    foreach (partnerProfitConfigDefaults() as $key => $default) {
        $config[$key] = (string)($row[$key] ?? $default);
    }
    return $config;
}

function validatePartnerProfitConfig(array $values): ?string
{
    $defaults = partnerProfitConfigDefaults();
    foreach ($defaults as $key => $_default) {
        if (!isset($values[$key]) || !is_string($values[$key]) && !is_numeric($values[$key])) {
            return 'Complete all profit configuration values.';
        }
        $value = trim((string)$values[$key]);
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $value)) {
            return 'Configuration values must be non-negative numbers with up to two decimals.';
        }
        if (str_ends_with($key, '_percent') && partnerProfitValueToCents($value) > 10000) {
            return 'Percentages must not exceed 100.';
        }
    }
    return null;
}

function normalizePartnerProfitConfigValues(array $values): array
{
    $error = validatePartnerProfitConfig($values);
    if ($error !== null) {
        throw new InvalidArgumentException($error);
    }
    $columns = array_keys(partnerProfitConfigDefaults());
    return array_combine($columns, array_map(static function (string $column) use ($values): string {
        $parts = array_pad(explode('.', trim((string)$values[$column]), 2), 2, '');
        return $parts[0] . '.' . str_pad($parts[1], 2, '0');
    }, $columns));
}

function savePartnerProfitConfig(mysqli $conn, array $values, int $adminId): array
{
    $normalized = normalizePartnerProfitConfigValues($values);
    $columns = array_keys($normalized);
    $assignments = implode(', ', array_map(static fn($column) => "$column = ?", $columns));
    $sql = "UPDATE partner_profit_config SET $assignments, updated_by = ? WHERE config_id = 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare partner profit configuration update.');
    }
    $types = str_repeat('s', count($columns)) . 'i';
    $params = array_values($normalized);
    $params[] = $adminId;
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to save partner profit configuration.');
    }
    return $normalized;
}
