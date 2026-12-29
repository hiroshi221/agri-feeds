<?php
require_once __DIR__ . '/driver_session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/../checkout_pricing_helper.php';
$deliveryConfig = loadCheckoutDeliveryConfig();
$allowedVehicleTypes = $deliveryConfig['delivery_vehicle_types'] ?? ['E-trike', 'Motorcycle'];
require_once __DIR__ . '/../csrf_helper.php';

if (isset($_GET['logout'])) {
    unset($_SESSION['driver_id'], $_SESSION['driver_location_token_hash'], $_SESSION['driver_account_auth'], $_SESSION['csrf_token'], $_SESSION['csrf_token_time']);
    header('Location: driver_portal.php');
    exit;
}

if (isset($_GET['token'])) {
    $token = (string)$_GET['token'];
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        $tokenHash = hash('sha256', $token);
        $tokenStmt = $conn->prepare("SELECT d.driver_id FROM drivers d INNER JOIN driver_location_access a ON a.driver_id=d.driver_id WHERE a.token_hash=? AND a.revoked_at IS NULL AND d.is_active=1 AND d.application_status='approved' LIMIT 1");
        $tokenStmt->bind_param('s', $tokenHash);
        $tokenStmt->execute();
        $tokenRow = $tokenStmt->get_result()->fetch_assoc();
        if ($tokenRow) {
            session_regenerate_id(true);
            $_SESSION['driver_id'] = (int)$tokenRow['driver_id'];
            $_SESSION['driver_location_token_hash'] = $tokenHash;
            unset($_SESSION['driver_account_auth']);
            header('Location: driver_dashboard.php');
            exit;
        }
    }
    http_response_code(403);
    exit('This rider link is invalid, revoked, or disabled. Ask dispatch for a new link.');
}

$driverId = (int)($_SESSION['driver_id'] ?? 0);
$sessionTokenHash = (string)($_SESSION['driver_location_token_hash'] ?? '');
$accountAuthenticated = !empty($_SESSION['driver_account_auth']);
if ($accountAuthenticated) {
    $driverStmt = $conn->prepare("SELECT d.driver_id, d.full_name, d.phone, d.email, d.address, d.vehicle_type, d.license_number, d.vehicle_registration, d.last_latitude, d.last_longitude, d.last_location_at, d.application_status, d.is_active FROM drivers d WHERE d.driver_id=? AND d.is_active=1 AND d.application_status='approved' LIMIT 1");
} else {
    $driverStmt = $conn->prepare("SELECT d.driver_id, d.full_name, d.phone, d.email, d.address, d.vehicle_type, d.license_number, d.vehicle_registration, d.last_latitude, d.last_longitude, d.last_location_at, d.application_status, d.is_active, a.token_hash FROM drivers d INNER JOIN driver_location_access a ON a.driver_id=d.driver_id WHERE d.driver_id=? AND d.is_active=1 AND d.application_status='approved' AND a.revoked_at IS NULL LIMIT 1");
}
$driverStmt->bind_param('i', $driverId);
$driverStmt->execute();
$driver = $driverStmt->get_result()->fetch_assoc();
if (!$driver || (!$accountAuthenticated && ($sessionTokenHash === '' || !hash_equals((string)$driver['token_hash'], $sessionTokenHash)))) {
    unset($_SESSION['driver_id'], $_SESSION['driver_location_token_hash'], $_SESSION['driver_account_auth']);
    header('Location: driver_portal.php?access=unavailable');
    exit;
}

$ordersStmt = $conn->prepare("SELECT co.id, co.batch_id, co.product_name, co.quantity, co.price, co.delivery_fee, co.down_payment_amount, co.payment_mode, co.created_at, co.updated_at, co.delivery_address, co.delivery_latitude, co.delivery_longitude, co.delivery_status, c.username AS customer_name, c.phone AS customer_phone, COALESCE(NULLIF(ps.business_name,''),'AgriFeeds inventory') AS pickup_partner, ps.address AS pickup_address, ps.phone AS pickup_phone FROM customer_orders co LEFT JOIN customer c ON c.customer_id=co.customer_id LEFT JOIN partner_stores ps ON ps.merchant_id=co.merchant_id WHERE co.driver_id=? AND co.delivery_status IN ('assigned','accepted','order_confirmed','preparing_order','ready_for_pickup','picked_up','out_for_delivery') AND co.status NOT IN ('In Cart','Cancelled') ORDER BY co.created_at ASC, co.id ASC");
$ordersStmt->bind_param('i', $driverId);
$ordersStmt->execute();
$orderResult = $ordersStmt->get_result();
$deliveriesByKey = [];
$assignedCount = 0;
while ($row = $orderResult->fetch_assoc()) {
    $key = !empty($row['batch_id']) ? $row['batch_id'] : 'order_' . $row['id'];
    if (!isset($deliveriesByKey[$key])) {
        $row['group_key'] = $key;
        $row['product_name'] = $row['product_name'] . ' × ' . (int)$row['quantity'];
        $row['total_amount'] = (float)$row['price'] * (int)$row['quantity'];
        $row['delivery_fee_total'] = (float)$row['delivery_fee'];
        $row['down_payment_total'] = (float)$row['down_payment_amount'];
        if ($row['delivery_status'] === 'assigned') {
            $assignedCount++;
        }
        $deliveriesByKey[$key] = $row;
    } else {
        $deliveriesByKey[$key]['product_name'] .= ' · ' . $row['product_name'] . ' × ' . (int)$row['quantity'];
        $deliveriesByKey[$key]['quantity'] += (int)$row['quantity'];
        $deliveriesByKey[$key]['total_amount'] += (float)$row['price'] * (int)$row['quantity'];
        $deliveriesByKey[$key]['delivery_fee_total'] += (float)$row['delivery_fee'];
        $deliveriesByKey[$key]['down_payment_total'] += (float)$row['down_payment_amount'];
    }
}
foreach ($deliveriesByKey as &$delivery) {
    $delivery['total_amount'] += $delivery['delivery_fee_total'];
    $delivery['cash_due_amount'] = 0.00;
}
unset($delivery);
$deliveries = array_values($deliveriesByKey);

$completedStmt = $conn->prepare("SELECT COUNT(*) AS total_completed FROM customer_orders WHERE driver_id=? AND delivery_status='delivered' AND DATE(delivered_at) = CURDATE()");
$completedStmt->bind_param('i', $driverId);
$completedStmt->execute();
$completedToday = (int)($completedStmt->get_result()->fetch_assoc()['total_completed'] ?? 0);

