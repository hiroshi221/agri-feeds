<?php
function findLeastBusyActiveDriverId(mysqli $conn): ?int
{
    $stmt = $conn->prepare("SELECT d.driver_id
        FROM drivers d
        WHERE d.is_active = 1
          AND d.application_status = 'approved'
        ORDER BY (
            SELECT COUNT(*)
            FROM customer_orders co
            WHERE co.driver_id = d.driver_id
              AND co.delivery_method = 'Delivery'
              AND co.delivery_status IN ('assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery')
              AND co.status <> 'Cancelled'
        ) ASC, d.driver_id ASC
        LIMIT 1");
    if (!$stmt || !$stmt->execute()) {
        $error = $stmt ? $stmt->error : $conn->error;
        throw new RuntimeException('Unable to find an active rider for automatic assignment: ' . $error);
    }

    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['driver_id'] : null;
}
