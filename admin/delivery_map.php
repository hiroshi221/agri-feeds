<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';

$orderId = (int)($_GET['order_id'] ?? 0);
$orderStmt = $conn->prepare("SELECT co.id, co.product_name, co.delivery_status, co.delivery_address, co.delivery_method, c.username AS customer_name, d.full_name AS driver_name FROM customer_orders co LEFT JOIN customer c ON c.customer_id=co.customer_id LEFT JOIN drivers d ON d.driver_id=co.driver_id WHERE co.id=? AND co.delivery_method='Delivery' LIMIT 1");
$orderStmt->bind_param('i', $orderId);
$orderStmt->execute();
$order = $orderStmt->get_result()->fetch_assoc();
if (!$order) {
    http_response_code(404);
    exit('Delivery order not found.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Live Delivery Map - AgriFeeds Digital</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <style>
        * { box-sizing:border-box; }
        body { margin:0; background:#f4f7f3; color:#1f3027; font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        main { max-width:1100px; margin:0 auto; padding:24px; }
        header { display:flex; align-items:center; justify-content:space-between; gap:12px; padding-bottom:16px; border-bottom:1px solid #dfe6df; }
        a { color:#2b694b; text-decoration:none; font-size:.85rem; font-weight:650; }
        h1 { margin:22px 0 6px; font-size:1.5rem; }
        p { margin:0; color:#68776e; font-size:.88rem; line-height:1.5; }
        .map-meta { margin:18px 0 12px; }
        .map-meta strong { color:#243d30; }
        #dispatchMap { height:min(72vh,700px); min-height:380px; border:1px solid #dce5dc; border-radius:10px; background:#e7ede7; }
        #locationStatus { min-height:22px; margin-top:10px; font-size:.82rem; color:#56675d; }
        @media(max-width:600px) { main { padding:16px; } #dispatchMap { min-height:340px; height:60vh; } }
    </style>
</head>
<body>
<main>
    <header><strong>AgriFeeds Digital · Dispatch</strong><a href="deliveries.php">Back to deliveries</a></header>
    <h1>Live delivery location</h1>
    <p>Order #<?= (int)$order['id'] ?> · <?= htmlspecialchars($order['product_name']) ?> · <?= htmlspecialchars($order['delivery_status']) ?></p>
    <div class="map-meta"><strong><?= htmlspecialchars($order['driver_name'] ?: 'No driver assigned') ?></strong> · <?= htmlspecialchars($order['customer_name'] ?: 'Customer') ?> · <?= htmlspecialchars($order['delivery_address'] ?: 'No delivery address provided') ?></div>
    <div id="dispatchMap" aria-label="Live driver map"></div>
    <div id="locationStatus" role="status" aria-live="polite">Waiting for rider GPS updates.</div>
</main>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script>
const orderId = <?= (int)$order['id'] ?>;
const map = L.map('dispatchMap').setView([7.05, 125.60], 12);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
}).addTo(map);
let marker = null;
let timer = null;
async function refreshLocation() {
    try {
        const response = await fetch('delivery_location_api.php?order_id=' + encodeURIComponent(orderId), { credentials: 'same-origin' });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Unable to load rider location.');
        if (result.available) {
            const point = [Number(result.latitude), Number(result.longitude)];
            if (!marker) marker = L.marker(point).addTo(map);
            else marker.setLatLng(point);
            marker.bindPopup(result.driver_name || 'AgriFeeds rider');
            map.panTo(point, { animate: true });
            document.getElementById('locationStatus').textContent = (result.driver_name || 'Rider') + ' · Last updated ' + new Date(result.recorded_at).toLocaleTimeString();
        } else {
            document.getElementById('locationStatus').textContent = result.active ? 'Waiting for the rider to start sharing GPS.' : 'No current location is available for this delivery.';
        }
        if (!result.active && timer) {
            clearInterval(timer);
            timer = null;
        }
    } catch (error) {
        document.getElementById('locationStatus').textContent = error.message || 'Unable to load rider location.';
    }
}
refreshLocation();
timer = setInterval(refreshLocation, 5000);
</script>
</body>
</html>
