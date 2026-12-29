<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $reviewId = (int)($_POST['review_id'] ?? 0);
    $status = $_POST['status'] ?? '';
    if ($reviewId < 1 || !in_array($status, ['published', 'hidden'], true)) {
        http_response_code(400);
        exit('Choose a valid review moderation status.');
    }
    $stmt = $conn->prepare('UPDATE product_reviews SET status=? WHERE review_id=?');
    if (!$stmt) {
        error_log('Review moderation statement prepare failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to update the review.');
    }
    $stmt->bind_param('si', $status, $reviewId);
    if (!$stmt->execute()) {
        error_log('Review moderation failed: ' . $stmt->error);
        http_response_code(500);
        exit('Unable to update the review.');
    }
    header('Location: reviews.php?updated=1');
    exit;
}

$reviews = [];
$result = $conn->query("SELECT pr.*, p.product_name, c.username AS customer_name FROM product_reviews pr LEFT JOIN product p ON p.product_id=pr.product_id LEFT JOIN customer c ON c.customer_id=pr.customer_id ORDER BY FIELD(pr.status,'pending','published','hidden'), pr.created_at DESC LIMIT 500");
if (!$result) {
    error_log('Review listing failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load product reviews.');
}
while ($row = $result->fetch_assoc()) $reviews[] = $row;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Product Reviews - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <h1 class="mb-2 text-2xl font-bold text-gray-900">Product Reviews</h1>
    <p class="mb-6 text-sm text-gray-500">Moderate reviews submitted by customers after their orders are completed.</p>
    <?php if (isset($_GET['updated'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Review status updated.</p><?php endif; ?>
    <div class="space-y-4">
        <?php if (!$reviews): ?><p class="rounded-xl bg-white p-5 text-sm text-gray-500">No reviews have been submitted.</p><?php endif; ?>
        <?php foreach ($reviews as $review): ?>
        <article class="rounded-xl border border-gray-200 bg-white p-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0 flex-1">
                    <h2 class="font-semibold text-gray-900"><?= htmlspecialchars($review['product_name'] ?? 'Removed product') ?></h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <?= !empty($review['is_anonymous']) ? 'Anonymous Buyer (' . htmlspecialchars($review['customer_name'] ?? 'Customer') . ')' : htmlspecialchars($review['customer_name'] ?? 'Customer') ?> · Order #<?= (int)$review['order_id'] ?> · <?= htmlspecialchars($review['created_at']) ?>
                    </p>
                    <div class="mt-2 flex flex-wrap gap-2 text-xs">
                        <span class="rounded bg-amber-50 px-2 py-1 font-semibold text-amber-700">Product: ★ <?= (int)$review['rating'] ?>/5</span>
                        <?php if (!empty($review['seller_rating'])): ?>
                            <span class="rounded bg-blue-50 px-2 py-1 font-semibold text-blue-700">Seller Service: ★ <?= (int)$review['seller_rating'] ?>/5</span>
                        <?php endif; ?>
                        <?php if (!empty($review['delivery_speed_rating'])): ?>
                            <span class="rounded bg-indigo-50 px-2 py-1 font-semibold text-indigo-700">Delivery Speed: ★ <?= (int)$review['delivery_speed_rating'] ?>/5</span>
                        <?php endif; ?>
                        <?php if (!empty($review['driver_rating'])): ?>
                            <span class="rounded bg-teal-50 px-2 py-1 font-semibold text-teal-700">Driver Service: ★ <?= (int)$review['driver_rating'] ?>/5</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($review['delivery_tags'])): ?>
                        <div class="mt-2 flex flex-wrap gap-1">
                            <?php foreach (explode(',', $review['delivery_tags']) as $tag): if(trim($tag)==='') continue; ?>
                                <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs text-gray-600"><?= htmlspecialchars(trim($tag)) ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <p class="mt-3 whitespace-pre-wrap text-sm text-gray-700"><?= htmlspecialchars($review['review_text'] ?? '') ?></p>
                    <?php if (!empty($review['driver_comment'])): ?>
                        <div class="mt-2 rounded-lg bg-gray-50 p-2.5 text-xs text-gray-600 border border-gray-100">
                            <strong>Rider Note:</strong> <?= htmlspecialchars($review['driver_comment']) ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($review['review_image'])): ?>
                        <div class="mt-3">
                            <img src="../<?= htmlspecialchars($review['review_image']) ?>" alt="Review photo" class="h-20 w-20 rounded-lg border border-gray-200 object-cover">
                        </div>
                    <?php endif; ?>
                    <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-gray-400"><?= htmlspecialchars($review['status']) ?></p>
                </div>
                <div class="flex gap-2">
                    <?php if ($review['status'] !== 'published'): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                        <input type="hidden" name="review_id" value="<?= (int)$review['review_id'] ?>">
                        <input type="hidden" name="status" value="published">
                        <button class="rounded-lg bg-green-600 px-4 py-2 text-sm font-semibold text-white">Publish</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($review['status'] !== 'hidden'): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                        <input type="hidden" name="review_id" value="<?= (int)$review['review_id'] ?>">
                        <input type="hidden" name="status" value="hidden">
                        <button class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold">Hide</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
