<?php

require_once __DIR__ . '/bank_transfer_config.php';
require_once __DIR__ . '/checkout_pricing_helper.php';
require_once __DIR__ . '/inventory_helper.php';

const BANK_TRANSFER_MAX_PROOF_BYTES = 5242880;

function validateBankTransferReference(string $reference): ?string
{
    $reference = trim($reference);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{4,119}$/', $reference)) {
        return 'Enter a reference number of 5-120 letters, numbers, or . _ / - characters.';
    }
    return null;
}

function bankTransferReferenceIsUnique(string $reference, array $usedReferences): bool
{
    $normalizedReference = strtolower(trim($reference));
    foreach ($usedReferences as $usedReference) {
        if ($normalizedReference === strtolower(trim((string)$usedReference))) {
            return false;
        }
    }
    return true;
}

function validateBankTransferProof(?array $file, ?string $detectedMime = null): ?string
{
    if ($file === null || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return 'The proof upload did not complete. Please select the file again.';
    }

    $size = (int)($file['size'] ?? 0);
    if ($size < 1 || $size > BANK_TRANSFER_MAX_PROOF_BYTES) {
        return 'Proof of payment must be no larger than 5 MB.';
    }

    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedTypes = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
    ];
    if (!isset($allowedTypes[$extension]) || $detectedMime !== $allowedTypes[$extension]) {
        return 'Upload proof as a JPG, PNG, or PDF file.';
    }
    return null;
}

function storeBankTransferProof(array $file, string &$error): ?string
{
    $error = '';
    $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $directory = __DIR__ . '/uploads/payment_proofs';
    if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
        $error = 'Unable to prepare secure proof-of-payment storage.';
        return null;
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file((string)$file['tmp_name'], $destination)) {
        $error = 'Unable to save the proof-of-payment file.';
        return null;
    }
    return 'uploads/payment_proofs/' . $filename;
}

function bankTransferDeadlineHasPassed(string $deadline, ?DateTimeImmutable $now = null): bool
{
    try {
        $deadlineAt = new DateTimeImmutable($deadline);
    } catch (Exception $exception) {
        throw new InvalidArgumentException('Bank transfer deadline must be a valid date and time.', 0, $exception);
    }
    return $deadlineAt <= ($now ?? new DateTimeImmutable());
}

function expireUnpaidBankTransfers(mysqli $conn): int
{
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Unable to start bank transfer expiry processing.');
    }

    $expiredOrderItems = $conn->query("
        SELECT co.product_id, co.variant_id, co.quantity
        FROM customer_orders co
        INNER JOIN bank_transfer_payments bt
            ON bt.order_id = co.id OR (bt.batch_id IS NOT NULL AND bt.batch_id = co.batch_id)
        WHERE bt.status = 'pending'
            AND bt.deadline_at <= NOW()
            AND co.payment_mode = 'Bank Transfer'
            AND co.status = 'Awaiting payment verification'
        FOR UPDATE
    ");
    if (!$expiredOrderItems) {
        $conn->rollback();
        throw new RuntimeException('Unable to load expired bank transfer order items.');
    }
    while ($item = $expiredOrderItems->fetch_assoc()) {
        $variantId = $item['variant_id'] === null ? null : (int)$item['variant_id'];
        if (!releaseInventory($conn, (int)$item['product_id'], $variantId, (int)$item['quantity'])) {
            $conn->rollback();
            throw new RuntimeException('Unable to restore inventory for an expired bank transfer order.');
        }
    }

    $ordersStmt = $conn->prepare("
        UPDATE customer_orders co
        INNER JOIN bank_transfer_payments bt
            ON bt.order_id = co.id OR (bt.batch_id IS NOT NULL AND bt.batch_id = co.batch_id)
        SET co.status = 'Cancelled', co.payment_status = 'expired', co.updated_at = NOW()
        WHERE bt.status = 'pending'
            AND bt.deadline_at <= NOW()
            AND co.payment_mode = 'Bank Transfer'
            AND co.status = 'Awaiting payment verification'
    ");
    if (!$ordersStmt || !$ordersStmt->execute()) {
        $conn->rollback();
        throw new RuntimeException('Unable to cancel expired bank transfer orders.');
    }

    $paymentsStmt = $conn->prepare("
        UPDATE bank_transfer_payments
        SET status = 'expired'
        WHERE status = 'pending' AND deadline_at <= NOW()
    ");
    if (!$paymentsStmt || !$paymentsStmt->execute()) {
        $conn->rollback();
        throw new RuntimeException('Unable to mark expired bank transfers.');
    }

    $affectedRows = $ordersStmt->affected_rows;
    if (!$conn->commit()) {
        $conn->rollback();
        throw new RuntimeException('Unable to finish bank transfer expiry processing.');
    }
    return $affectedRows;
}