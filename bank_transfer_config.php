<?php

function bankTransferConfig(?mysqli $conn = null): array
{
    $values = [
        'bank_name' => trim((string)(getenv('AGRIFEEDS_BANK_NAME') ?: '')),
        'account_name' => trim((string)(getenv('AGRIFEEDS_BANK_ACCOUNT_NAME') ?: '')),
        'account_number' => trim((string)(getenv('AGRIFEEDS_BANK_ACCOUNT_NUMBER') ?: '')),
        'qr_image' => trim((string)(getenv('AGRIFEEDS_BANK_QR_IMAGE') ?: '')),
    ];
    $deadlineInput = getenv('AGRIFEEDS_BANK_TRANSFER_DEADLINE_HOURS');

    if ($conn !== null) {
        $settingFields = [
            'bank_name' => 'bank_transfer_bank_name',
            'account_name' => 'bank_transfer_account_name',
            'account_number' => 'bank_transfer_account_number',
            'qr_image' => 'bank_transfer_qr_image',
            'deadline_hours' => 'bank_transfer_deadline_hours',
        ];
        $stmt = $conn->query("SELECT meta_field, meta_value FROM system_info WHERE meta_field IN ('bank_transfer_bank_name', 'bank_transfer_account_name', 'bank_transfer_account_number', 'bank_transfer_qr_image', 'bank_transfer_deadline_hours')");
        if (!$stmt) {
            throw new RuntimeException('Unable to load bank transfer settings.');
        }
        while ($row = $stmt->fetch_assoc()) {
            $configKey = array_search($row['meta_field'], $settingFields, true);
            if ($configKey === 'deadline_hours') {
                $deadlineInput = (string)$row['meta_value'];
            } elseif ($configKey !== false) {
                $values[$configKey] = trim((string)$row['meta_value']);
            }
        }
        $stmt->free();
    }

    $deadlineHours = $deadlineInput === false || $deadlineInput === ''
        ? 24
        : filter_var($deadlineInput, FILTER_VALIDATE_INT);
    if ($deadlineHours === false || $deadlineHours < 1 || $deadlineHours > 168) {
        error_log('Invalid bank transfer payment deadline; using 24 hours.');
        $deadlineHours = 24;
    }

    return [
        'bank_name' => $values['bank_name'],
        'account_name' => $values['account_name'],
        'account_number' => $values['account_number'],
        'qr_image' => $values['qr_image'],
        'deadline_hours' => $deadlineHours,
    ];
}
