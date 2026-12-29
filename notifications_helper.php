<?php
// Notification helper functions for AgriFeeds Digital
// Include this file wherever you need to create or fetch notifications.

/**
 * Create a notification
 * @param mysqli $conn
 * @param string $userType 'admin' or 'customer'
 * @param int $userId  0 for admin (all admins see it), or customer_id
 * @param string $type  e.g. 'order', 'message', 'status'
 * @param string $title Short title
 * @param string $message Description text
 * @param string $link  URL to navigate to
 */
function createNotification($conn, $userType, $userId, $type, $title, $message = '', $link = ''): bool {
    $stmt = $conn->prepare("INSERT INTO notifications (user_type, user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?, ?)");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('sissss', $userType, $userId, $type, $title, $message, $link);
    return $stmt->execute();
}

/**
 * Get unread notification count
 */
function getUnreadNotifCount($conn, $userType, $userId = 0) {
    if ($userType === 'admin') {
        $res = $conn->query("SELECT COUNT(*) as c FROM notifications WHERE user_type = 'admin' AND is_read = 0");
    } else {
        $res = $conn->query("SELECT COUNT(*) as c FROM notifications WHERE user_type = 'customer' AND user_id = $userId AND is_read = 0");
    }
    return $res ? ($res->fetch_assoc()['c'] ?? 0) : 0;
}

/**
 * Get recent notifications
 */
function getNotifications($conn, $userType, $userId = 0, $limit = 20) {
    if ($userType === 'admin') {
        $res = $conn->query("SELECT * FROM notifications WHERE user_type = 'admin' ORDER BY created_at DESC LIMIT $limit");
    } else {
        $res = $conn->query("SELECT * FROM notifications WHERE user_type = 'customer' AND user_id = $userId ORDER BY created_at DESC LIMIT $limit");
    }
    $notifs = [];
    while ($r = $res->fetch_assoc()) $notifs[] = $r;
    return $notifs;
}

/**
 * Mark all notifications as read
 */
function markAllRead($conn, $userType, $userId = 0) {
    if ($userType === 'admin') {
        $conn->query("UPDATE notifications SET is_read = 1 WHERE user_type = 'admin' AND is_read = 0");
    } else {
        $conn->query("UPDATE notifications SET is_read = 1 WHERE user_type = 'customer' AND user_id = $userId AND is_read = 0");
    }
}
