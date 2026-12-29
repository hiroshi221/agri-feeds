<?php

require_once __DIR__ . '/../bank_transfer_payment_helper.php';

$now = new DateTimeImmutable('2026-11-04 10:00:00');
$originalDeadlineHours = getenv('AGRIFEEDS_BANK_TRANSFER_DEADLINE_HOURS');
putenv('AGRIFEEDS_BANK_TRANSFER_DEADLINE_HOURS');
$defaultDeadlineHours = bankTransferConfig()['deadline_hours'];
if ($originalDeadlineHours !== false) {
    putenv('AGRIFEEDS_BANK_TRANSFER_DEADLINE_HOURS=' . $originalDeadlineHours);
}
$checks = [
    'valid bank reference accepted' => validateBankTransferReference('TXN-20261104-123') === null,
    'reference is trimmed before validation' => validateBankTransferReference('  ABCDE123  ') === null,
    '120-character reference accepted' => validateBankTransferReference('A' . str_repeat('B', 119)) === null,
    'reference over 120 characters rejected' => validateBankTransferReference('A' . str_repeat('B', 120)) !== null,
    'short reference rejected' => validateBankTransferReference('AB12') !== null,
    'invalid reference characters rejected' => validateBankTransferReference('ABC 12345') !== null,
    'duplicate reference rejected case-insensitively' => !bankTransferReferenceIsUnique('Txn-12345', ['txn-12345']),
    'new reference is unique' => bankTransferReferenceIsUnique('Txn-12346', ['txn-12345']),
    'JPG proof accepted' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'name' => 'proof.jpg'],
        'image/jpeg'
    ) === null,
    'PNG proof accepted' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'name' => 'proof.png'],
        'image/png'
    ) === null,
    'PDF proof accepted' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'name' => 'proof.pdf'],
        'application/pdf'
    ) === null,
    'unsupported proof type rejected' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'name' => 'proof.gif'],
        'image/gif'
    ) !== null,
    'proof MIME and extension mismatch rejected' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'name' => 'proof.jpg'],
        'application/pdf'
    ) !== null,
    'proof over 5 MB rejected' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => BANK_TRANSFER_MAX_PROOF_BYTES + 1, 'name' => 'proof.pdf'],
        'application/pdf'
    ) !== null,
    'proof at 5 MB accepted' => validateBankTransferProof(
        ['error' => UPLOAD_ERR_OK, 'size' => BANK_TRANSFER_MAX_PROOF_BYTES, 'name' => 'proof.pdf'],
        'application/pdf'
    ) === null,
    'proof upload remains optional' => validateBankTransferProof(null) === null,
    'deadline expiry detected' => bankTransferDeadlineHasPassed('2026-11-04 09:59:59', $now),
    'deadline expires at the exact deadline time' => bankTransferDeadlineHasPassed('2026-11-04 10:00:00', $now),
    'deadline is not expired before expiry time' => !bankTransferDeadlineHasPassed('2026-11-04 10:00:01', $now),
    'bank deadline defaults to 24 hours' => $defaultDeadlineHours === 24,
    'supported payment methods are unchanged' => supportedCheckoutPaymentModes() === ['GCash', 'Bank Transfer', 'Cash on Delivery (COD)'],
    'GCash remains manual verification' => isManualVerificationPayment('GCash'),
    'COD remains non-manual verification' => !isManualVerificationPayment(CHECKOUT_COD_MODE),
    'GCash full-payment validation is unchanged' => validateCheckoutPayment('GCash', 100.00, ['total' => 100.00]) === null,
    'GCash incorrect amount validation is unchanged' => validateCheckoutPayment('GCash', 99.00, ['total' => 100.00]) === 'The amount must match the full order total for this payment method.',
    'COD zero-upfront validation is unchanged' => validateCheckoutPayment(CHECKOUT_COD_MODE, 0.00, ['total' => 100.00]) === null,
    'COD upfront payment validation is unchanged' => validateCheckoutPayment(CHECKOUT_COD_MODE, 1.00, ['total' => 100.00]) === 'Cash on Delivery does not require a payment amount in advance.',
];

$failed = [];
foreach ($checks as $name => $passed) {
    if (!$passed) {
        $failed[] = $name;
    }
}

if ($failed) {
    fwrite(STDERR, 'Failed: ' . implode(', ', $failed) . PHP_EOL);
    exit(1);
}

echo count($checks) . ' bank transfer checks passed.' . PHP_EOL;