<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    if ($paymentId < 1 || !in_array($decision, ['confirmed', 'rejected'], true)) {
        http_response_code(400);
        exit('Choose a valid payment decision.');
    }

    $conn->begin_transaction();
    $paymentStmt = $conn->prepare('SELECT op.order_id, co.batch_id FROM order_payments op JOIN customer_orders co ON co.id=op.order_id WHERE op.payment_id=? FOR UPDATE');
    $paymentStmt->bind_param('i', $paymentId);
    if (!$paymentStmt->execute() || !($payment = $paymentStmt->get_result()->fetch_assoc())) {
        $conn->rollback();
        http_response_code(404);
        exit('Payment record not found.');
    }
    $verifiedBy = (int)($_SESSION['admin_id'] ?? 0);
    $verifyStmt = $conn->prepare('UPDATE order_payments SET status=?, verified_by=?, verified_at=NOW() WHERE payment_id=? AND status IN (\'pending\', \'rejected\')');
    $verifyStmt->bind_param('sii', $decision, $verifiedBy, $paymentId);
    if (!$verifyStmt->execute() || $verifyStmt->affected_rows !== 1) {
        $conn->rollback();
        http_response_code(409);
        exit('This payment was already reviewed.');
    }

    if (!empty($payment['batch_id'])) {
        $groupValue = $payment['batch_id'];
        $sumStmt = $conn->prepare('SELECT COALESCE(SUM(price * quantity),0) AS total FROM customer_orders WHERE batch_id=?');
        $sumStmt->bind_param('s', $groupValue);
        $orderUpdate = $conn->prepare("UPDATE customer_orders SET payment_status=? WHERE batch_id=?");
        $paymentSumStmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS paid FROM order_payments op JOIN customer_orders co ON co.id=op.order_id WHERE co.batch_id=? AND op.status='confirmed'");
        $paymentSumStmt->bind_param('s', $groupValue);
        $orderUpdateType = 'ss';
    } else {
        $groupValue = (int)$payment['order_id'];
        $sumStmt = $conn->prepare('SELECT COALESCE(SUM(price * quantity),0) AS total FROM customer_orders WHERE id=?');
        $sumStmt->bind_param('i', $groupValue);
        $orderUpdate = $conn->prepare("UPDATE customer_orders SET payment_status=? WHERE id=?");
        $paymentSumStmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS paid FROM order_payments WHERE order_id=? AND status='confirmed'");
        $paymentSumStmt->bind_param('i', $groupValue);
        $orderUpdateType = 'si';
    }
    $sumStmt->execute();
    $total = (float)$sumStmt->get_result()->fetch_assoc()['total'];
    $paymentSumStmt->execute();
    $paid = (float)$paymentSumStmt->get_result()->fetch_assoc()['paid'];
    $paymentStatus = $paid > 0 && $paid + 0.005 >= $total ? 'paid' : 'pending';
    $orderUpdate->bind_param($orderUpdateType, $paymentStatus, $groupValue);
    if (!$orderUpdate->execute()) {
        $conn->rollback();
        error_log('Payment status sync failed: ' . $orderUpdate->error);
        http_response_code(500);
        exit('Unable to synchronize order payment status.');
    }
    $conn->commit();
    header('Location: payments.php?updated=1');
    exit;
}

$payments = [];
$result = $conn->query("SELECT op.*, co.product_name, co.variant_name, co.batch_id, c.username AS customer_name FROM order_payments op JOIN customer_orders co ON co.id=op.order_id LEFT JOIN customer c ON c.customer_id=op.customer_id ORDER BY FIELD(op.status,'pending','rejected','confirmed','refunded'), op.created_at DESC LIMIT 500");
if (!$result) {
    error_log('Payment listing failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load payment records.');
}
while ($row = $result->fetch_assoc()) $payments[] = $row;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payments - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <h1 class="mb-2 text-2xl font-bold text-gray-900">Payment Verification</h1>
    <p class="mb-6 text-sm text-gray-500">Review manually submitted payment references. No payment gateway is connected.</p>
    <?php if (isset($_GET['updated'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Payment decision saved.</p><?php endif; ?>
    <div class="space-y-4">
        <?php if (!$payments): ?><p class="rounded-xl bg-white p-5 text-sm text-gray-500">No payment records have been submitted.</p><?php endif; ?>
        <?php foreach ($payments as $payment): ?>
        <article class="rounded-xl border border-gray-200 bg-white p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-gray-900"><?= htmlspecialchars($payment['product_name']) ?><?= $payment['variant_name'] ? ' · ' . htmlspecialchars($payment['variant_name']) : '' ?></h2>
                    <p class="mt-1 text-sm text-gray-500"><?= htmlspecialchars($payment['customer_name'] ?? 'Customer') ?> · Order #<?= (int)$payment['order_id'] ?> · <?= htmlspecialchars($payment['payment_method']) ?></p>
                    <p class="mt-1 text-sm">Reference: <strong><?= htmlspecialchars($payment['reference_number'] ?: 'Not provided') ?></strong> · Amount: <strong>₱<?= number_format((float)$payment['amount'], 2) ?></strong></p>
                    <p class="mt-1 text-xs text-gray-400">Submitted <?= htmlspecialchars($payment['created_at']) ?> · Status: <?= htmlspecialchars(ucfirst($payment['status'])) ?></p>
                </div>
                <?php if (in_array($payment['status'], ['pending', 'rejected'], true)): ?>
                <div class="flex gap-2">
                    <?php foreach (['confirmed' => 'Confirm', 'rejected' => 'Reject'] as $decision => $label): ?>
                    <form method="post" onsubmit="return confirm('<?= $label ?> this payment record?')">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                        <input type="hidden" name="payment_id" value="<?= (int)$payment['payment_id'] ?>">
                        <input type="hidden" name="decision" value="<?= $decision ?>">
                        <button class="rounded-lg px-4 py-2 text-sm font-semibold <?= $decision === 'confirmed' ? 'bg-green-600 text-white' : 'border border-red-200 text-red-700' ?>"><?= $label ?></button>
                    </form>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