$csrfToken = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <title>Driver Workspace · AgriFeeds Digital</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #173b2b;
            --primary-dark: #0f281d;
            --accent: #ff6b35;
            --accent-hover: #e55a2b;
            --accent-glow: rgba(255, 107, 53, 0.35);
            --bg-page: #f4f6f3;
            --surface: #ffffff;
            --border: #e2e8e2;
            --text-main: #18221e;
            --text-muted: #64746b;
            --success: #16a34a;
            --warning: #d97706;
            --info: #0284c7;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
            min-height: 100vh;
            -webkit-tap-highlight-color: transparent;
        }

        /* Top Bar */
        .top-nav {
            position: sticky;
            top: 0;
            z-index: 1000;
            background: #ffffff;
            border-bottom: 1px solid var(--border);
            padding: 10px 18px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.03);
        }
        .top-nav-inner {
            max-width: 1240px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .brand-section {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: inherit;
        }
        .brand-badge {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: linear-gradient(135deg, #173b2b 0%, #1f6a49 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-size: 1.15rem;
            font-weight: 800;
            box-shadow: 0 2px 8px rgba(23, 59, 43, 0.25);
        }
        .brand-text h1 {
            font-size: 1rem;
            font-weight: 800;
            color: var(--primary);
            line-height: 1.15;
        }
        .brand-text span {
            font-size: 0.72rem;
            color: var(--accent);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .nav-controls {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .nav-menu-btn {
            width: 38px;
            height: 38px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 0;
            border-radius: 50%;
            background: var(--accent);
            color: #fff;
            font-size: .95rem;
            font-weight: 800;
            cursor: pointer;
        }
        .nav-menu-btn:hover { filter: brightness(.95); }
        .driver-side-menu {
            position: fixed;
            z-index: 1901;
            top: 72px;
            right: max(20px, calc((100vw - 1240px) / 2));
            width: min(290px, calc(100vw - 28px));
            padding: 0;
            border: 1px solid #dbe3ed;
            border-radius: 16px;
            background: #fff;
            color: var(--text-main);
            box-shadow: 0 12px 34px rgba(15, 24, 20, .16);
            visibility: hidden;
            opacity: 0;
            transform: translateY(-6px);
            transition: opacity .16s ease, transform .16s ease, visibility .16s;
        }
        .driver-side-menu.open { visibility: visible; opacity: 1; transform: translateY(0); }
        .driver-menu-profile {
            display: grid;
            grid-template-columns: 44px minmax(0, 1fr);
            align-items: center;
            column-gap: 12px;
            padding: 16px;
        }
        .driver-menu-avatar {
            width: 44px;
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #ff6b35;
            color: #fff;
            font-size: 1.1rem;
            font-weight: 800;
        }
        .driver-menu-details { min-width: 0; }
        .driver-menu-name { color: var(--text-main); font-size: .88rem; font-weight: 800; overflow-wrap: anywhere; }
        .driver-menu-contact { margin-top: 3px; color: var(--text-muted); font-size: .72rem; overflow-wrap: anywhere; }
        .driver-menu-view-profile {
            grid-column: 1 / -1;
            justify-self: start;
            margin: 12px 0 0;
            padding: 8px 14px;
            border: 0;
            border-radius: 9px;
            background: #f1f5f9;
            color: #334155;
            font-size: .74rem;
            font-weight: 700;
            cursor: pointer;
        }
        .driver-menu-view-profile:hover { background: #e2e8f0; }

        .workspace-dialog {
            position: fixed;
            inset: 50% auto auto 50%;
            margin: 0;
            width: min(640px, calc(100vw - 28px));
            max-height: min(85vh, 780px);
            padding: 0;
            overflow: auto;
            border: 0;
            border-radius: 18px;
            color: var(--text-main);
            box-shadow: 0 25px 70px rgba(15, 24, 20, .3);
            transform: translate(-50%, -50%);
        }
        .workspace-dialog[open] { display: block; }
        @media (max-width: 480px) {
            .driver-side-menu { top: 64px; right: 14px; }
        }
        .workspace-dialog::backdrop { background: rgba(15, 24, 20, .62); backdrop-filter: blur(3px); }
        .workspace-dialog-header {
            position: sticky;
            top: 0;
            z-index: 1;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 18px 22px;
            border-bottom: 1px solid var(--border);
            background: #fff;
        }
        .workspace-dialog-header h2 { color: var(--primary); font-size: 1rem; font-weight: 800; }
        .workspace-dialog-close {
            width: 34px;
            height: 34px;
            border: 0;
            border-radius: 9px;
            background: #f1f5f2;
            color: var(--text-main);
            font-size: 1.1rem;
            cursor: pointer;
        }
        .workspace-dialog-body { padding: 22px; }
        .profile-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        .profile-field { min-width: 0; }
        .profile-field.full { grid-column: 1 / -1; }
        .profile-field label, .profile-field-label {
            display: block;
            margin-bottom: 5px;
            color: var(--text-muted);
            font-size: .7rem;
            font-weight: 800;
            letter-spacing: .04em;
            text-transform: uppercase;
        }
        .profile-field input, .profile-field select, .profile-field output {
            width: 100%;
            min-height: 42px;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
            color: var(--text-main);
            font: inherit;
            font-size: .83rem;
        }
        .profile-field output { display: flex; align-items: center; overflow-wrap: anywhere; background: #f8faf8; }
        .profile-save-row { display: flex; justify-content: flex-end; margin-top: 18px; }
        .profile-save-btn {
            min-height: 42px;
            padding: 0 18px;
            border: 0;
            border-radius: 9px;
            background: var(--primary);
            color: #fff;
            font: inherit;
            font-size: .82rem;
            font-weight: 800;
            cursor: pointer;
        }
        .profile-save-btn:disabled { opacity: .6; cursor: wait; }
        .profile-save-message { margin-top: 10px; color: var(--success); font-size: .78rem; }
        .profile-save-message.error { color: #b91c1c; }
        .wallet-summary-grid, .history-summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
        .wallet-balance-card {
            padding: 18px;
            border-radius: 14px;
            background: linear-gradient(135deg, #173b2b, #0f281d);
            color: #fff;
        }
        .wallet-balance-label { color: #cbd5e1; font-size: .72rem; }
        .wallet-balance-value { margin-top: 6px; font-size: 1.5rem; font-weight: 800; }
        .wallet-balance-note { margin-top: 5px; color: #cbd5e1; font-size: .7rem; line-height: 1.5; }
        .wallet-stat, .history-stat { padding: 13px; border: 1px solid var(--border); border-radius: 11px; background: #fff; }
        .wallet-stat-label, .history-stat-label { color: var(--text-muted); font-size: .68rem; }
        .wallet-stat-value, .history-stat-value { margin-top: 4px; color: var(--primary); font-size: 1.05rem; font-weight: 800; }
        .wallet-disclaimer { margin: 12px 0 18px; padding: 11px 13px; border: 1px solid #fcd34d; border-radius: 10px; background: #fffbeb; color: #854d0e; font-size: .74rem; line-height: 1.5; }
        .wallet-transaction-list { display: grid; gap: 8px; max-height: 390px; overflow: auto; }
        .wallet-transaction {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
        }
        .wallet-transaction-title { color: var(--text-main); font-size: .78rem; font-weight: 800; }
        .wallet-transaction-meta { margin-top: 3px; color: var(--text-muted); font-size: .7rem; }
        .wallet-transaction-amount { flex: 0 0 auto; color: var(--primary); font-size: .8rem; font-weight: 800; text-align: right; }
        .workspace-inline-alert { margin-bottom: 12px; padding: 10px 12px; border-radius: 9px; font-size: .76rem; }
        .workspace-inline-alert.error { background: #fef2f2; color: #b91c1c; }
        .diagnostic-list { display: grid; gap: 9px; }
        .diagnostic-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px; border: 1px solid var(--border); border-radius: 10px; background: #fff; }
        .diagnostic-label { color: var(--text-main); font-size: .82rem; font-weight: 700; }
        .diagnostic-value { color: var(--text-muted); font-size: .78rem; text-align: right; }
        .support-copy { color: var(--text-muted); font-size: .84rem; line-height: 1.6; }
        .support-contact-link { display: inline-flex; margin-top: 14px; padding: 10px 14px; border-radius: 9px; background: var(--primary); color: #fff; font-size: .82rem; font-weight: 800; text-decoration: none; }

        /* Nav Pills / Buttons */
        .action-pill-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            border: 1px solid var(--border);
            background: #ffffff;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.15s ease;
            text-decoration: none;
        }
        .action-pill-btn:hover {
            border-color: #cbd5cb;
            color: var(--text-main);
            background: #f8faf8;
        }
        .action-pill-btn.active {
            background: #eff6f1;
            color: var(--primary);
            border-color: #a7d3b5;
        }

        /* Notification Bell with Badge */
        .notif-bell-btn {
            position: relative;
            width: 38px;
            height: 38px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            color: var(--text-main);
            transition: all 0.15s ease;
        }
        .notif-bell-btn:hover {
            background: #f8faf8;
            border-color: #cbd5cb;
        }
        .notif-badge {
            position: absolute;
            top: -2px;
            right: -2px;
            background: var(--accent);
            color: #ffffff;
            font-size: 0.65rem;
            font-weight: 800;
            min-width: 18px;
            height: 18px;
            border-radius: 999px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 4px;
            border: 2px solid #ffffff;
            animation: pulseBadge 1.5s infinite;
        }
        .notif-badge.hidden { display: none; }

        @keyframes pulseBadge {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.15); }
        }

        /* Shift Status Pill */
        .shift-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 11px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 700;
            background: #eef8f1;
            color: #15803d;
            border: 1px solid #bbf0c8;
        }
        .shift-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #16a34a;
            box-shadow: 0 0 0 3px rgba(22, 163, 74, 0.2);
            animation: pulseDot 2s infinite;
        }
        @keyframes pulseDot {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.4; }
        }

        /* Layout */
        .main-container {
            max-width: 1240px;
            margin: 0 auto;
            padding: 20px 16px 40px;
        }

        /* Top Metrics Grid */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 20px;
        }
        .metric-card {
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 14px 16px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.02);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .metric-info p {
            font-size: 0.74rem;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 4px;
        }
        .metric-info h3 {
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--text-main);
        }
        .metric-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
        }
        .metric-icon.orange { background: #fff5f0; color: var(--accent); }
        .metric-icon.green { background: #eff8f1; color: #16a34a; }
        .metric-icon.blue { background: #f0f7ff; color: #0284c7; }
        .metric-icon.emerald { background: #eef7f3; color: #173b2b; }

        /* Workspace Grid (Map & Stops) */
        .workspace-grid {
            display: grid;
            grid-template-columns: 1.25fr 1fr;
            gap: 18px;
            align-items: start;
        }

        .panel-card {
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 16px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.03);
        }

        /* Map styling */
        .map-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }
        .map-header h2 {
            font-size: 0.96rem;
            font-weight: 700;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 7px;
        }
        #liveMap {
            height: 480px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: #e5ece6;
            z-index: 10;
        }
        .map-caption-row {
            margin-top: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.74rem;
            color: var(--text-muted);
        }
        .rider-marker {
            width: 22px;
            height: 22px;
            border: 3px solid #ffffff;
            border-radius: 50%;
            background: var(--accent);
            box-shadow: 0 2px 10px rgba(0,0,0,0.4);
            animation: pulseMarker 1.8s infinite;
        }
        @keyframes pulseMarker {
            0%, 100% { box-shadow: 0 0 0 0 rgba(255, 107, 53, 0.6); }
            50% { box-shadow: 0 0 0 10px rgba(255, 107, 53, 0); }
        }

        /* Stops Panel */
        .stops-header {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border);
        }
        .stops-header h2 {
            font-size: 1rem;
            font-weight: 800;
            color: var(--primary);
        }
        .stops-header > div { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; }

        .controls-row {
            display: flex;
            gap: 8px;
            margin-bottom: 16px;
        }
        .btn-gps-start {
            flex: 1;
            min-height: 44px;
            border-radius: 10px;
            border: none;
            background: var(--primary);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.84rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            box-shadow: 0 2px 8px rgba(23, 59, 43, 0.25);
            transition: all 0.15s ease;
        }
        .btn-gps-start:hover:not(:disabled) {
            background: var(--primary-dark);
            transform: translateY(-1px);
        }
        .btn-gps-start:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-gps-stop {
            min-height: 44px;
            padding: 0 16px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: #f8faf8;
            color: var(--text-muted);
            font-weight: 700;
            font-size: 0.84rem;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-gps-stop:hover:not(:disabled) {
            background: #fee2e2;
            color: #b91c1c;
            border-color: #fca5a5;
        }
        .btn-gps-stop:disabled { opacity: 0.4; cursor: not-allowed; }

        .share-status-box {
            background: #f8faf8;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 0.77rem;
            color: var(--text-muted);
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Stops Container */
        .stops-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
            max-height: 600px;
            overflow-y: auto;
            padding-right: 4px;
        }

        /* Individual Delivery Card */
        .delivery-card {
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 16px;
            transition: all 0.2s ease;
            position: relative;
            box-shadow: 0 2px 7px rgba(15, 24, 20, .035);
        }
        .delivery-card::before {
            position: absolute;
            top: 14px;
            bottom: 14px;
            left: 0;
            width: 3px;
            border-radius: 0 4px 4px 0;
            background: #94a3b8;
            content: "";
        }
        .delivery-card.status-pending::before { background: #d97706; }
        .delivery-card.status-assigned::before { background: var(--accent); }
        .delivery-card.status-accepted::before { background: #16a34a; }
        .delivery-card.status-out_for_delivery::before { background: #2563eb; }
        .delivery-card:hover {
            box-shadow: 0 4px 14px rgba(0,0,0,0.05);
            border-color: #cbd5cb;
        }
        .delivery-card.status-assigned {
            border: 1.5px solid var(--accent);
            background: #fffcfb;
            box-shadow: 0 4px 18px rgba(255, 107, 53, 0.12);
        }
        .delivery-card.status-pending {
            border: 1.5px solid #d97706;
            background: #fffbeb;
            box-shadow: 0 4px 18px rgba(217, 119, 6, 0.12);
        }
        .delivery-card.order-highlight-pulse {
            animation: highlightPulse 2s 3 ease-in-out;
        }
        @keyframes highlightPulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(255, 107, 53, 0.4); border-color: var(--accent); }
            50% { box-shadow: 0 0 0 8px rgba(255, 107, 53, 0.2); border-color: var(--accent); }
        }

        .card-topline {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
        }
        .order-seq-badge {
            font-size: 0.72rem;
            font-weight: 800;
            color: var(--primary);
            background: #eef5f0;
            padding: 3px 8px;
            border-radius: 6px;
        }
        .status-chip {
            font-size: 0.68rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 3px 8px;
            border-radius: 999px;
        }
        .status-chip.assigned { background: #fff1eb; color: var(--accent); border: 1px solid rgba(255,107,53,0.3); }
        .status-chip.pending { background: #fffbeb; color: #b45309; border: 1px solid #fcd34d; }
        .status-chip.accepted { background: #f0fdf4; color: #16a34a; border: 1px solid #bbf7d0; }
        .status-chip.out_for_delivery { background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }

        .order-product-name {
            font-size: 0.95rem;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 4px;
        }
        .order-meta-row {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 0.76rem;
            color: var(--text-muted);
            margin-bottom: 10px;
        }
        .order-price-badge {
            color: #15803d;
            font-weight: 700;
        }

        .address-box-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }
        .address-box {
            background: #f8faf8;
            border: 1px solid #ebf0eb;
            border-radius: 10px;
            padding: 12px 13px;
            font-size: 0.78rem;
            min-width: 0;
        }
        .address-label {
            font-size: 0.65rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #718076;
            margin-bottom: 2px;
        }
        .address-name {
            font-weight: 700;
            color: var(--text-main);
        }
        .address-text {
            color: var(--text-muted);
            margin-top: 2px;
            line-height: 1.35;
            overflow-wrap: anywhere;
        }
        .tel-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            color: var(--primary);
            text-decoration: none;
            font-weight: 700;
            margin-top: 4px;
            font-size: 0.74rem;
        }
        .tel-link:hover { text-decoration: underline; color: var(--accent); }

        .card-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }
        .btn-accept-order {
            flex: 1;
            min-height: 38px;
            background: linear-gradient(135deg, #ff6b35 0%, #e55a2b 100%);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.8rem;
            cursor: pointer;
            box-shadow: 0 2px 8px var(--accent-glow);
            transition: all 0.15s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }
        .btn-accept-order:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(255, 107, 53, 0.45);
        }
        .btn-navigate {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            min-height: 38px;
            padding: 0 12px;
            background: #ffffff;
            color: var(--primary);
            border: 1px solid var(--border);
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.78rem;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-navigate:hover {
            background: #f4f8f4;
            border-color: #cbd5cb;
        }
        .btn-complete-order {
            flex: 1;
            min-height: 38px;
            background: #173b2b;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.8rem;
            cursor: pointer;
            box-shadow: 0 2px 8px rgba(23, 59, 43, 0.2);
            transition: all 0.15s ease;
        }
        .btn-complete-order:hover:not(:disabled) {
            background: #0f281d;
            transform: translateY(-1px);
        }
        .btn-complete-order:disabled {
            opacity: 0.5;
            cursor: not-allowed;
            background: #e2e8e2;
            color: #718076;
            box-shadow: none;
        }
        .btn-workflow-order {
            flex: 1;
            min-height: 38px;
            padding: 0 12px;
            background: #173b2b;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.8rem;
            cursor: pointer;
            box-shadow: 0 2px 8px rgba(23, 59, 43, 0.2);
            transition: all 0.15s ease;
        }
        .btn-workflow-order:hover:not(:disabled) {
            background: #0f281d;
            transform: translateY(-1px);
        }
        .btn-workflow-order:disabled {
            opacity: 0.6;
            cursor: wait;
        }
        .order-status-updated {
            margin: -5px 0 9px;
            color: var(--text-muted);
            font-size: 0.72rem;
        }

        .empty-stops-box {
            text-align: center;
            padding: 36px 16px;
            color: var(--text-muted);
            border: 1.5px dashed var(--border);
            border-radius: 14px;
            background: #fafbfa;
        }
        .empty-stops-box .icon { font-size: 2.2rem; margin-bottom: 8px; display: block; }
        .empty-stops-box h4 { font-size: 0.95rem; font-weight: 700; color: var(--text-main); margin-bottom: 4px; }
        .empty-stops-box p { font-size: 0.78rem; }
        .history-summary-grid { margin-bottom: 14px; }
        .history-toolbar { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:12px; }
        .history-toolbar h3 { color:var(--primary); font-size:.82rem; font-weight:800; }
        .wallet-panel-intro { margin-bottom:14px; color:var(--text-muted); font-size:.76rem; line-height:1.55; }
        .wallet-section-title { margin:16px 0 9px; color:var(--primary); font-size:.82rem; font-weight:800; }

        /* ========================================================
           INCOMING ORDER MODAL & TOAST NOTIFICATION
           ======================================================== */
        .order-alert-overlay {
            position: fixed;
            inset: 0;
            z-index: 3000;
            background: rgba(15, 24, 20, 0.7);
            backdrop-filter: blur(5px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.25s ease;
        }
        .order-alert-overlay.show {
            opacity: 1;
            pointer-events: auto;
        }
        .order-alert-modal {
            background: #ffffff;
            border-radius: 20px;
            max-width: 480px;
            width: 100%;
            overflow: hidden;
            box-shadow: 0 25px 60px rgba(0,0,0,0.3), 0 0 0 2px rgba(255, 107, 53, 0.3);
            transform: translateY(20px) scale(0.96);
            transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .order-alert-overlay.show .order-alert-modal {
            transform: translateY(0) scale(1);
        }
        .alert-header {
            background: linear-gradient(135deg, #173b2b 0%, #0d2319 100%);
            color: #ffffff;
            padding: 18px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .alert-header-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .alert-bell-anim {
            font-size: 1.4rem;
            animation: ringBell 1s infinite;
        }
        @keyframes ringBell {
            0%, 100% { transform: rotate(0); }
            20%, 60% { transform: rotate(15deg); }
            40%, 80% { transform: rotate(-15deg); }
        }
        .alert-header h3 {
            font-size: 1.05rem;
            font-weight: 800;
            margin: 0;
        }
        .alert-header p {
            font-size: 0.74rem;
            color: #a7d3b5;
            margin-top: 2px;
        }
        .alert-close-btn {
            background: rgba(255,255,255,0.15);
            border: none;
            color: #ffffff;
            width: 30px;
            height: 30px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 1.1rem;
        }
        .alert-body {
            padding: 20px;
        }
        .alert-order-summary {
            background: #fff8f5;
            border: 1px solid #ffe3d6;
            border-radius: 12px;
            padding: 12px 14px;
            margin-bottom: 16px;
        }
        .alert-order-title {
            font-size: 1.05rem;
            font-weight: 800;
            color: #173b2b;
            margin-bottom: 4px;
        }
        .alert-order-tags {
            display: flex;
            gap: 8px;
            font-size: 0.76rem;
            color: var(--accent);
            font-weight: 700;
        }
        .alert-detail-row {
            display: flex;
            flex-direction: column;
            gap: 10px;
            font-size: 0.82rem;
            margin-bottom: 18px;
        }
        .alert-detail-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }
        .alert-icon-circle {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            background: #f0f4f1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.85rem;
            flex-shrink: 0;
            color: var(--primary);
        }
        .alert-detail-item strong {
            display: block;
            color: var(--text-main);
            font-size: 0.82rem;
        }
        .alert-detail-item span {
            color: var(--text-muted);
            font-size: 0.76rem;
        }
        .alert-actions {
            display: flex;
            gap: 10px;
        }
        .btn-modal-accept {
            flex: 1;
            min-height: 46px;
            border-radius: 12px;
            border: none;
            background: linear-gradient(135deg, #ff6b35 0%, #e55a2b 100%);
            color: #ffffff;
            font-size: 0.9rem;
            font-weight: 800;
            cursor: pointer;
            box-shadow: 0 4px 14px var(--accent-glow);
            transition: all 0.15s ease;
        }
        .btn-modal-accept:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(255, 107, 53, 0.45);
        }
        .btn-modal-dismiss {
            min-height: 46px;
            padding: 0 18px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: #f8faf8;
            color: var(--text-muted);
            font-size: 0.85rem;
            font-weight: 700;
            cursor: pointer;
        }

        /* Floating Toast for Non-Intrusive Order Alert */
        .toast-container {
            position: fixed;
            bottom: 24px;
            right: 24px;
            z-index: 2500;
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-width: 380px;
            width: calc(100% - 48px);
            pointer-events: none;
        }
        .order-toast {
            background: #173b2b;
            color: #ffffff;
            border-radius: 14px;
            padding: 14px 16px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.25);
            border: 1px solid rgba(255,255,255,0.1);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            pointer-events: auto;
            transform: translateY(30px);
            opacity: 0;
            transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .order-toast.show {
            transform: translateY(0);
            opacity: 1;
        }

        /* Notification Drawer */
        .drawer-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.4);
            z-index: 2000;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s ease;
        }
        .drawer-overlay.open { opacity: 1; pointer-events: auto; }
        .drawer-panel {
            position: fixed;
            top: 0;
            right: 0;
            bottom: 0;
            width: min(380px, 100%);
            background: #ffffff;
            z-index: 2100;
            box-shadow: -4px 0 25px rgba(0,0,0,0.15);
            display: flex;
            flex-direction: column;
            transform: translateX(100%);
            transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .drawer-overlay.open .drawer-panel { transform: translateX(0); }
        .drawer-header {
            padding: 16px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .drawer-header h3 { font-size: 0.95rem; font-weight: 800; }
        .drawer-content {
            flex: 1;
            overflow-y: auto;
            padding: 14px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .notif-history-item {
            padding: 12px;
            border-radius: 10px;
            background: #f8faf8;
            border: 1px solid #ebf0eb;
            font-size: 0.78rem;
        }
        .notif-history-item strong { display: block; color: var(--text-main); margin-bottom: 2px; }
        .notif-history-item span { color: var(--text-muted); font-size: 0.72rem; }

        @media (max-width: 860px) {
            .workspace-grid { grid-template-columns: 1fr; }
            .metrics-grid { grid-template-columns: repeat(2, 1fr); }
            .address-box-grid { grid-template-columns: 1fr; }
            #liveMap { height: 340px; }
            .brand-text span { display: none; }
        }
        @media (max-width: 480px) {
            .nav-controls { gap: 5px; }
            .nav-controls #orderPollingStatus { display: none; }
            .profile-fields { grid-template-columns: 1fr; }
            .profile-field.full { grid-column: auto; }
            .wallet-summary-grid, .history-summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>
</head>
<body>

<!-- Top Navigation -->
<nav class="top-nav" aria-label="Driver Workspace Header">
    <div class="top-nav-inner">
        <a href="driver_dashboard.php" class="brand-section">
            <div class="brand-badge">🚚</div>
            <div class="brand-text">
                <h1>AgriFeeds Driver</h1>
                <span>Delivery Workspace</span>
            </div>
        </a>

        <div class="nav-controls">
            <!-- Shift Status -->
            <div class="shift-status-pill" id="shiftStatusPill" title="Driver is active and receiving orders">
                <span class="shift-dot"></span>
                <span id="shiftStatusText">Online</span>
            </div>

            <!-- Sound Alert Toggle -->
            <button type="button" class="action-pill-btn active" id="btnToggleSound" title="Toggle order audio chime">
                <span id="soundIcon">🔔</span>
                <span id="soundLabel">Sound ON</span>
            </button>

            <!-- Test Audio Button -->
            <button type="button" class="action-pill-btn" onclick="testOrderNotification()" title="Test order chime and vibration">
                <span>🔊 Test</span>
            </button>

            <!-- Notification Bell -->
            <button type="button" class="notif-bell-btn" id="btnOpenNotifs" aria-label="Notifications" title="View notification history">
                <span>🔔</span>
                <span class="notif-badge <?= $assignedCount > 0 ? '' : 'hidden' ?>" id="navNotifBadge"><?= $assignedCount ?></span>
            </button>
            <span class="action-pill-btn" id="orderPollingStatus" aria-live="polite" title="Checks the AgriFeeds database for rider delivery jobs every three seconds">Order polling: starting</span>

            <button type="button" class="nav-menu-btn" id="driverMenuToggle" aria-label="Open rider profile menu" aria-expanded="false"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$driver['full_name'], 0, 1, 'UTF-8'), 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></button>
            <!-- Sign Out -->
            <a href="driver_dashboard.php?logout=1" class="action-pill-btn" title="End your delivery shift">
                <span>End shift</span>
            </a>
        </div>
    </div>
</nav>
<aside class="driver-side-menu" id="driverSideMenu" aria-label="Rider account details" aria-hidden="true">
    <div class="driver-menu-profile">
        <div class="driver-menu-avatar" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$driver['full_name'], 0, 1, 'UTF-8'), 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="driver-menu-details">
            <div class="driver-menu-name"><?= htmlspecialchars($driver['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
            <div class="driver-menu-contact"><?= htmlspecialchars($driver['email'] ?: ($driver['phone'] ?: 'AgriFeeds delivery rider'), ENT_QUOTES, 'UTF-8') ?></div>
            <?php if (!empty($driver['email']) && !empty($driver['phone'])): ?>
                <div class="driver-menu-contact"><?= htmlspecialchars($driver['phone'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
        </div>
        <button type="button" class="driver-menu-view-profile" data-open-dialog="profileDialog">View Profile</button>
    </div>
</aside>

<!-- Main Workspace -->
<main class="main-container">

    <!-- Metrics Bar -->
    <section class="metrics-grid" aria-label="Today's Delivery Stats">
        <div class="metric-card">
            <div class="metric-info">
                <p>New Requests</p>
                <h3 id="statAssignedCount"><?= $assignedCount ?></h3>
            </div>
            <div class="metric-icon orange">🚨</div>
        </div>
        <div class="metric-card">
            <div class="metric-info">
                <p>Active Stops</p>
                <h3 id="statActiveCount"><?= count($deliveries) ?></h3>
            </div>
            <div class="metric-icon blue">📦</div>
        </div>
        <div class="metric-card">
            <div class="metric-info">
                <p>Delivered Today</p>
                <h3 id="statCompletedCount"><?= $completedToday ?></h3>
            </div>
            <div class="metric-icon green">✅</div>
        </div>
        <div class="metric-card">
            <div class="metric-info">
                <p>Driver / Vehicle</p>
                <h3 id="driverVehicleSummary" style="font-size:1.05rem; line-height:1.2;"><?= htmlspecialchars($driver['vehicle_type'] ?: 'Rider') ?></h3>
            </div>
            <div class="metric-icon emerald">🛵</div>
        </div>
    </section>

    <!-- Workspace 2-Column Grid -->
    <div class="workspace-grid">

        <!-- Column 1: Map Panel -->
        <section class="panel-card" aria-label="Live GPS Map">
            <div class="map-header">
                <h2><span>📍</span> Live Delivery Route Map</h2>
                <div style="font-size:0.75rem; color:var(--text-muted);">
                    Rider: <strong><?= htmlspecialchars($driver['full_name']) ?></strong>
                </div>
            </div>
            <div id="liveMap"></div>
            <div class="map-caption-row">
                <span>Map © OpenStreetMap contributors</span>
                <span id="gpsAccuracyText">GPS is ready. Press "Start Sharing GPS".</span>
            </div>
        </section>

        <!-- Column 2: Stops & Deliveries -->
        <aside class="panel-card" aria-label="Stops List">
            <div class="stops-header">
                <h2><span id="deliveryPanelTitle">My Deliveries</span> <span id="deliveryBadgeCount" style="color:var(--accent); font-weight:800;">(<?= count($deliveries) ?>)</span></h2>
                <div style="display:flex; gap:6px;">
                    <button type="button" class="action-pill-btn active" id="tabActiveStops" onclick="showTab('stops')">Active Stops</button>
                    <button type="button" class="action-pill-btn" id="tabHistory" onclick="showTab('history')">History</button>
                    <button type="button" class="action-pill-btn" id="tabWallet" onclick="showTab('wallet')">Delivery Wallet</button>
                    <button type="button" class="action-pill-btn" data-open-dialog="supportDialog">Support</button>
                    <button type="button" class="action-pill-btn" data-open-dialog="diagnosticsDialog">Diagnostics</button>
                </div>
            </div>

            <!-- GPS Controls -->
            <div class="controls-row">
                <button type="button" class="btn-gps-start" id="startSharing">
                    <span>📡</span> Start Sharing GPS
                </button>
                <button type="button" class="btn-gps-stop" id="stopSharing" disabled>
                    Stop
                </button>
            </div>

            <div class="share-status-box" id="shareStatus">
                <span>📡</span> <span id="statusMessage">Location sharing is off. Go online and start GPS when ready.</span>
            </div>

            <!-- Stops View -->
            <div id="stopsViewWrapper">
                <?php if (empty($deliveries)): ?>
                    <div class="empty-stops-box" id="emptyStopsPlaceholder">
                        <span class="icon">🛵</span>
                        <h4>Waiting for customer orders</h4>
                        <p>New delivery offers alert every approved rider. Accept an offer to claim it.</p>
                    </div>
                <?php endif; ?>

                <div class="stops-list" id="stopsListContainer">
                    <?php foreach ($deliveries as $index => $delivery):
                        $orderId = (int)$delivery['id'];
                        $isAssigned = $delivery['delivery_status'] === 'assigned';
                        $workflowActions = [
                            'accepted' => ['order_confirmed', 'Confirm Arrival at Store'],
                            'order_confirmed' => ['preparing_order', 'Preparing Order'],
                            'preparing_order' => ['ready_for_pickup', 'Ready for Pickup'],
                            'ready_for_pickup' => ['picked_up', 'Confirm Pickup'],
                            'picked_up' => ['out_for_delivery', 'Out for Delivery'],
                            'out_for_delivery' => ['delivered', 'Confirm Delivery'],
                        ];
                        $nextWorkflowAction = $workflowActions[$delivery['delivery_status']] ?? null;
                        $statusLabels = [
                            'assigned' => 'Assigned',
                            'accepted' => 'Accepted',
                            'order_confirmed' => 'Order Confirmed',
                            'preparing_order' => 'Preparing Order',
                            'ready_for_pickup' => 'Ready for Pickup',
                            'picked_up' => 'Picked Up',
                            'out_for_delivery' => 'Out for Delivery',
                        ];
                        
                        $lat = $delivery['delivery_latitude'] !== null ? (float)$delivery['delivery_latitude'] : null;
                        $lng = $delivery['delivery_longitude'] !== null ? (float)$delivery['delivery_longitude'] : null;
                        
                        $googleMapsUrl = '';
                        if ($lat && $lng) {
                            $googleMapsUrl = "https://www.google.com/maps/dir/?api=1&destination={$lat},{$lng}";
                        } elseif (!empty($delivery['delivery_address'])) {
                            $googleMapsUrl = "https://www.google.com/maps/search/?api=1&query=" . rawurlencode($delivery['delivery_address']);
                        }
                    ?>
                        <article class="delivery-card status-<?= htmlspecialchars($delivery['delivery_status']) ?>" id="delivery-<?= $orderId ?>">
                            <div class="card-topline">
                                <span class="order-seq-badge">JOB #<?= $orderId ?> · Stop <?= $index + 1 ?></span>
                                <span class="status-chip <?= htmlspecialchars($delivery['delivery_status']) ?>" data-stop-status="<?= $orderId ?>">
                                    <?= htmlspecialchars($statusLabels[$delivery['delivery_status']] ?? ucfirst(str_replace('_', ' ', $delivery['delivery_status']))) ?>
                                </span>
                            </div>
                            <div class="order-status-updated" data-stop-updated="<?= $orderId ?>">Last update: <?= htmlspecialchars($delivery['updated_at'] ? date('M j, Y g:i A', strtotime($delivery['updated_at'])) : date('M j, Y g:i A', strtotime($delivery['created_at']))) ?></div>

                            <div class="order-product-name"><?= htmlspecialchars($delivery['product_name']) ?></div>
                            <div class="order-meta-row">
                                <span>📦 <?= (int)$delivery['quantity'] ?> item(s)</span>
                                <?php if (!empty($delivery['total_amount'])): ?>
                                    <span class="order-price-badge">₱<?= number_format((float)$delivery['total_amount'], 2) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($delivery['payment_mode'])): ?>
                                    <span>· <?= htmlspecialchars($delivery['payment_mode']) ?></span>
                                <?php endif; ?>
                                <?php if ($delivery['cash_due_amount'] > 0): ?>
                                    <span>· Cash to collect: ₱<?= number_format((float)$delivery['cash_due_amount'], 2) ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="address-box-grid">
                                <div class="address-box">
                                    <div class="address-label">Pickup store / partner</div>
                                    <div class="address-name"><?= htmlspecialchars($delivery['pickup_partner'] ?: 'AgriFeeds Inventory') ?></div>
                                    <div class="address-text"><?= htmlspecialchars($delivery['pickup_address'] ?: 'Collect from store dispatch counter.') ?></div>
                                    <?php if (!empty($delivery['pickup_phone'])): ?>
                                        <a href="tel:<?= htmlspecialchars($delivery['pickup_phone']) ?>" class="tel-link">
                                            📞 Call Store (<?= htmlspecialchars($delivery['pickup_phone']) ?>)
                                        </a>
                                    <?php endif; ?>
                                </div>

                                <div class="address-box">
                                    <div class="address-label">Customer drop-off</div>
                                    <div class="address-name"><?= htmlspecialchars($delivery['customer_name'] ?: 'Customer') ?></div>
                                    <div class="address-text"><?= htmlspecialchars($delivery['delivery_address'] ?: 'Customer address on record') ?></div>
                                    <?php if (!empty($delivery['customer_phone'])): ?>
                                        <a href="tel:<?= htmlspecialchars($delivery['customer_phone']) ?>" class="tel-link">
                                            📞 Call Customer (<?= htmlspecialchars($delivery['customer_phone']) ?>)
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="card-actions">
                                <?php if ($googleMapsUrl): ?>
                                    <a href="<?= htmlspecialchars($googleMapsUrl) ?>" target="_blank" rel="noopener" class="btn-navigate">
                                        🗺️ Google Maps
                                    </a>
                                <?php endif; ?>

                                <?php if ($isAssigned): ?>
                                    <button type="button" class="btn-accept-order" data-accept-delivery="<?= $orderId ?>" onclick="acceptDelivery(this)">
                                        ⚡ Accept Job
                                    </button>
                                <?php endif; ?>

                                <?php if ($nextWorkflowAction): ?>
                                    <button type="button" class="btn-workflow-order" data-workflow-order="<?= $orderId ?>" data-next-status="<?= htmlspecialchars($nextWorkflowAction[0]) ?>" onclick="advanceDelivery(this)">
                                        <?= htmlspecialchars($nextWorkflowAction[1]) ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- History View (Hidden by default) -->
            <div id="historyViewWrapper" style="display:none;">
                <div class="history-toolbar">
                    <h3>All job history</h3>
                    <button type="button" class="action-pill-btn" onclick="loadDeliveryHistory()">↻ Refresh</button>
                </div>
                <p class="wallet-panel-intro">Includes jobs assigned to you, accepted, out for delivery, and delivered.</p>
                <div class="history-summary-grid" aria-label="Completed job counts">
                    <div class="history-stat"><div class="history-stat-label">Today</div><div class="history-stat-value" id="historyToday">0</div></div>
                    <div class="history-stat"><div class="history-stat-label">Yesterday</div><div class="history-stat-value" id="historyYesterday">0</div></div>
                    <div class="history-stat"><div class="history-stat-label">This week</div><div class="history-stat-value" id="historyThisWeek">0</div></div>
                    <div class="history-stat"><div class="history-stat-label">Last week</div><div class="history-stat-value" id="historyLastWeek">0</div></div>
                    <div class="history-stat"><div class="history-stat-label">This month</div><div class="history-stat-value" id="historyThisMonth">0</div></div>
                    <div class="history-stat"><div class="history-stat-label">Last month</div><div class="history-stat-value" id="historyLastMonth">0</div></div>
                </div>
                <div class="stops-list" id="historyListContainer">
                    <div style="text-align:center; padding:20px; color:var(--text-muted);">
                        Loading completed orders…
                    </div>
                </div>
            </div>

            <div id="walletViewWrapper" style="display:none;">
                <div class="wallet-panel-intro">Review delivery activity and customer order values recorded for your completed jobs.</div>
                <div class="wallet-balance-card">
                    <div class="wallet-balance-label">Rider wallet balance</div>
                    <div class="wallet-balance-value">Not available</div>
                    <div class="wallet-balance-note">Payout and wallet transactions are not tracked in this version.</div>
                </div>
                <div class="wallet-summary-grid" style="margin-top:12px;">
                    <div class="wallet-stat">
                        <div class="wallet-stat-label">Completed jobs</div>
                        <div class="wallet-stat-value" id="walletTotalJobs">0</div>
                    </div>
                    <div class="wallet-stat">
                        <div class="wallet-stat-label">Delivered order value</div>
                        <div class="wallet-stat-value" id="walletOrderValue">₱0.00</div>
                    </div>
                </div>
                <div class="wallet-disclaimer"><strong>Not rider earnings:</strong> Delivered order value is the value of customers' orders, not your pay, wallet balance, or payout. AgriFeeds has not configured rider rates or wallet transactions yet.</div>
                <div class="history-toolbar">
                    <h3 class="wallet-section-title">Recent completed jobs</h3>
                    <button type="button" class="action-pill-btn" onclick="loadDeliveryHistory()">↻ Refresh</button>
                </div>
                <div class="wallet-transaction-list" id="walletTransactionList">
                    <div style="text-align:center;padding:16px;color:var(--text-muted);font-size:.76rem;">Loading delivery activity…</div>
                </div>
            </div>

        </aside>

    </div>
</main>

<dialog class="workspace-dialog" id="profileDialog" aria-labelledby="profileDialogTitle">
    <div class="workspace-dialog-header">
        <h2 id="profileDialogTitle">Rider profile</h2>
        <button type="button" class="workspace-dialog-close" data-close-dialog aria-label="Close profile">×</button>
    </div>
    <div class="workspace-dialog-body">
        <form id="driverProfileForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="update_profile">
            <div class="profile-fields">
                <div class="profile-field">
                    <span class="profile-field-label">Full name</span>
                    <output><?= htmlspecialchars($driver['full_name'], ENT_QUOTES, 'UTF-8') ?></output>
                </div>
                <div class="profile-field">
                    <span class="profile-field-label">Customer contact number</span>
                    <output><?= htmlspecialchars($driver['phone'] ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></output>
                </div>
                <div class="profile-field">
                    <span class="profile-field-label">Email</span>
                    <output><?= htmlspecialchars($driver['email'] ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></output>
                </div>
                <div class="profile-field">
                    <span class="profile-field-label">Address</span>
                    <output><?= htmlspecialchars($driver['address'] ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></output>
                </div>
                <div class="profile-field full">
                    <label for="profileVehicleType">Vehicle type</label>
                    <select id="profileVehicleType" name="vehicle_type" required>
                        <option value="" disabled <?= empty($driver['vehicle_type']) ? 'selected' : '' ?>>Select vehicle type</option>
                        <?php foreach ($allowedVehicleTypes as $vehicleType): ?>
                            <option value="<?= htmlspecialchars($vehicleType, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp((string)$driver['vehicle_type'], $vehicleType) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($vehicleType, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p class="wallet-disclaimer" style="margin-bottom:0;">Vehicle plate numbers are not displayed in this app version. Your name, phone number, and vehicle type may be shown to customers assigned to your delivery.</p>
            <div class="profile-save-row">
                <button type="submit" class="profile-save-btn" id="profileSaveButton">Save vehicle type</button>
            </div>
            <p class="profile-save-message" id="profileSaveMessage" role="status" aria-live="polite"></p>
        </form>
    </div>
</dialog>

<dialog class="workspace-dialog" id="supportDialog" aria-labelledby="supportDialogTitle">
    <div class="workspace-dialog-header">
        <h2 id="supportDialogTitle">Rider support</h2>
        <button type="button" class="workspace-dialog-close" data-close-dialog aria-label="Close support">×</button>
    </div>
    <div class="workspace-dialog-body">
        <p class="support-copy">For an active delivery, contact the pickup store or customer using the phone links on the job card. For account or delivery issues, contact AgriFeeds support and include the job number if available.</p>
        <a class="support-contact-link" href="mailto:hello@agrifeedsdigital.com?subject=AgriFeeds%20rider%20support">Email AgriFeeds support</a>
    </div>
</dialog>

<dialog class="workspace-dialog" id="diagnosticsDialog" aria-labelledby="diagnosticsDialogTitle">
    <div class="workspace-dialog-header">
        <h2 id="diagnosticsDialogTitle">Rider diagnostics</h2>
        <button type="button" class="workspace-dialog-close" data-close-dialog aria-label="Close diagnostics">×</button>
    </div>
    <div class="workspace-dialog-body">
        <div class="diagnostic-list" id="diagnosticList" aria-live="polite"></div>
        <div class="profile-save-row">
            <button type="button" class="profile-save-btn" id="refreshDiagnostics">Run checks again</button>
        </div>
    </div>
</dialog>

<!-- Incoming Order Notification Modal -->
<div class="order-alert-overlay" id="orderAlertModal">
    <div class="order-alert-modal">
        <div class="alert-header">
            <div class="alert-header-title">
                <span class="alert-bell-anim">🔔</span>
                <div>
                    <h3>NEW CUSTOMER ORDER RECEIVED!</h3>
                    <p>New delivery offer · First rider to accept gets it</p>
                </div>
            </div>
            <button type="button" class="alert-close-btn" onclick="closeOrderModal()">&times;</button>
        </div>
        <div class="alert-body">
            <div class="alert-order-summary">
                <div class="alert-order-title" id="alertModalTitle">Order #</div>
                <div class="alert-order-tags">
                    <span id="alertModalQty">0 items</span>
                    <span>·</span>
                    <span id="alertModalAmount">₱0.00</span>
                    <span>·</span>
                    <span id="alertModalPayment">COD</span>
                </div>
            </div>

            <div class="alert-detail-row">
                <div class="alert-detail-item">
                    <div class="alert-icon-circle">🏪</div>
                    <div>
                        <strong>Pickup Point</strong>
                        <span id="alertModalPickup">Store</span>
                    </div>
                </div>
                <div class="alert-detail-item">
                    <div class="alert-icon-circle">👤</div>
                    <div>
                        <strong>Customer Name & Address</strong>
                        <span id="alertModalCustomer">Customer details</span>
                    </div>
                </div>
            </div>

            <div class="alert-actions">
                <button type="button" class="btn-modal-dismiss" onclick="closeOrderModal()">Review later</button>
                <button type="button" class="btn-modal-accept" id="btnAlertModalAccept" onclick="acceptModalOrder()">⚡ Accept Job Now</button>
            </div>
        </div>
    </div>
</div>

<!-- Floating Toast Container -->
<div class="toast-container" id="toastContainer"></div>

<!-- Notification History Drawer -->
<div class="drawer-overlay" id="notifDrawerOverlay" onclick="if(event.target===this) toggleNotifDrawer(false)">
    <div class="drawer-panel">
        <div class="drawer-header">
            <h3>Notifications History</h3>
            <button type="button" class="alert-close-btn" style="color:var(--text-main);" onclick="toggleNotifDrawer(false)">&times;</button>
        </div>
        <div class="drawer-content" id="notifHistoryList">
            <div style="text-align:center; padding:20px; color:var(--text-muted); font-size:0.8rem;">
                No recent notifications
            </div>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script>
const csrfToken = <?= json_encode($csrfToken) ?>;
const initialDriverLocation = <?= json_encode($driver['last_latitude'] !== null && $driver['last_longitude'] !== null ? [(float)$driver['last_latitude'], (float)$driver['last_longitude']] : null) ?>;
const initialDeliveries = <?= json_encode(array_map(static function ($d) {
    return [
        'id' => (int)$d['id'],
        'name' => $d['product_name'],
        'address' => $d['delivery_address'] ?? '',
        'latitude' => $d['delivery_latitude'] !== null ? (float)$d['delivery_latitude'] : null,
        'longitude' => $d['delivery_longitude'] !== null ? (float)$d['delivery_longitude'] : null,
        'status' => $d['delivery_status'],
    ];
}, $deliveries), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

/* ========================================================
   AUDIO & NOTIFICATION SYSTEM
   ======================================================== */
let audioCtx = null;
let soundEnabled = localStorage.getItem('driver_sound_enabled') !== 'false';
let currentPendingModalOrderId = null;
const knownOrderIds = new Set(initialDeliveries.map(delivery => delivery.id));
let storedNotifiedOrderIds = [];
try {
    const storedValue = JSON.parse(sessionStorage.getItem('driver_notified_order_ids') || '[]');
    if (Array.isArray(storedValue)) storedNotifiedOrderIds = storedValue.map(Number).filter(Number.isSafeInteger);
} catch (error) {
    console.warn('Could not restore rider notification history for this session.', error);
}
const notifiedOrderIds = new Set([...knownOrderIds, ...storedNotifiedOrderIds]);

function rememberOrderNotification(orderId) {
    notifiedOrderIds.add(orderId);
    try {
        sessionStorage.setItem('driver_notified_order_ids', JSON.stringify(Array.from(notifiedOrderIds).slice(-200)));
    } catch (error) {
        console.warn('Could not persist rider notification history for this session.', error);
    }
}
const notificationHistory = [];
const acceptingOrderIds = new Set();
let pollingActive = false;
let pollInProgress = false;
let pollLastSuccessAt = null;
let pollLastError = '';
let pollAvailable = false;

function getAudioContext() {
    if (!audioCtx) {
        const AudioContext = window.AudioContext || window.webkitAudioContext;
        if (AudioContext) audioCtx = new AudioContext();
    }
    if (audioCtx && audioCtx.state === 'suspended') {
        audioCtx.resume();
    }
    return audioCtx;
}

// Synthesized 4-tone melodic chime for incoming orders
function playOrderChime() {
    if (!soundEnabled) return;
    try {
        const ctx = getAudioContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        // Notes: E5 (659Hz), G#5 (830Hz), B5 (987Hz), high E6 (1318Hz)
        const notes = [
            { f: 659.25, t: 0.00, d: 0.16 },
            { f: 830.61, t: 0.12, d: 0.16 },
            { f: 987.77, t: 0.24, d: 0.20 },
            { f: 1318.51, t: 0.38, d: 0.45 }
        ];
        notes.forEach(n => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(n.f, now + n.t);
            gain.gain.setValueAtTime(0.0001, now + n.t);
            gain.gain.linearRampToValueAtTime(0.4, now + n.t + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + n.t + n.d);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + n.t);
            osc.stop(now + n.t + n.d + 0.05);
        });
    } catch (e) {
        console.warn('Audio chime error:', e);
    }
}

// Request Desktop/Browser notification permission
function requestNotificationPermission() {
    if ('Notification' in window && Notification.permission === 'default') {
        Notification.requestPermission();
    }
}

// Trigger Haptic Vibration on phones
function triggerVibration() {
    if ('vibrate' in navigator) {
        navigator.vibrate([250, 100, 250, 100, 400]);
    }
}

// Desktop Push notification
function showDesktopNotification(order) {
    if ('Notification' in window && Notification.permission === 'granted') {
        try {
            const n = new Notification('🚨 New Customer Order Received! #' + order.id, {
                body: (order.customer_name || 'Customer') + ' · ' + (order.product_name || 'Items') + ' (' + order.quantity + ' pcs)\nPickup: ' + (order.pickup_partner || 'Store'),
                icon: 'img/agrifeeds-logo.png',
                tag: 'order-' + order.id,
                vibrate: [250, 100, 250, 100, 400]
            });
            n.onclick = function() {
                window.focus();
                const card = document.getElementById('delivery-' + order.id);
                if (card) {
                    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    card.classList.add('order-highlight-pulse');
                }
                n.close();
            };
        } catch (e) {
            console.warn(e);
        }
    }
}

// Sound toggle button
const btnToggleSound = document.getElementById('btnToggleSound');
const soundIcon = document.getElementById('soundIcon');
const soundLabel = document.getElementById('soundLabel');

function updateSoundUI() {
    if (soundEnabled) {
        soundIcon.textContent = '🔔';
        soundLabel.textContent = 'Sound ON';
        btnToggleSound.classList.add('active');
    } else {
        soundIcon.textContent = '🔕';
        soundLabel.textContent = 'Muted';
        btnToggleSound.classList.remove('active');
    }
}
updateSoundUI();

btnToggleSound.addEventListener('click', () => {
    soundEnabled = !soundEnabled;
    localStorage.setItem('driver_sound_enabled', soundEnabled ? 'true' : 'false');
    updateSoundUI();
    if (soundEnabled) playOrderChime();
});

// Test order notification button
function testOrderNotification() {
    requestNotificationPermission();
    playOrderChime();
    triggerVibration();
    showToastNotification('🔔 Test Notification: Order chime and sound are working properly!');
}

/* ========================================================
   NOTIFY WHEN DRIVER RECEIVES AN ORDER
   ======================================================== */
function notifyNewOrderReceived(order) {
    // 1. Play synthesized audio chime
    playOrderChime();

    // 2. Mobile vibration
    triggerVibration();

    // 3. Desktop/browser notification
    showDesktopNotification(order);

    // 4. Update Badge
    updateAssignedCounter();

    // 5. Open Alert Modal
    currentPendingModalOrderId = Number(order.id);
    document.getElementById('alertModalTitle').textContent = (order.product_name || 'Delivery Order') + ' · Order #' + order.id;
    document.getElementById('alertModalQty').textContent = (order.quantity || 1) + ' item(s)';
    const hasCashOnDeliveryBalance = false;
    document.getElementById('alertModalAmount').textContent = order.total_amount ? '₱' + Number(order.total_amount).toFixed(2) : (order.price ? '₱' + Number(order.price).toFixed(2) : 'COD');
    document.getElementById('alertModalPayment').textContent = order.payment_mode || 'Cash on Delivery';
    document.getElementById('alertModalPickup').textContent = (order.pickup_partner || 'AgriFeeds Inventory') + (order.pickup_address ? ' — ' + order.pickup_address : '');
    document.getElementById('alertModalCustomer').textContent = (order.customer_name || 'Customer') + ' — ' + (order.delivery_address || 'Address provided on file') + (order.customer_phone ? ' (📞 ' + order.customer_phone + ')' : '');
    document.getElementById('orderAlertModal').classList.add('show');

    // 6. Repeat chime + flash tab title until dismissed
    startAlertRepeat();

    // 7. Show Toast
    showToastNotification('🚨 New order #' + order.id + ' from ' + (order.customer_name || 'Customer'));

    // 8. Add to History Drawer
    notificationHistory.unshift({
        id: order.id,
        title: 'New order #' + order.id + ' received',
        desc: (order.customer_name || 'Customer') + ' · ' + (order.product_name || 'Order'),
        time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
    });
    renderNotificationHistory();
}

/* ========================================================
   ORDER ALERT MODAL CONTROLS
   ======================================================== */
let _chimeRepeatInterval = null;
let _titleFlashInterval = null;
const _origTitle = document.title;

function startAlertRepeat() {
    // Repeat chime every 8 seconds while modal is visible
    if (_chimeRepeatInterval) clearInterval(_chimeRepeatInterval);
    _chimeRepeatInterval = setInterval(() => {
        if (document.getElementById('orderAlertModal').classList.contains('show')) {
            playOrderChime();
            triggerVibration();
        } else {
            stopAlertRepeat();
        }
    }, 8000);
    // Flash document title
    if (_titleFlashInterval) clearInterval(_titleFlashInterval);
    let _titleFlip = false;
    _titleFlashInterval = setInterval(() => {
        if (document.getElementById('orderAlertModal').classList.contains('show')) {
            document.title = _titleFlip ? '🚨 NEW ORDER!' : _origTitle;
            _titleFlip = !_titleFlip;
        } else {
            stopAlertRepeat();
        }
    }, 1200);
}

function stopAlertRepeat() {
    if (_chimeRepeatInterval) { clearInterval(_chimeRepeatInterval); _chimeRepeatInterval = null; }
    if (_titleFlashInterval) { clearInterval(_titleFlashInterval); _titleFlashInterval = null; }
    document.title = _origTitle;
}

function closeOrderModal() {
    document.getElementById('orderAlertModal').classList.remove('show');
    currentPendingModalOrderId = null;
    stopAlertRepeat();
}

function acceptModalOrder() {
    if (!currentPendingModalOrderId) return;
    const btn = document.querySelector('[data-accept-delivery="' + currentPendingModalOrderId + '"]');
    closeOrderModal();
    if (btn) acceptDelivery(btn);
}

function showToastNotification(message) {
    const toast = document.createElement('div');
    toast.className = 'order-toast';
    toast.innerHTML = '<span>' + message + '</span><button type="button" style="background:transparent;border:0;color:#fff;cursor:pointer;font-size:1.1rem;" onclick="this.parentElement.remove()">&times;</button>';
    document.getElementById('toastContainer').appendChild(toast);
    setTimeout(() => toast.classList.add('show'), 10);
    setTimeout(() => {
        toast.classList.remove('show');
        setTimeout(() => toast.remove(), 350);
    }, 6000);
}

// Notification Drawer Toggle
const btnOpenNotifs = document.getElementById('btnOpenNotifs');
const notifDrawerOverlay = document.getElementById('notifDrawerOverlay');

btnOpenNotifs.addEventListener('click', () => toggleNotifDrawer(true));
function toggleNotifDrawer(open) {
    if (open) notifDrawerOverlay.classList.add('open');
    else notifDrawerOverlay.classList.remove('open');
}

function renderNotificationHistory() {
    const list = document.getElementById('notifHistoryList');
    if (!notificationHistory.length) {
        list.innerHTML = '<div style="text-align:center; padding:20px; color:var(--text-muted); font-size:0.8rem;">No recent notifications</div>';
        return;
    }
    list.innerHTML = notificationHistory.map(item => `
        <div class="notif-history-item">
            <strong>${item.title}</strong>
            <p style="margin:2px 0 4px; color:#475569;">${item.desc}</p>
            <span>⏰ ${item.time}</span>
        </div>
    `).join('');
}

/* ========================================================
   MAP & ROUTING INITIALIZATION
   ======================================================== */
const map = L.map('liveMap', { zoomControl: true }).setView(initialDriverLocation || [7.05, 125.60], initialDriverLocation ? 15 : 12);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap'
}).addTo(map);

let riderMarker = null;
const destinationMarkers = [];
const riderIcon = L.divIcon({ className: '', html: '<div class="rider-marker"></div>', iconSize: [22, 22], iconAnchor: [11, 11] });
if (initialDriverLocation) riderMarker = L.marker(initialDriverLocation, { icon: riderIcon }).addTo(map).bindPopup('Your shared rider location');

initialDeliveries.forEach(delivery => {
    if (delivery.latitude === null || delivery.longitude === null) return;
    const marker = L.marker([delivery.latitude, delivery.longitude]).addTo(map).bindPopup('Delivery destination · Order #' + delivery.id);
    destinationMarkers.push({ id: delivery.id, marker });
});
fitMapBounds();

function fitMapBounds() {
    const routeMarkers = destinationMarkers.map(item => item.marker);
    if (riderMarker) routeMarkers.push(riderMarker);
    if (routeMarkers.length > 1) {
        map.fitBounds(L.featureGroup(routeMarkers).getBounds().pad(0.2), { maxZoom: 15 });
    } else if (routeMarkers.length === 1) {
        map.setView(routeMarkers[0].getLatLng(), 15);
    }
}

/* ========================================================
   GPS LIVE SHARING
   ======================================================== */
const startButton = document.getElementById('startSharing');
const stopButton = document.getElementById('stopSharing');
const statusMessage = document.getElementById('statusMessage');
const gpsAccuracyText = document.getElementById('gpsAccuracyText');
let watchId = null;
let lastSentAt = 0;
let sending = false;

async function saveLocation(position) {
    if (sending || Date.now() - lastSentAt < 4000) return;
    sending = true;
    lastSentAt = Date.now();
    const form = new FormData();
    form.append('csrf_token', csrfToken);
    form.append('action', 'update_location');
    form.append('latitude', position.coords.latitude);
    form.append('longitude', position.coords.longitude);
    const accuracy = Number(position.coords.accuracy);
    const hasValidAccuracy = Number.isFinite(accuracy) && accuracy >= 0 && accuracy <= 10000;
    if (hasValidAccuracy) form.append('accuracy', accuracy);
    try {
        const response = await fetch('driver_location_api.php', { method: 'POST', body: form, credentials: 'same-origin' });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Location update failed.');
        const point = [position.coords.latitude, position.coords.longitude];
        if (!riderMarker) riderMarker = L.marker(point, { icon: riderIcon }).addTo(map);
        else riderMarker.setLatLng(point);
        
        const accuracyMessage = result.accuracy_meters === null
            ? 'Accuracy unavailable'
            : 'Accuracy: ~' + Math.round(result.accuracy_meters) + 'm';
        statusMessage.textContent = 'Sharing live GPS · ' + accuracyMessage + ' · Active';
        gpsAccuracyText.textContent = 'GPS Live · Last updated: ' + new Date().toLocaleTimeString();

    } catch (error) {
        statusMessage.textContent = error.message || 'Unable to update GPS.';
    } finally {
        sending = false;
    }
}

startButton.addEventListener('click', () => {
    requestNotificationPermission();
    getAudioContext();
    if (!navigator.geolocation) {
        statusMessage.textContent = 'GPS is not supported in this browser.';
        return;
    }
    startButton.disabled = true;
    statusMessage.textContent = 'Requesting GPS access…';
    watchId = navigator.geolocation.watchPosition(saveLocation, error => {
        const message = error.code === error.PERMISSION_DENIED
            ? 'Location permission denied. Please allow location access in your browser.'
            : 'Unable to acquire GPS signal. Check your phone settings.';
        stopSharing(message);
    }, { enableHighAccuracy: true, maximumAge: 3000, timeout: 20000 });
    stopButton.disabled = false;
});

function stopSharing(message = 'Location sharing is paused.') {
    if (watchId !== null && navigator.geolocation) navigator.geolocation.clearWatch(watchId);
    watchId = null;
    startButton.disabled = false;
    stopButton.disabled = true;
    statusMessage.textContent = message;
    gpsAccuracyText.textContent = 'GPS Paused.';
}
stopButton.addEventListener('click', () => stopSharing());

/* ========================================================
   ORDER ACTIONS
   ======================================================== */
const workflowActions = {
    accepted: ['order_confirmed', 'Confirm Arrival at Store'],
    order_confirmed: ['preparing_order', 'Preparing Order'],
    preparing_order: ['ready_for_pickup', 'Ready for Pickup'],
    ready_for_pickup: ['picked_up', 'Confirm Pickup'],
    picked_up: ['out_for_delivery', 'Out for Delivery'],
    out_for_delivery: ['delivered', 'Confirm Delivery']
};
const workflowStatusLabels = {
    assigned: 'Assigned',
    accepted: 'Accepted',
    order_confirmed: 'Order Confirmed',
    preparing_order: 'Preparing Order',
    ready_for_pickup: 'Ready for Pickup',
    picked_up: 'Picked Up',
    out_for_delivery: 'Out for Delivery',
    delivered: 'Delivered'
};

function renderWorkflowAction(card, status, orderId) {
    if (!card) return;
    const actions = card.querySelector('.card-actions');
    if (!actions) return;
    const oldButton = actions.querySelector('[data-workflow-order]');
    if (oldButton) oldButton.remove();
    const nextAction = workflowActions[status];
    if (!nextAction) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn-workflow-order';
    button.dataset.workflowOrder = String(orderId);
    button.dataset.nextStatus = nextAction[0];
    button.textContent = nextAction[1];
    button.addEventListener('click', () => advanceDelivery(button));
    actions.appendChild(button);
}

async function prepareDeliveryProof(file) {
    const maxBytes = 5 * 1024 * 1024;
    if (!file.type.startsWith('image/')) {
        throw new Error('That file type is not supported. Choose a photo (JPG, PNG, GIF, WebP, AVIF, BMP, or ICO).');
    }

    let image;
    try {
        if (typeof createImageBitmap === 'function') {
            image = await createImageBitmap(file);
        } else {
            image = await new Promise((resolve, reject) => {
                const imageElement = new Image();
                const objectUrl = URL.createObjectURL(file);
                imageElement.onload = () => {
                    URL.revokeObjectURL(objectUrl);
                    resolve(imageElement);
                };
                imageElement.onerror = () => {
                    URL.revokeObjectURL(objectUrl);
                    reject(new Error('Unable to read this photo.'));
                };
                imageElement.src = objectUrl;
            });
        }
    } catch (error) {
        throw new Error('Unable to prepare this photo. Choose a JPG, PNG, or WebP image and try again.');
    }

    const scale = Math.min(1, 1600 / Math.max(image.width, image.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(image.width * scale));
    canvas.height = Math.max(1, Math.round(image.height * scale));
    const context = canvas.getContext('2d');
    if (!context) throw new Error('Unable to prepare this photo. Please try another image.');
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    if (typeof image.close === 'function') image.close();

    for (const quality of [0.8, 0.72, 0.64, 0.56]) {
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
        if (blob && blob.size <= maxBytes) {
            return new File([blob], 'delivery-proof.jpg', { type: 'image/jpeg', lastModified: Date.now() });
        }
    }
    throw new Error('This photo is still over 5 MB after compression. Choose a smaller photo.');
}

function formatStatusUpdateTime(value) {
    const date = value ? new Date(value) : new Date();
    return Number.isNaN(date.getTime()) ? new Date().toLocaleString() : date.toLocaleString();
}

async function acceptDelivery(button) {
    const orderId = Number(button.dataset.acceptDelivery);
    if (!orderId || acceptingOrderIds.has(orderId)) return;
    acceptingOrderIds.add(orderId);
    button.disabled = true;
    button.textContent = 'Accepting job…';
    const form = new FormData();
    form.append('csrf_token', csrfToken);
    form.append('action', 'accept_order');
    form.append('order_id', orderId);
    try {
        const response = await fetch('driver_location_api.php', { method: 'POST', body: form, credentials: 'same-origin' });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Unable to accept this order.');
        
        const card = document.getElementById('delivery-' + orderId);
        if (card) {
            card.dataset.broadcastOffer = 'false';
            card.classList.remove('status-pending', 'status-assigned');
            card.classList.add('status-accepted');
            const chip = card.querySelector('[data-stop-status]');
            if (chip) {
                chip.textContent = 'Accepted';
                chip.className = 'status-chip accepted';
            }
            button.remove();
            card.querySelector('[data-stop-updated]')?.replaceChildren(document.createTextNode('Last update: ' + formatStatusUpdateTime(result.updated_at)));
            renderWorkflowAction(card, 'accepted', orderId);
        }
        if (currentPendingModalOrderId === orderId) closeOrderModal();
        updateAssignedCounter();
        showToastNotification('✅ Order #' + orderId + ' accepted! Proceed to pickup store.');
    } catch (error) {
        if (error.message && error.message.includes('already accepted')) {
            const lostOfferCard = document.getElementById('delivery-' + orderId);
            if (lostOfferCard) lostOfferCard.remove();
            knownOrderIds.delete(orderId);
            closeOrderModal();
            updateAssignedCounter();
            showToastNotification('Another driver accepted order #' + orderId + '.');
            return;
        }
        alert(error.message || 'Unable to accept this order.');
        button.disabled = false;
        button.textContent = '⚡ Accept Job';
    } finally {
        acceptingOrderIds.delete(orderId);
    }
}

function uploadDeliveryProof(form, onProgress) {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        request.open('POST', 'driver_location_api.php');
        request.withCredentials = true;
        request.upload.addEventListener('progress', event => {
            if (event.lengthComputable) onProgress(Math.round((event.loaded / event.total) * 100));
        });
        request.addEventListener('load', () => {
            let result;
            try {
                result = JSON.parse(request.responseText);
            } catch (error) {
                reject(new Error(request.status === 413
                    ? 'The upload is too large for the server. Choose a smaller photo.'
                    : `The server returned an unexpected response (HTTP ${request.status}). Please try again.`));
                return;
            }
            if (request.status < 200 || request.status >= 300 || !result.success) {
                reject(new Error(result.error || result.message || `Delivery could not be saved (HTTP ${request.status}).`));
                return;
            }
            resolve(result);
        });
        request.addEventListener('error', () => reject(new Error('Network connection lost. Check your connection and try again.')));
        request.addEventListener('abort', () => reject(new Error('The upload was cancelled. Please try again.')));
        request.send(form);
    });
}

function openDeliveryConfirmation(button, orderId) {
    const originalLabel = button.textContent;
    button.disabled = true;
    const overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'deliveryProofTitle');
    overlay.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(15,23,42,.58);display:flex;align-items:center;justify-content:center;padding:16px;';

    const panel = document.createElement('div');
    panel.style.cssText = 'width:min(440px,100%);background:#fff;border-radius:16px;padding:22px;box-shadow:0 24px 70px rgba(0,0,0,.25);font-family:inherit;';
    panel.innerHTML = `
        <h2 id="deliveryProofTitle" style="font-size:1.15rem;margin:0 0 8px;color:#173b2b;">Confirm delivery</h2>
        <p style="font-size:.9rem;color:#64746b;margin:0 0 14px;">Upload a clear photo of the handoff and confirm the customer received this order.</p>
        <input type="file" accept="image/*" aria-label="Proof-of-delivery photo" style="width:100%;margin-bottom:12px;">
        <img alt="Proof photo preview" style="display:none;width:100%;max-height:220px;object-fit:contain;border-radius:10px;background:#f4f6f3;margin-bottom:12px;">
        <label style="display:flex;align-items:flex-start;gap:8px;font-size:.88rem;color:#18221e;margin-bottom:12px;">
            <input type="checkbox" style="margin-top:3px;"> I confirm the customer received this order.
        </label>
        <progress max="100" value="0" style="display:none;width:100%;height:8px;margin-bottom:8px;"></progress>
        <p aria-live="polite" style="min-height:20px;font-size:.85rem;color:#64746b;margin:0 0 12px;"></p>
        <div style="display:flex;gap:10px;">
            <button type="button" style="flex:1;padding:10px;border:1px solid #d5ddd7;border-radius:9px;background:#fff;color:#173b2b;font-weight:700;">Cancel</button>
            <button type="button" disabled style="flex:1;padding:10px;border:0;border-radius:9px;background:#173b2b;color:#fff;font-weight:700;opacity:.5;">Confirm delivery</button>
        </div>`;
    overlay.appendChild(panel);
    document.body.appendChild(overlay);

    const fileInput = panel.querySelector('input[type="file"]');
    const received = panel.querySelector('input[type="checkbox"]');
    const preview = panel.querySelector('img');
    const progress = panel.querySelector('progress');
    const message = panel.querySelector('[aria-live="polite"]');
    const cancelButton = panel.querySelector('button');
    const submitButton = panel.querySelectorAll('button')[1];
    let proofFile = null;
    let previewUrl = null;
    let uploading = false;
    const updateSubmit = () => {
        submitButton.disabled = uploading || !proofFile || !received.checked;
        submitButton.style.opacity = submitButton.disabled ? '.5' : '1';
    };
    const close = () => {
        if (uploading) return;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        overlay.remove();
        button.disabled = false;
        button.textContent = originalLabel;
    };
    cancelButton.addEventListener('click', close);
    overlay.addEventListener('click', event => {
        if (event.target === overlay) close();
    });
    received.addEventListener('change', updateSubmit);
    fileInput.addEventListener('change', async () => {
        proofFile = null;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = null;
        preview.hidden = true;
        message.style.color = '#64746b';
        const selected = fileInput.files && fileInput.files[0];
        if (!selected) {
            message.textContent = 'Choose a proof photo to continue.';
            updateSubmit();
            return;
        }
        try {
            message.textContent = 'Preparing photo…';
            proofFile = await prepareDeliveryProof(selected);
            previewUrl = URL.createObjectURL(proofFile);
            preview.src = previewUrl;
            preview.hidden = false;
            preview.style.display = 'block';
            message.textContent = 'Photo ready. Confirm customer receipt to continue.';
        } catch (error) {
            proofFile = null;
            message.textContent = error.message || 'This photo could not be prepared.';
            message.style.color = '#b42318';
        }
        updateSubmit();
    });
    submitButton.addEventListener('click', async () => {
        if (!proofFile || !received.checked || uploading) return;
        uploading = true;
        updateSubmit();
        fileInput.disabled = true;
        received.disabled = true;
        cancelButton.disabled = true;
        progress.style.display = 'block';
        progress.value = 0;
        message.style.color = '#64746b';
        message.textContent = 'Uploading… 0%';
        button.textContent = 'Uploading proof…';

        const form = new FormData();
        form.append('csrf_token', csrfToken);
        form.append('action', 'update_delivery_status');
        form.append('order_id', String(orderId));
        form.append('delivery_status', 'delivered');
        form.append('delivery_confirmation', 'customer_received');
        form.append('delivery_proof', proofFile, proofFile.name);
        try {
            await uploadDeliveryProof(form, percent => {
                progress.value = percent;
                message.textContent = percent >= 100 ? 'Saving delivery…' : `Uploading… ${percent}%`;
            });
            message.style.color = '#15803d';
            message.textContent = 'Delivery confirmed. Refreshing your job list…';
            showToastNotification('✅ Order #' + orderId + ' delivered and customer notified.');
            window.setTimeout(() => window.location.reload(), 900);
        } catch (error) {
            uploading = false;
            fileInput.disabled = false;
            received.disabled = false;
            cancelButton.disabled = false;
            button.textContent = originalLabel;
            message.style.color = '#b42318';
            message.textContent = error.message || 'Unable to save delivery. Please try again.';
            updateSubmit();
        }
    });
    fileInput.focus();
}

async function advanceDelivery(button) {
    const orderId = Number(button.dataset.workflowOrder);
    const nextStatus = button.dataset.nextStatus;
    if (!orderId || !nextStatus || !workflowStatusLabels[nextStatus]) return;
    if (nextStatus === 'delivered') {
        openDeliveryConfirmation(button, orderId);
        return;
    }
    button.disabled = true;
    const originalLabel = button.textContent;
    button.textContent = 'Saving status…';
    const form = new FormData();
    form.append('csrf_token', csrfToken);
    form.append('action', 'update_delivery_status');
    form.append('order_id', orderId);
    form.append('delivery_status', nextStatus);
    let delivered = false;
    try {
        const response = await fetch('driver_location_api.php', { method: 'POST', body: form, credentials: 'same-origin' });
        const result = await response.json().catch(() => {
            throw new Error('The server could not process the proof photo. Choose a smaller image and try again.');
        });
        if (!response.ok || !result.success) throw new Error(result.error || 'Unable to save this delivery status.');

        const card = document.getElementById('delivery-' + orderId);
        if (result.delivery_status === 'delivered') {
            delivered = true;
            if (card) card.remove();
            for (let i = destinationMarkers.length - 1; i >= 0; i--) {
                if (destinationMarkers[i].id === orderId) {
                    map.removeLayer(destinationMarkers[i].marker);
                    destinationMarkers.splice(i, 1);
                }
            }
            const completedEl = document.getElementById('statCompletedCount');
            completedEl.textContent = Number(completedEl.textContent || 0) + 1;
            showToastNotification('🎉 Order #' + orderId + ' marked delivered!');
        } else if (card) {
            ['assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery'].forEach(status => card.classList.remove('status-' + status));
            card.classList.add('status-' + result.delivery_status);
            const chip = card.querySelector('[data-stop-status]');
            if (chip) {
                chip.textContent = workflowStatusLabels[result.delivery_status] || result.delivery_status;
                chip.className = 'status-chip ' + result.delivery_status;
            }
            const updated = card.querySelector('[data-stop-updated]');
            if (updated) updated.textContent = 'Last update: ' + formatStatusUpdateTime(result.updated_at);
            renderWorkflowAction(card, result.delivery_status, orderId);
            showToastNotification('Order #' + orderId + ' status: ' + (workflowStatusLabels[result.delivery_status] || result.delivery_status));
        }
    } catch (error) {
        alert(error.message || 'Unable to save this delivery status.');
        button.disabled = false;
        button.textContent = originalLabel;
    }
    const remaining = document.querySelectorAll('.delivery-card[id^="delivery-"]').length;
    document.getElementById('statActiveCount').textContent = remaining;
    document.getElementById('deliveryBadgeCount').textContent = '(' + remaining + ')';
    if (remaining === 0 && delivered) {
        const container = document.getElementById('stopsListContainer');
        if (container) container.innerHTML = '<div class="empty-stops-box"><span class="icon">✨</span><h4>All deliveries completed!</h4><p>Waiting for new customer orders. Keep GPS on or take a well-deserved break.</p></div>';
    }
}

function updateAssignedCounter() {
    const assignedChips = document.querySelectorAll('.status-chip.assigned, .status-chip.pending');
    const count = assignedChips.length;
    document.getElementById('statAssignedCount').textContent = count;
    const badge = document.getElementById('navNotifBadge');
    if (count > 0) {
        badge.textContent = count;
        badge.classList.remove('hidden');
    } else {
        badge.classList.add('hidden');
    }
}

/* ========================================================
   DYNAMIC ADDING OF NEW ORDERS FROM CUSTOMERS
   ======================================================== */
function addIncomingDelivery(req) {
    const orderId = Number(req.id);
    if (!orderId) return;
    const isOffer = req.delivery_status === 'pending';
    if (knownOrderIds.has(orderId)) {
        const card = document.getElementById('delivery-' + orderId);
        if (card && !isOffer) {
            const status = req.delivery_status || 'assigned';
            ['pending', 'assigned', 'accepted', 'order_confirmed', 'preparing_order', 'ready_for_pickup', 'picked_up', 'out_for_delivery'].forEach(previous => card.classList.remove('status-' + previous));
            card.classList.add('status-' + status);
            card.dataset.broadcastOffer = 'false';
            const chip = card.querySelector('[data-stop-status]');
            if (chip) {
                chip.textContent = workflowStatusLabels[status] || status.replaceAll('_', ' ');
                chip.className = 'status-chip ' + status;
            }
            const acceptButton = card.querySelector('[data-accept-delivery]');
            if (status !== 'assigned' && acceptButton) acceptButton.remove();
            const updated = card.querySelector('[data-stop-updated]');
            if (updated && req.updated_at) updated.textContent = 'Last update: ' + formatStatusUpdateTime(req.updated_at);
            renderWorkflowAction(card, status, orderId);
        }
        if (isOffer && !notifiedOrderIds.has(orderId)) {
            rememberOrderNotification(orderId);
            notifyNewOrderReceived(req);
        }
        return;
    }
    knownOrderIds.add(orderId);
    if (isOffer && !notifiedOrderIds.has(orderId)) {
        rememberOrderNotification(orderId);
        notifyNewOrderReceived(req);
    }

    // Remove empty placeholder if any
    const emptyBox = document.getElementById('emptyStopsPlaceholder');
    if (emptyBox) emptyBox.remove();

    const container = document.getElementById('stopsListContainer');
    const existingStops = document.querySelectorAll('.delivery-card[id^="delivery-"]').length;
    const seqNum = existingStops + 1;

    const lat = req.delivery_latitude !== null ? Number(req.delivery_latitude) : null;
    const lng = req.delivery_longitude !== null ? Number(req.delivery_longitude) : null;
    const googleMapsUrl = (lat !== null && lng !== null)
        ? `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}`
        : (req.delivery_address ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(req.delivery_address)}` : '');
    const status = req.delivery_status || 'pending';
    const statusLabel = status === 'pending' ? 'Available (New)' : (workflowStatusLabels[status] || status.replaceAll('_', ' '));
    const customerName = escapeDriverHtml(req.customer_name || 'Customer');
    const customerPhone = String(req.customer_phone || '');
    const pickupPhone = String(req.pickup_phone || '');

    const card = document.createElement('article');
    card.className = 'delivery-card status-' + status + ' order-highlight-pulse';
    card.id = 'delivery-' + orderId;
    card.dataset.broadcastOffer = String(isOffer);
    card.innerHTML = `
        <div class="card-topline">
            <span class="order-seq-badge">JOB #${orderId} · Stop ${seqNum}</span>
            <span class="status-chip ${status}" data-stop-status="${orderId}">${escapeDriverHtml(statusLabel)}</span>
        </div>
        <div class="order-status-updated" data-stop-updated="${orderId}">Last update: ${escapeDriverHtml(formatStatusUpdateTime(req.updated_at || req.created_at))}</div>
        <div class="order-product-name">${escapeDriverHtml(req.product_name || 'Delivery order')}</div>
        <div class="order-meta-row">
            <span>📦 ${Number(req.quantity) || 1} item(s)</span>
            ${req.total_amount ? `<span class="order-price-badge">₱${Number(req.total_amount).toFixed(2)}</span>` : ''}
            ${req.payment_mode ? `<span>· ${escapeDriverHtml(req.payment_mode)}</span>` : ''}
            ${Number(req.cash_due_amount) > 0 ? `<span>· Cash to collect: ₱${Number(req.cash_due_amount).toFixed(2)}</span>` : ''}
        </div>
        <div class="address-box-grid">
            <div class="address-box">
                <div class="address-label">Pickup store / partner</div>
                <div class="address-name">${escapeDriverHtml(req.pickup_partner || 'AgriFeeds Inventory')}</div>
                <div class="address-text">${escapeDriverHtml(req.pickup_address || 'Collect from store dispatch counter.')}</div>
                ${pickupPhone ? `<a href="tel:${encodeURIComponent(pickupPhone)}" class="tel-link">📞 Call Store (${escapeDriverHtml(pickupPhone)})</a>` : ''}
            </div>
            <div class="address-box">
                <div class="address-label">Customer drop-off</div>
                <div class="address-name">${customerName}</div>
                <div class="address-text">${escapeDriverHtml(req.delivery_address || 'Address provided on file')}</div>
                ${customerPhone ? `<a href="tel:${encodeURIComponent(customerPhone)}" class="tel-link">📞 Call Customer (${escapeDriverHtml(customerPhone)})</a>` : ''}
            </div>
        </div>
        <div class="card-actions">
            ${googleMapsUrl ? `<a href="${googleMapsUrl}" target="_blank" rel="noopener" class="btn-navigate">🗺️ Google Maps</a>` : ''}
            ${status === 'pending' || status === 'assigned' ? `<button type="button" class="btn-accept-order" data-accept-delivery="${orderId}" onclick="acceptDelivery(this)">⚡ Accept Job</button>` : ''}
        </div>
    `;

    container.prepend(card);
    renderWorkflowAction(card, status, orderId);

    // Add Map Marker
    if (lat && lng) {
        const marker = L.marker([lat, lng]).addTo(map).bindPopup('Delivery destination · Order #' + orderId);
        destinationMarkers.push({ id: orderId, marker });
        fitMapBounds();
    }

    // Update Counts
    const currentActive = document.querySelectorAll('.delivery-card[id^="delivery-"]').length;
    document.getElementById('statActiveCount').textContent = currentActive;
    document.getElementById('deliveryBadgeCount').textContent = '(' + currentActive + ')';
    updateAssignedCounter();

}

function escapeDriverHtml(value) {
    const element = document.createElement('div');
    element.textContent = String(value ?? '');
    return element.innerHTML;
}

/* ========================================================
   DATABASE ORDER POLLING (EVERY 3 SECONDS)
   ======================================================== */
const orderPollIntervalMs = 3000;

function updateOrderPollingStatus() {
    const pollingStatus = document.getElementById('orderPollingStatus');
    if (!pollingStatus) return;
    if (pollLastError) {
        pollingStatus.textContent = 'Order polling: retrying';
        pollingStatus.dataset.state = 'error';
    } else if (pollInProgress) {
        pollingStatus.textContent = 'Order polling: checking';
        pollingStatus.dataset.state = 'checking';
    } else {
        pollingStatus.textContent = pollAvailable ? 'Order polling: available' : 'Order polling: busy';
        pollingStatus.dataset.state = 'connected';
    }
}

async function pollForNewOrders() {
    if (pollInProgress) return;
    pollInProgress = true;
    pollingActive = true;
    updateOrderPollingStatus();
    const form = new FormData();
    form.append('csrf_token', csrfToken);
    form.append('action', 'check_requests');
    try {
        const response = await fetch('driver_location_api.php', {
            method: 'POST',
            body: form,
            credentials: 'same-origin',
            cache: 'no-store'
        });
        if (!response.ok) {
            const errorResult = await response.json().catch(() => null);
            throw new Error(errorResult && errorResult.error ? errorResult.error : 'Delivery request check failed (' + response.status + ').');
        }
        const result = await response.json();
        if (!result || !result.success || !Array.isArray(result.requests)) {
            throw new Error(result && result.error ? result.error : 'The order check returned an invalid response.');
        }
        pollLastSuccessAt = new Date();
        pollLastError = '';
        pollAvailable = Boolean(result.available);
        document.getElementById('shiftStatusText').textContent = pollAvailable ? 'Online' : 'Busy';

        const currentRequestIds = new Set(result.requests.map(request => Number(request.id)));
        result.requests.forEach(addIncomingDelivery);
        document.querySelectorAll('.delivery-card[id^="delivery-"]').forEach(card => {
            const orderId = Number(card.id.replace('delivery-', ''));
            if (currentRequestIds.has(orderId)) return;
            card.remove();
            knownOrderIds.delete(orderId);
            if (currentPendingModalOrderId === orderId) closeOrderModal();
        });
        const activeCount = document.querySelectorAll('.delivery-card[id^="delivery-"]').length;
        document.getElementById('statActiveCount').textContent = activeCount;
        document.getElementById('deliveryBadgeCount').textContent = '(' + activeCount + ')';
        updateAssignedCounter();
    } catch (error) {
        pollLastError = error.message || 'Unable to reach the delivery service.';
        document.getElementById('shiftStatusText').textContent = navigator.onLine ? 'Reconnecting' : 'Offline';
        console.warn('Order polling check failed; retrying.', error);
    } finally {
        pollInProgress = false;
        updateOrderPollingStatus();
    }
}

pollForNewOrders();
window.setInterval(pollForNewOrders, orderPollIntervalMs);

/* ========================================================
   TABS: ACTIVE STOPS VS ORDER HISTORY
   ======================================================== */
async function showTab(tab) {
    const stopsWrapper = document.getElementById('stopsViewWrapper');
    const historyWrapper = document.getElementById('historyViewWrapper');
    const walletWrapper = document.getElementById('walletViewWrapper');
    const tabStops = document.getElementById('tabActiveStops');
    const tabHistory = document.getElementById('tabHistory');
    const tabWallet = document.getElementById('tabWallet');
    const heading = document.getElementById('deliveryPanelTitle');
    const countBadge = document.getElementById('deliveryBadgeCount');
    stopsWrapper.style.display = tab === 'stops' ? 'block' : 'none';
    historyWrapper.style.display = tab === 'history' ? 'block' : 'none';
    walletWrapper.style.display = tab === 'wallet' ? 'block' : 'none';
    tabStops.classList.toggle('active', tab === 'stops');
    tabHistory.classList.toggle('active', tab === 'history');
    tabWallet.classList.toggle('active', tab === 'wallet');
    countBadge.style.display = tab === 'stops' ? '' : 'none';
    heading.textContent = tab === 'wallet' ? 'Delivery Wallet' : tab === 'history' ? 'Job History' : 'My Deliveries';

    if (tab === 'history' || tab === 'wallet') {
        loadDeliveryHistory();
    }
}

async function loadDeliveryHistory() {
    const container = document.getElementById('historyListContainer');
    const walletContainer = document.getElementById('walletTransactionList');
    try {
        const res = await fetch('driver_location_api.php?action=get_history', { credentials: 'same-origin' });
        const data = await res.json();
        if (!res.ok || !data || !data.success || !Array.isArray(data.history)) {
            throw new Error(data.error || 'Unable to load job history.');
        }
        const summary = data.summary || {};
        const countFields = {
            historyToday: 'jobs_today',
            historyYesterday: 'jobs_yesterday',
            historyThisWeek: 'jobs_this_week',
            historyLastWeek: 'jobs_last_week',
            historyThisMonth: 'jobs_this_month',
            historyLastMonth: 'jobs_last_month',
            walletTotalJobs: 'total_jobs',
        };
        Object.entries(countFields).forEach(([elementId, key]) => {
            document.getElementById(elementId).textContent = Number(summary[key] || 0).toLocaleString();
        });
        document.getElementById('walletOrderValue').textContent = '₱' + Number(summary.delivered_order_value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const historyCards = data.history.map(item => {
            const statusLabels = {
                assigned: 'Assigned',
                accepted: 'Accepted',
                order_confirmed: 'Order Confirmed',
                preparing_order: 'Preparing Order',
                ready_for_pickup: 'Ready for Pickup',
                picked_up: 'Picked Up',
                out_for_delivery: 'Out for delivery',
                delivered: 'Delivered',
            };
            const status = String(item.delivery_status || 'assigned');
            const label = statusLabels[status] || 'In progress';
            const completed = status === 'delivered';
            return `
                <article class="delivery-card" style="border-left: 4px solid #16a34a;">
                    <div class="card-topline">
                        <span class="order-seq-badge">${label} · Job #${Number(item.id)}</span>
                        <span class="status-chip ${escapeDriverHtml(status)}">${label}</span>
                    </div>
                    <div class="order-product-name">${escapeDriverHtml(item.product_name || 'Delivery order')}</div>
                    <div class="order-meta-row">
                        <span>📦 ${Number(item.quantity) || 0} item(s)</span>
                        ${item.payment_mode ? `<span>· ${escapeDriverHtml(item.payment_mode)}</span>` : ''}
                        <span>· 👤 ${escapeDriverHtml(item.customer_name || 'Customer')}</span>
                    </div>
                    ${Number(item.cash_due_amount || 0) > 0 ? `<div style="font-size:0.75rem;color:var(--text-muted);margin-top:4px;">Cash due on delivery: ₱${Number(item.cash_due_amount).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</div>` : ''}
                    <div style="font-size:0.75rem; color:var(--text-muted); margin-top:4px;">
                        Delivered to: ${escapeDriverHtml(item.delivery_address || 'Address on file')}<br>
                        ${completed ? 'Delivered' : 'Last updated'}: ${escapeDriverHtml(item.formatted_time || '')}
                    </div>
                </article>
            `;
        });
        container.innerHTML = historyCards.length ? historyCards.join('') : `
            <div class="empty-stops-box">
                <span class="icon">📦</span>
                <h4>No job history yet</h4>
                <p>Assigned, accepted, in-progress, and delivered jobs will appear here.</p>
            </div>`;
        const deliveredJobs = data.history.filter(item => item.delivery_status === 'delivered');
        walletContainer.innerHTML = deliveredJobs.length ? deliveredJobs.map(item => `
            <article class="wallet-transaction">
                <div>
                    <div class="wallet-transaction-title">Order #${Number(item.id)} · ${escapeDriverHtml(item.product_name || 'Delivery order')}</div>
                    <div class="wallet-transaction-meta">${escapeDriverHtml(item.formatted_time || '')} · ${Number(item.quantity) || 0} item(s)${item.payment_mode ? ' · ' + escapeDriverHtml(item.payment_mode) : ''}</div>
                </div>
                <div class="wallet-transaction-amount">
                    ₱${Number(item.total_amount || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                    <div class="wallet-transaction-meta">Order value</div>
                </div>
            </article>
        `).join('') : '<div class="empty-stops-box"><span class="icon">▣</span><h4>No delivered jobs yet</h4><p>Completed deliveries will appear in this summary.</p></div>';
    } catch (e) {
        const errorMessage = escapeDriverHtml(e.message || 'Unable to load delivery history.');
        container.innerHTML = `<div class="workspace-inline-alert error">${errorMessage}</div>`;
        walletContainer.innerHTML = `<div class="workspace-inline-alert error">${errorMessage}</div>`;
    }
}

const driverMenuToggle = document.getElementById('driverMenuToggle');
const driverSideMenu = document.getElementById('driverSideMenu');
const profileDialog = document.getElementById('profileDialog');

function setDriverMenuOpen(isOpen) {
    driverSideMenu.classList.toggle('open', isOpen);
    driverSideMenu.setAttribute('aria-hidden', String(!isOpen));
    driverMenuToggle.setAttribute('aria-expanded', String(isOpen));
    driverMenuToggle.setAttribute('aria-label', isOpen ? 'Close rider profile menu' : 'Open rider profile menu');
}

driverMenuToggle.addEventListener('click', () => {
    setDriverMenuOpen(!driverSideMenu.classList.contains('open'));
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') setDriverMenuOpen(false);
});
document.addEventListener('click', event => {
    if (!driverSideMenu.contains(event.target) && !driverMenuToggle.contains(event.target)) {
        setDriverMenuOpen(false);
    }
});

document.querySelectorAll('[data-open-dialog]').forEach(button => {
    button.addEventListener('click', () => {
        setDriverMenuOpen(false);
        const dialog = document.getElementById(button.dataset.openDialog);
        if (dialog && !dialog.open) dialog.showModal();
        if (button.dataset.openDialog === 'diagnosticsDialog') runDriverDiagnostics();
    });
});
document.querySelectorAll('[data-close-dialog]').forEach(button => {
    button.addEventListener('click', () => button.closest('dialog').close());
});
profileDialog.addEventListener('click', event => {
    if (event.target === profileDialog) profileDialog.close();
});

async function runDriverDiagnostics() {
    const list = document.getElementById('diagnosticList');
    const checks = [
        ['Internet connection', navigator.onLine ? 'Online' : 'Offline'],
        ['Database order polling', pollingActive ? 'Active · every 3 seconds' : 'Not active'],
        ['Last successful order check', pollLastSuccessAt ? pollLastSuccessAt.toLocaleString() : 'No successful check yet'],
        ['Last connection error', pollLastError || 'None'],
        ['Rider availability', pollLastSuccessAt ? (pollAvailable ? 'Online and available' : 'Busy with an active job') : 'Waiting for first order check'],
        ['Secure page context', window.isSecureContext ? 'Available' : 'Not secure; GPS may be blocked'],
        ['GPS support', 'geolocation' in navigator ? 'Available' : 'Not supported by this browser'],
        ['GPS sharing', watchId !== null ? 'Active' : 'Not sharing'],
        ['Browser notifications', 'Notification' in window ? Notification.permission : 'Not supported'],
    ];
    if ('permissions' in navigator && 'geolocation' in navigator) {
        try {
            const permission = await navigator.permissions.query({ name: 'geolocation' });
            checks.push(['GPS permission', permission.state]);
        } catch (error) {
            checks.push(['GPS permission', 'Could not read browser permission']);
        }
    } else {
        checks.push(['GPS permission', 'Check browser site settings']);
    }
    list.replaceChildren(...checks.map(([label, value]) => {
        const row = document.createElement('div');
        row.className = 'diagnostic-row';
        const title = document.createElement('span');
        title.className = 'diagnostic-label';
        title.textContent = label;
        const result = document.createElement('span');
        result.className = 'diagnostic-value';
        result.textContent = value;
        row.append(title, result);
        return row;
    }));
}

document.getElementById('refreshDiagnostics').addEventListener('click', runDriverDiagnostics);

document.getElementById('driverProfileForm').addEventListener('submit', async event => {
    event.preventDefault();
    const form = event.currentTarget;
    const saveButton = document.getElementById('profileSaveButton');
    const message = document.getElementById('profileSaveMessage');
    const formData = new FormData(form);
    saveButton.disabled = true;
    message.className = 'profile-save-message';
    message.textContent = 'Saving vehicle type…';
    try {
        const response = await fetch('driver_location_api.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.error || 'Unable to save your vehicle type.');
        }
        document.getElementById('profileVehicleType').value = result.vehicle_type;
        document.getElementById('driverVehicleSummary').textContent = result.vehicle_type;
        message.textContent = 'Vehicle type saved.';
    } catch (error) {
        message.classList.add('error');
        message.textContent = error.message || 'Unable to save your vehicle type.';
    } finally {
        saveButton.disabled = false;
    }
});

// User interaction to unlock browser audio context
document.addEventListener('click', () => {
    getAudioContext();
    requestNotificationPermission();
}, { once: true });
</script>
</body>
</html>
