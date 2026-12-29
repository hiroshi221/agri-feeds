<?php

function reserveInventory(mysqli $conn, int $productId, ?int $variantId, int $quantity): bool
{
    $quantity = max(1, $quantity);

    if ($variantId !== null && $variantId > 0) {
        $stmt = $conn->prepare('UPDATE product_variants SET quantity = quantity - ? WHERE variant_id = ? AND product_id = ? AND is_active = 1 AND quantity >= ?');
        $stmt->bind_param('iiii', $quantity, $variantId, $productId, $quantity);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) return false;
    } else {
        $stmt = $conn->prepare('UPDATE product SET quantity = quantity - ? WHERE product_id = ? AND is_active = 1 AND quantity >= ?');
        $stmt->bind_param('iii', $quantity, $productId, $quantity);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) return false;
    }
    return recordInventoryTransaction($conn, $productId, $variantId, -$quantity, 'order_reservation');
}

function releaseInventory(mysqli $conn, int $productId, ?int $variantId, int $quantity): bool
{
    if ($productId <= 0) return true;

    $quantity = max(1, $quantity);

    if ($variantId !== null && $variantId > 0) {
        $stmt = $conn->prepare('UPDATE product_variants SET quantity = quantity + ? WHERE variant_id = ? AND product_id = ?');
        $stmt->bind_param('iii', $quantity, $variantId, $productId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) return false;
    } else {
        $stmt = $conn->prepare('UPDATE product SET quantity = quantity + ? WHERE product_id = ?');
        $stmt->bind_param('ii', $quantity, $productId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) return false;
    }
    return recordInventoryTransaction($conn, $productId, $variantId, $quantity, 'order_release');
}

function recordInventoryTransaction(mysqli $conn, int $productId, ?int $variantId, int $quantityChange, string $reason): bool
{
    $stmt = $conn->prepare('INSERT INTO inventory_transactions (product_id, variant_id, quantity_change, reason) VALUES (?, ?, ?, ?)');
    if (!$stmt) return false;
    $stmt->bind_param('iiis', $productId, $variantId, $quantityChange, $reason);
    return $stmt->execute();
}