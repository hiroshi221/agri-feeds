<?php
/**
 * Seen-tracking helper functions
 * Tracks when a user last visited each section so badges show only NEW items.
 */

/**
 * Mark a section as "seen" for the current user.
 * Call this when a page loads (e.g., admin visiting orders.php marks 'orders' as seen).
 */
function markSectionSeen($conn, $userType, $userId, $section) {
    $stmt = $conn->prepare("INSERT INTO seen_tracking (user_type, user_id, section, last_seen_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE last_seen_at = NOW()");
    $stmt->bind_param('sis', $userType, $userId, $section);
    $stmt->execute();
    $stmt->close();
}

/**
 * Get the last_seen_at timestamp for a user+section.
 * Returns a datetime string or '2000-01-01' if never seen.
 */
function getLastSeen($conn, $userType, $userId, $section) {
    $stmt = $conn->prepare("SELECT last_seen_at FROM seen_tracking WHERE user_type = ? AND user_id = ? AND section = ?");
    $stmt->bind_param('sis', $userType, $userId, $section);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();
    return $row ? $row['last_seen_at'] : '2000-01-01 00:00:00';
}

/**
 * Get new-item counts for admin sidebar badges.
 * Only counts items created/updated AFTER the admin's last visit to each section.
 */
function getAdminBadgeCounts($conn, $adminId = 0) {
    $ordersLastSeen   = getLastSeen($conn, 'admin', $adminId, 'orders');
    $productsLastSeen = getLastSeen($conn, 'admin', $adminId, 'products');
    $customersLastSeen= getLastSeen($conn, 'admin', $adminId, 'customers');
    $messagesLastSeen = getLastSeen($conn, 'admin', $adminId, 'messages');

    // New orders since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM customer_orders WHERE created_at > ?");
    $stmt->bind_param('s', $ordersLastSeen);
    $stmt->execute();
    $orders = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    // New products since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM product WHERE created_at > ?");
    $stmt->bind_param('s', $productsLastSeen);
    $stmt->execute();
    $products = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    // New customers since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM customer WHERE created_at > ?");
    $stmt->bind_param('s', $customersLastSeen);
    $stmt->execute();
    $customers = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    // New unread messages from customers since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM customer_messages WHERE sender = 'customer' AND sent_at > ?");
    $stmt->bind_param('s', $messagesLastSeen);
    $stmt->execute();
    $messages = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    return [
        'orders'    => (int)$orders,
        'products'  => (int)$products,
        'customers' => (int)$customers,
        'messages'  => (int)$messages
    ];
}

/**
 * Get new-item counts for customer sidebar badges.
 * Only counts items created/updated AFTER the customer's last visit to each section.
 */
function getCustomerBadgeCounts($conn, $customerId) {
    $productsLastSeen = getLastSeen($conn, 'customer', $customerId, 'products');
    $ordersLastSeen   = getLastSeen($conn, 'customer', $customerId, 'orders');
    $messagesLastSeen = getLastSeen($conn, 'customer', $customerId, 'messages');

    // New products since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM product WHERE is_active = 1 AND created_at > ?");
    $stmt->bind_param('s', $productsLastSeen);
    $stmt->execute();
    $products = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    // Orders with status changes since last visit (admin changed status)
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM customer_orders WHERE customer_id = ? AND updated_at > ?");
    $stmt->bind_param('is', $customerId, $ordersLastSeen);
    $stmt->execute();
    $orders = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    // New messages from admin since last visit
    $stmt = $conn->prepare("SELECT COUNT(*) as c FROM customer_messages WHERE customer_id = ? AND sender = 'admin' AND sent_at > ?");
    $stmt->bind_param('is', $customerId, $messagesLastSeen);
    $stmt->execute();
    $messages = $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    return [
        'products' => (int)$products,
        'orders'   => (int)$orders,
        'messages' => (int)$messages
    ];
}
