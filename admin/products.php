<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once 'check_admin.php';
require_once '../upload_helper.php';
require_once '../csrf_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
}

// Handle edit product (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_product') {
    header('Content-Type: application/json');
    ini_set('display_errors', '0');
    try {
        $id = (int)($_POST['product_id'] ?? 0);
        $name = trim($_POST['product_name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $unit = trim($_POST['unit'] ?? '');
        $quantity = max(0, (int)($_POST['quantity'] ?? 0));
        $workingDays = max(1, (int)($_POST['working_days'] ?? 3));
        $isActive = (int)($_POST['is_active'] ?? 1);
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $merchantId = (int)($_POST['merchant_id'] ?? 0);
        if ($merchantId > 0) {
            $merchantCheck = $conn->prepare("SELECT merchant_id FROM partner_stores WHERE merchant_id=? AND status='active'");
            $merchantCheck->bind_param('i', $merchantId);
            $merchantCheck->execute();
            if (!$merchantCheck->get_result()->fetch_assoc()) throw new RuntimeException('Select an active partner store.');
        }
        $price = (float)($_POST['price'] ?? 0);
        $removeImg = ($_POST['remove_img'] ?? '') === '1';
        $oldPriceStmt = $conn->prepare('SELECT price FROM product WHERE product_id = ? LIMIT 1');
        if (!$oldPriceStmt) throw new RuntimeException('Unable to read the current product price.');
        $oldPriceStmt->bind_param('i', $id);
        $oldPriceStmt->execute();
        $oldProduct = $oldPriceStmt->get_result()->fetch_assoc();
        if (!$oldProduct) throw new RuntimeException('The product could not be found. Refresh the page and try again.');
        $oldPrice = (float)$oldProduct['price'];
        $updatedVariantPrices = 0;
        $imageExtension = null;
        if (isset($_FILES['img']) && $_FILES['img']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['img']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('The product image upload failed.');
            }
            $imageExtension = get_valid_image_upload_extension($_FILES['img']['tmp_name'], $_FILES['img']['name']);
            if ($imageExtension === null) {
                throw new RuntimeException('Choose a supported image file (JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, or ICO) up to 5 MB.');
            }
        }

        if ($imageExtension !== null) {
            $uploadDir = '../img/uploads/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
            $filename = 'product_' . $id . '_' . time() . '.' . $imageExtension;
            if (!move_uploaded_file($_FILES['img']['tmp_name'], $uploadDir . $filename)) {
                throw new RuntimeException('Unable to save the uploaded product image.');
            }
            $img = 'img/uploads/' . $filename;
            $stmt = $conn->prepare("UPDATE product SET category_id=?, merchant_id=NULLIF(?,0), product_name=?, description=?, unit=?, quantity=?, working_days=?, is_active=?, price=?, img=? WHERE product_id=?");
            $stmt->bind_param('iisssiiidsi', $categoryId, $merchantId, $name, $desc, $unit, $quantity, $workingDays, $isActive, $price, $img, $id);
        } elseif ($removeImg) {
            $oldRow = $conn->query("SELECT img FROM product WHERE product_id = " . $id)->fetch_assoc();
            $stmt = $conn->prepare("UPDATE product SET category_id=?, merchant_id=NULLIF(?,0), product_name=?, description=?, unit=?, quantity=?, working_days=?, is_active=?, price=?, img='' WHERE product_id=?");
            $stmt->bind_param('iisssiiidi', $categoryId, $merchantId, $name, $desc, $unit, $quantity, $workingDays, $isActive, $price, $id);
            if (!empty($oldRow['img']) && strpos($oldRow['img'], 'img/uploads/') === 0) {
                $oldPath = __DIR__ . '/../' . $oldRow['img'];
                if (is_file($oldPath)) unlink($oldPath);
            }
        } else {
            $stmt = $conn->prepare("UPDATE product SET category_id=?, merchant_id=NULLIF(?,0), product_name=?, description=?, unit=?, quantity=?, working_days=?, is_active=?, price=? WHERE product_id=?");
            $stmt->bind_param('iisssiiidi', $categoryId, $merchantId, $name, $desc, $unit, $quantity, $workingDays, $isActive, $price, $id);
        }

        if (!$stmt->execute()) {
            throw new RuntimeException('Unable to save the product changes.');
        }
        if (abs($price - $oldPrice) >= 0.005) {
            $variantPriceStmt = $conn->prepare('UPDATE product_variants
                SET price = CASE WHEN price = ? THEN ? ELSE price END
                WHERE product_id = ?');
            if (!$variantPriceStmt) throw new RuntimeException('Product saved, but variant prices could not be synchronized.');
            $variantPriceStmt->bind_param('ddi', $oldPrice, $price, $id);
            if (!$variantPriceStmt->execute()) throw new RuntimeException('Product saved, but variant prices could not be synchronized.');
            $updatedVariantPrices = max(0, $variantPriceStmt->affected_rows);
        }
    } catch (Throwable $error) {
        error_log('Product update failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to save product changes. Please check that the product table has the required columns and review the PHP error log.']);
        exit;
    }
    echo json_encode(['success' => true, 'variant_prices_updated' => $updatedVariantPrices]);
    exit;
}

// Handle add product
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_product') {
    $name = trim($_POST['product_name']);
    $desc = trim($_POST['description']);
    $unit = trim($_POST['unit'] ?? '');
    $quantity = max(0, (int)($_POST['quantity'] ?? 0));
    $workingDays = max(1, (int)($_POST['working_days'] ?? 3));
    $categoryId = (int)($_POST['category_id'] ?? 0);
    $merchantId = (int)($_POST['merchant_id'] ?? 0);
    if ($merchantId > 0) {
        $merchantCheck = $conn->prepare("SELECT merchant_id FROM partner_stores WHERE merchant_id=? AND status='active'");
        $merchantCheck->bind_param('i', $merchantId);
        $merchantCheck->execute();
        if (!$merchantCheck->get_result()->fetch_assoc()) {
            http_response_code(400);
            exit('Select an active partner store.');
        }
    }
    $price = (float)($_POST['price'] ?? 0);
    $img = '';

    if (isset($_FILES['img']) && $_FILES['img']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['img']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            exit('The product image upload failed.');
        }
        $imageExtension = get_valid_image_upload_extension($_FILES['img']['tmp_name'], $_FILES['img']['name']);
        if ($imageExtension === null) {
            http_response_code(400);
            exit('Choose a supported image file (JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, or ICO) up to 5 MB.');
        }
        $uploadDir = '../img/uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $filename = 'product_' . time() . '.' . $imageExtension;
        if (!move_uploaded_file($_FILES['img']['tmp_name'], $uploadDir . $filename)) {
            http_response_code(500);
            exit('Unable to save the uploaded product image.');
        }
        $img = 'img/uploads/' . $filename;
    }

    $stmt = $conn->prepare("INSERT INTO product (category_id, merchant_id, product_name, description, unit, quantity, working_days, price, img, created_at) VALUES (?, NULLIF(?,0), ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param('iisssiids', $categoryId, $merchantId, $name, $desc, $unit, $quantity, $workingDays, $price, $img);
    if (!$stmt || !$stmt->execute()) {
        error_log('Product creation failed: ' . ($stmt ? $stmt->error : $conn->error));
        http_response_code(500);
        exit('Unable to save product.');
    }
    header('Location: products.php?msg=added');
    exit;
}

// Handle add variant (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_variant') {
    header('Content-Type: application/json');
    $productId = (int)$_POST['product_id'];
    $variantName = trim($_POST['variant_name']);
    $basePrice = (float)($_POST['price'] ?? 0);
    $sizeOptions = json_decode($_POST['size_options'] ?? '[]', true);
    if (!is_array($sizeOptions) || empty($sizeOptions)) {
        $sizeOptions = array_map(function ($size) use ($basePrice) {
            return ['size' => $size, 'price' => $basePrice, 'quantity' => 0];
        }, json_decode($_POST['sizes'] ?? '[]', true) ?: []);
    }
    $sizeOptions = array_values(array_filter($sizeOptions, function ($option) {
        return is_array($option) && trim($option['size'] ?? '') !== '';
    }));
    if (empty($sizeOptions)) {
        echo json_encode(['success' => false, 'error' => 'Select at least one size']);
        exit;
    }
    $duplicateCheck = $conn->prepare("SELECT variant_id FROM product_variants WHERE product_id = ? AND LOWER(variant_name) = LOWER(?) AND LOWER(TRIM(size)) = LOWER(TRIM(?)) AND is_active = 1 LIMIT 1");
    if (!$duplicateCheck) {
        echo json_encode(['success' => false, 'error' => 'Unable to check existing variant sizes.']);
        exit;
    }
    foreach ($sizeOptions as $option) {
        $candidateSize = trim((string)($option['size'] ?? ''));
        if ($candidateSize === '') continue;
        $duplicateCheck->bind_param('iss', $productId, $variantName, $candidateSize);
        $duplicateCheck->execute();
        if ($duplicateCheck->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'error' => $candidateSize . ' has already been created for this variant.']);
            exit;
        }
    }
    $img = '';

    if (isset($_FILES['variant_img']) && $_FILES['variant_img']['error'] !== UPLOAD_ERR_NO_FILE) {
        $imageExtension = $_FILES['variant_img']['error'] === UPLOAD_ERR_OK
            ? get_valid_image_upload_extension($_FILES['variant_img']['tmp_name'], $_FILES['variant_img']['name'])
            : null;
        if ($imageExtension === null) {
            echo json_encode(['success' => false, 'error' => 'Choose a supported image file (JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, or ICO) up to 5 MB.']);
            exit;
        }
        $uploadDir = '../img/uploads/variants/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $filename = 'variant_' . $productId . '_' . time() . '_' . mt_rand(100,999) . '.' . $imageExtension;
        if (!move_uploaded_file($_FILES['variant_img']['tmp_name'], $uploadDir . $filename)) {
            echo json_encode(['success' => false, 'error' => 'Unable to save the uploaded variant image.']);
            exit;
        }
        $img = 'img/uploads/variants/' . $filename;
    }
    if ($img === '') {
        $imageStmt = $conn->prepare('SELECT image FROM product_variants WHERE product_id = ? AND LOWER(variant_name) = LOWER(?) AND image <> \'\' ORDER BY variant_id ASC LIMIT 1');
        if ($imageStmt) {
            $imageStmt->bind_param('is', $productId, $variantName);
            $imageStmt->execute();
            $imageRow = $imageStmt->get_result()->fetch_assoc();
            $img = $imageRow['image'] ?? '';
        }
    }

    $stmt = $conn->prepare("INSERT INTO product_variants (product_id, variant_name, size, price, quantity, image) VALUES (?, ?, ?, ?, ?, ?)");
    if (!$stmt) {
        echo json_encode(['success' => false, 'error' => $conn->error]);
        exit;
    }
    $variantIds = [];
    foreach ($sizeOptions as $option) {
        $size = trim($option['size']);
        $price = max(0, (float)($option['price'] ?? $basePrice));
        $quantity = max(0, (int)($option['quantity'] ?? 0));
        $stmt->bind_param('issdis', $productId, $variantName, $size, $price, $quantity, $img);
        if (!$stmt->execute()) {
            echo json_encode(['success' => false, 'error' => $stmt->error]);
            exit;
        }
        $variantIds[] = $conn->insert_id;
    }
    echo json_encode(['success' => true, 'variant_id' => $variantIds[0], 'variant_ids' => $variantIds]);
    exit;
}

// Handle adding multiple design photos to a product album.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_product_photos') {
    header('Content-Type: application/json');
    $productId = (int)($_POST['product_id'] ?? 0);
    $product = $conn->query("SELECT product_name, price FROM product WHERE product_id = " . $productId)->fetch_assoc();
    $files = $_FILES['design_photos'] ?? null;
    $added = 0;

    if (!$productId || !$product || !$files || !is_array($files['name'])) {
        echo json_encode(['success' => false, 'error' => 'No photos selected']);
        exit;
    }

    $uploadDir = '../img/uploads/variants/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

    foreach ($files['name'] as $index => $originalName) {
        if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
        $imageExtension = get_valid_image_upload_extension($files['tmp_name'][$index], $originalName);
        if ($imageExtension === null) continue;

        $baseName = pathinfo($originalName, PATHINFO_FILENAME);
        $variantName = trim(preg_replace('/[-_]+/', ' ', $baseName));
        $variantName = $variantName !== '' ? $variantName : 'Design ' . ($added + 1);
        $filename = 'variant_' . $productId . '_' . time() . '_' . mt_rand(1000, 9999) . '_' . $index . '.' . $imageExtension;
        if (!move_uploaded_file($files['tmp_name'][$index], $uploadDir . $filename)) continue;

        $imagePath = 'img/uploads/variants/' . $filename;
        $price = (float)($product['price'] ?? 0);
        $stmt = $conn->prepare("INSERT INTO product_variants (product_id, variant_name, size, price, quantity, image) VALUES (?, ?, '', ?, 0, ?)");
        $stmt->bind_param('isds', $productId, $variantName, $price, $imagePath);
        $stmt->execute();
        $added++;
    }

    echo json_encode(['success' => $added > 0, 'added' => $added, 'error' => $added ? '' : 'No valid photos were uploaded']);
    exit;
}

// Handle delete variant (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_variant') {
    header('Content-Type: application/json');
    ini_set('display_errors', '0');
    try {
        $variantId = (int)($_POST['variant_id'] ?? 0);
        if ($variantId < 1) throw new InvalidArgumentException('Invalid variant. Refresh the album and try again.');
        $price = max(0, (float)($_POST['price'] ?? 0));
        $quantity = max(0, (int)($_POST['quantity'] ?? 0));
        $stmt = $conn->prepare('UPDATE product_variants SET price = ?, quantity = ? WHERE variant_id = ?');
        if (!$stmt) throw new RuntimeException('Could not prepare the variant stock update: ' . $conn->error);
        $stmt->bind_param('dii', $price, $quantity, $variantId);
        if (!$stmt->execute()) throw new RuntimeException('Could not save the variant stock: ' . $stmt->error);
        echo json_encode(['success' => true]);
    } catch (Throwable $error) {
        error_log('Variant stock update failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to save stock or price. ' . $error->getMessage()]);
    }
    exit;
}

// Handle delete variant (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_variant') {
    header('Content-Type: application/json');
    $variantId = (int)$_POST['variant_id'];
    $conn->query("DELETE FROM product_variants WHERE variant_id = $variantId");
    echo json_encode(['success' => true]);
    exit;
}

// Handle fetch variants for a product (AJAX)
if (isset($_GET['get_variants'])) {
    header('Content-Type: application/json');
    $pid = (int)$_GET['get_variants'];
    $res = $conn->query("SELECT * FROM product_variants WHERE product_id = $pid ORDER BY variant_id ASC");
    $variants = [];
    while ($r = $res->fetch_assoc()) $variants[] = $r;
    echo json_encode($variants);
    exit;
}

// Handle delete product
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $conn->query("DELETE FROM product WHERE product_id = $id");
    header('Location: products.php?msg=deleted');
    exit;
}

// Keep the product manager focused on the documented feed catalog.
$feedCategories = ['Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products'];
foreach ($feedCategories as $feedCategory) {
    $categoryStmt = $conn->prepare('INSERT INTO product_category (category_name) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM product_category WHERE category_name = ?)');
    $categoryStmt->bind_param('ss', $feedCategory, $feedCategory);
    $categoryStmt->execute();
}
$categories = [];
$catRes = $conn->query("SELECT * FROM product_category WHERE category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') ORDER BY category_name ASC");
while ($r = $catRes->fetch_assoc()) $categories[] = $r;
$partners = [];
$partnerRes = $conn->query("SELECT merchant_id, business_name FROM partner_stores WHERE status='active' ORDER BY business_name");
if (!$partnerRes) {
    error_log('Active partner list failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load partner stores.');
}
while ($r = $partnerRes->fetch_assoc()) $partners[] = $r;

// Fetch products with variant count and category name
$productsRes = $conn->query("SELECT p.*, pc.category_name, ps.business_name AS merchant_name, (SELECT CASE WHEN COUNT(NULLIF(pv.image, '')) > 0 THEN COUNT(DISTINCT NULLIF(pv.image, '')) ELSE COUNT(*) END FROM product_variants pv WHERE pv.product_id = p.product_id AND pv.is_active = 1) as variant_count FROM product p INNER JOIN product_category pc ON p.category_id = pc.category_id LEFT JOIN partner_stores ps ON ps.merchant_id=p.merchant_id WHERE p.is_active = 1 AND pc.category_name IN ('Commercial Feeds (Bulk)', 'Retail Feeds & Supplements', 'Veterinary Medicines', 'Other Agricultural Products') ORDER BY p.product_id DESC");
$products = [];
while ($r = $productsRes->fetch_assoc()) {
    $products[] = $r;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - AgriFeeds Digital Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
    body { font-family: 'Inter', sans-serif; }
    .variant-size-option { padding: 0.45rem 0.65rem; border: 1px solid #e5e7eb; border-radius: 0.5rem; background: #fff; color: #4b5563; font-size: 0.7rem; font-weight: 600; cursor: pointer; }
    .variant-size-option:hover, .variant-size-option.selected { border-color: #ff6b35; background: #fff3ed; color: #ea580c; }
    .variant-size-option:disabled, .variant-size-option:disabled:hover { border-color: #e5e7eb; background: #e5e7eb; color: #9ca3af; cursor: not-allowed; opacity: 0.7; text-decoration: line-through; }
    </style>
</head>
<body class="bg-gray-50 admin-page">

<?php include 'sidebar.php'; ?>

<main class="ml-64 p-8 min-h-screen">
    <div class="flex items-center justify-between mb-8">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Products</h1>
            <p class="text-gray-500 text-sm mt-1">Manage feeds, supplements, veterinary medicines, and farm equipment</p>
        </div>
        <button onclick="document.getElementById('addModal').classList.remove('hidden')" class="px-5 py-2.5 rounded-lg text-white text-sm font-semibold" style="background:#ff6b35; box-shadow:0 4px 14px rgba(255,107,53,0.35);">
            + Add Product
        </button>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <script>document.addEventListener('DOMContentLoaded', () => showToast('<?= $_GET['msg'] === 'added' ? 'Product Added' : 'Product Deleted' ?>', '<?= $_GET['msg'] === 'added' ? 'Product has been added successfully.' : 'Product has been deleted successfully.' ?>', 'success'));</script>
    <?php endif; ?>

    <!-- Products Grid -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
        <?php if (empty($products)): ?>
            <div class="col-span-full text-center py-16 text-gray-400">
                <svg class="w-16 h-16 mx-auto mb-4 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="2" width="20" height="20" rx="2"/><path d="M12 8v8m-4-4h8"/></svg>
                <p class="text-lg font-medium">No products yet</p>
                <p class="text-sm">Add your first product to get started</p>
            </div>
        <?php else: ?>
            <?php foreach ($products as $p): ?>
            <div class="bg-white rounded-xl overflow-hidden stat-card">
                <?php if (!empty($p['img'])): ?>
                    <div class="h-40 bg-gray-100 overflow-hidden relative">
                        <img src="../<?= htmlspecialchars($p['img']) ?>" alt="<?= htmlspecialchars($p['product_name']) ?>" class="w-full h-full object-cover">
                        <?php if ($p['variant_count'] > 0): ?>
                        <div class="absolute top-2 right-2 px-2 py-1 rounded-full text-xs font-bold text-white" style="background:#ff6b35;">
                            <?= $p['variant_count'] ?> variant<?= $p['variant_count'] > 1 ? 's' : '' ?>
                        </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="h-40 bg-gray-100 flex items-center justify-center relative">
                        <svg class="w-12 h-12 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                        <?php if ($p['variant_count'] > 0): ?>
                        <div class="absolute top-2 right-2 px-2 py-1 rounded-full text-xs font-bold text-white" style="background:#ff6b35;">
                            <?= $p['variant_count'] ?> variant<?= $p['variant_count'] > 1 ? 's' : '' ?>
                        </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="p-4">
                    <?php if (!empty($p['category_name'])): ?>
                    <span class="text-xs font-semibold px-2 py-0.5 rounded-full bg-orange-50 text-orange-600 mb-1 inline-block"><?= htmlspecialchars($p['category_name']) ?></span>
                    <?php endif; ?>
                    <h3 class="font-semibold text-gray-900"><?= htmlspecialchars($p['product_name']) ?></h3>
                    <p class="text-xs text-gray-500 mt-1">Sold by <?= htmlspecialchars(trim($p['unit'] ?? '') ?: 'unit') ?> · Stock: <?= max(0, (int)($p['quantity'] ?? 0)) ?></p>
                    <p class="text-sm text-gray-500 mt-1 line-clamp-2"><?= htmlspecialchars($p['description'] ?? 'No description') ?></p>
                    <?php if (!empty($p['price']) && $p['price'] > 0): ?>
                    <p class="text-sm font-bold mt-1" style="color:#ff6b35;">₱<?= number_format($p['price'], 2) ?></p>
                    <?php endif; ?>
                    <div class="flex items-center justify-between mt-3 pt-3 border-t border-gray-100">
                        <span class="text-xs px-2 py-1 rounded-full <?= $p['is_active'] ? 'bg-green-50 text-green-600' : 'bg-gray-100 text-gray-500' ?>">
                            <?= $p['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                        <div class="flex items-center gap-3">
                            <button onclick="openEditModal(<?= $p['product_id'] ?>, <?= htmlspecialchars(json_encode($p['product_name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($p['description'] ?? ''), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($p['unit'] ?? ''), ENT_QUOTES) ?>, <?= (int)$p['is_active'] ?>, <?= htmlspecialchars(json_encode($p['img'] ?? ''), ENT_QUOTES) ?>, <?= (int)($p['category_id'] ?? 0) ?>, <?= (float)($p['price'] ?? 0) ?>, <?= (int)($p['quantity'] ?? 0) ?>, <?= (int)($p['working_days'] ?? 3) ?>, <?= (int)($p['merchant_id'] ?? 0) ?>)" class="text-xs font-semibold text-blue-500 hover:text-blue-700">
                                <svg class="inline w-3.5 h-3.5 mr-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                Edit
                            </button>
                            <button onclick="openAlbumModal(<?= $p['product_id'] ?>, '<?= htmlspecialchars($p['product_name'], ENT_QUOTES) ?>')" class="text-xs font-semibold hover:opacity-80" style="color:#ff6b35;">
                                <svg class="inline w-3.5 h-3.5 mr-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 3v18"/></svg>
                                Album
                            </button>
                            <a href="javascript:void(0)" onclick="showConfirm({title:'Delete Product?',message:'This will permanently delete this product and all its variants. This action cannot be undone.',type:'danger',confirmText:'Delete',onConfirm:()=>{window.location='products.php?delete=<?= $p['product_id'] ?>';}})" class="text-xs text-red-400 hover:text-red-600">Delete</a>
                        </div>
                        <div class="mt-2 text-xs text-gray-500">Partner: <?= htmlspecialchars($p['merchant_name'] ?? 'AgriFeeds inventory') ?></div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</main>

<!-- Add Product Modal -->
<div id="addModal" class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center">
    <div class="bg-white rounded-2xl w-full max-w-lg p-8 mx-4 shadow-2xl" style="max-height: 90vh; overflow-y: auto; overscroll-behavior: contain;">
        <div class="flex items-center justify-between mb-6">
            <h2 class="text-xl font-bold text-gray-900">Add New Product</h2>
            <button onclick="document.getElementById('addModal').classList.add('hidden')" class="text-gray-400 hover:text-gray-600 text-xl">&times;</button>
        </div>
        <form method="POST" action="products.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
            <input type="hidden" name="action" value="add_product">
            <div class="space-y-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Category</label>
                    <select name="category_id" required class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm bg-white">
                        <option value="0">-- Select Category --</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?= $cat['category_id'] ?>"><?= htmlspecialchars($cat['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Partner Store</label>
                    <select name="merchant_id" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm bg-white">
                        <option value="0">AgriFeeds inventory</option>
                        <?php foreach ($partners as $partner): ?><option value="<?= (int)$partner['merchant_id'] ?>"><?= htmlspecialchars($partner['business_name']) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (!$partners): ?><p class="mt-1 text-xs text-amber-700">Add and activate a partner before listing its products.</p><?php endif; ?>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Product Name</label>
                    <input type="text" name="product_name" required placeholder="e.g., Swine feed sack, vitamin supplement, dewormer" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Unit</label>
                    <input type="text" name="unit" placeholder="e.g., Sack, Bag, Bottle, Unit" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                    <textarea name="description" rows="2" placeholder="Add animal type, formulation, package details, or supplier notes" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm resize-none"></textarea>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Price (₱)</label>
                        <input type="number" name="price" step="0.01" min="0" placeholder="0.00" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Supplier Preparation Days</label>
                        <input type="number" name="working_days" min="1" max="30" value="3" required class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Available Stock</label>
                        <div style="display:flex;align-items:center;gap:4px;">
                            <button type="button" onclick="adjQty('newQty',-1)" style="width:32px;height:38px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;font-size:1.1rem;cursor:pointer;flex-shrink:0;">-</button>
                            <input type="number" name="quantity" id="newQty" value="0" min="0" class="w-full px-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm text-center" style="min-width:0;">
                            <button type="button" onclick="adjQty('newQty',1)" style="width:32px;height:38px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;font-size:1.1rem;cursor:pointer;flex-shrink:0;">+</button>
                        </div>
                    </div>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Reference / Cover Photo</label>
                    <input type="file" name="img" accept="image/*,.jfif,.jpe,.avif,.bmp,.ico" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-semibold file:bg-orange-50 file:text-orange-600 hover:file:bg-orange-100">
                    <p class="text-xs text-gray-400 mt-1">JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, or ICO; up to 5 MB. Add more photos via Album after saving.</p>
                </div>
            </div>
            <div class="flex gap-3 mt-6">
                <button type="button" onclick="document.getElementById('addModal').classList.add('hidden')" class="flex-1 py-2.5 px-4 border border-gray-200 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="flex-1 py-2.5 px-4 rounded-lg text-sm font-semibold text-white" style="background:#ff6b35;">Add Product</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Product Modal -->
<div id="editModal" class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center">
    <div class="bg-white rounded-2xl w-full max-w-lg p-8 mx-4 shadow-2xl">
        <div class="flex items-center justify-between mb-6">
            <h2 class="text-xl font-bold text-gray-900">Edit Product</h2>
            <button onclick="document.getElementById('editModal').classList.add('hidden')" class="text-gray-400 hover:text-gray-600 text-xl">&times;</button>
        </div>
        <input type="hidden" id="editProductId">
        <div class="space-y-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Category</label>
                <select id="editProductCategory" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm bg-white">
                    <option value="0">-- Select Category --</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= $cat['category_id'] ?>"><?= htmlspecialchars($cat['category_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Partner Store</label>
                <select id="editProductMerchant" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm bg-white">
                    <option value="0">AgriFeeds inventory</option>
                    <?php foreach ($partners as $partner): ?><option value="<?= (int)$partner['merchant_id'] ?>"><?= htmlspecialchars($partner['business_name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Product Name</label>
                <input type="text" id="editProductName" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Unit</label>
                <input type="text" id="editProductUnit" placeholder="e.g., Sack, Bag, Bottle, Unit" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                <textarea id="editProductDesc" rows="2" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm resize-none"></textarea>
            </div>
                <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Price (₱)</label>
                    <input type="number" id="editProductPrice" step="0.01" min="0" placeholder="0.00" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                    <p class="mt-1 text-xs text-gray-400">Existing package options using the old base price will update too. Custom prices are preserved.</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Supplier Preparation Days</label>
                    <input type="number" id="editProductWorkingDays" min="1" max="30" value="3" required class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Available Stock</label>
                    <div style="display:flex;align-items:center;gap:4px;">
                        <button type="button" onclick="adjQty('editProductQty',-1)" style="width:32px;height:38px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;font-size:1.1rem;cursor:pointer;flex-shrink:0;">-</button>
                        <input type="number" id="editProductQty" value="0" min="0" class="w-full px-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm text-center" style="min-width:0;">
                        <button type="button" onclick="adjQty('editProductQty',1)" style="width:32px;height:38px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;font-size:1.1rem;cursor:pointer;flex-shrink:0;">+</button>
                    </div>
                </div>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Reference / Cover Photo</label>
                <div id="editImgPreview" class="mb-2" style="display:none;">
                    <img id="editImgThumb" class="w-20 h-20 object-cover rounded-lg border border-gray-200">
                </div>
                <input type="file" id="editProductImg" accept="image/*,.jfif,.jpe,.avif,.bmp,.ico" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-semibold file:bg-orange-50 file:text-orange-600 hover:file:bg-orange-100">
                <input type="hidden" id="editRemoveImg" value="0">
                <button type="button" id="removeProductImgBtn" onclick="removeProductImage()" class="mt-2 text-xs font-semibold text-red-500 hover:text-red-700" style="display:none;">Remove current photo</button>
                <p class="text-xs text-gray-400 mt-1">Leave empty to keep the current image. Supports JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, and ICO up to 5 MB.</p>
                <button type="button" onclick="openEditProductAlbum()" class="mt-2 px-3 py-2 rounded-lg text-xs font-semibold text-orange-600 bg-orange-50 hover:bg-orange-100">+ Add More Design Photos</button>
            </div>
        </div>
        <div class="flex gap-3 mt-6">
            <button type="button" onclick="document.getElementById('editModal').classList.add('hidden')" class="flex-1 py-2.5 px-4 border border-gray-200 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
            <button type="button" onclick="saveProduct()" id="saveProductBtn" class="flex-1 py-2.5 px-4 rounded-lg text-sm font-semibold text-white" style="background:#ff6b35;">Save Changes</button>
        </div>
    </div>
</div>

<!-- Album/Variants Modal -->
<div id="albumModal" class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center">
    <div class="bg-white rounded-2xl w-full max-w-3xl p-8 mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between mb-6">
            <div>
                <h2 class="text-xl font-bold text-gray-900">Product Album</h2>
                <p id="albumProductName" class="text-sm mt-0.5" style="color:#ff6b35; font-weight:600;"></p>
            </div>
            <button onclick="closeAlbumModal()" class="text-gray-400 hover:text-gray-600 text-2xl">&times;</button>
        </div>

        <!-- Add Variant Form -->
        <div class="bg-gray-50 rounded-xl p-5 mb-6 border border-gray-100">
            <h3 class="text-sm font-semibold text-gray-700 mb-3">Add New Variant</h3>
            <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
                <input type="hidden" id="albumProductId">
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">Choose Existing Variant</label>
                    <select id="existingVariantSelect" class="w-full px-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm bg-white">
                        <option value="">Create a new variant</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">Brand / Formula</label>
                    <input type="text" id="variantName" placeholder="e.g., Vienovo starter, grower formula" class="w-full px-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">Package Type</label>
                    <input type="hidden" id="variantSize" value="[]">
                    <div class="flex flex-wrap gap-1.5" id="variantSizeOptions">
                        <button type="button" class="variant-size-option" data-size="Bag" onclick="toggleVariantSize('Bag', this)">Bag</button>
                        <button type="button" class="variant-size-option" data-size="Sack" onclick="toggleVariantSize('Sack', this)">Sack</button>
                        <button type="button" class="variant-size-option" data-size="Bottle" onclick="toggleVariantSize('Bottle', this)">Bottle</button>
                        <button type="button" class="variant-size-option" data-size="Unit" onclick="toggleVariantSize('Unit', this)">Unit</button>
                    </div>
                    <p class="text-xs text-gray-400 mt-1">Select package types for this product option.</p>
                </div>
                <div class="col-span-2 md:col-span-3">
                    <label class="block text-xs font-medium text-gray-500 mb-1">Price and Stock per Size</label>
                    <div id="variantSizeConfig" class="space-y-2">
                        <p class="text-xs text-gray-400">Select package types above to set each price and stock quantity.</p>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">Variant Photo</label>
                    <input type="file" id="variantImg" accept="image/*,.jfif,.jpe,.avif,.bmp,.ico" class="w-full text-xs text-gray-500 file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-orange-50 file:text-orange-600">
                </div>
            </div>
            <button onclick="addVariant()" id="addVariantBtn" class="mt-3 px-5 py-2 rounded-lg text-white text-sm font-semibold" style="background:#ff6b35;">
                + Add Variant
            </button>
        </div>

        <div class="flex items-center justify-between gap-4 bg-orange-50 rounded-xl p-4 mb-6 border border-orange-100">
            <div>
                <h3 class="text-sm font-semibold text-gray-700">Add More Photos</h3>
                <p class="text-xs text-gray-500 mt-1">Upload JPEG/JFIF, PNG, GIF, WebP, AVIF, BMP, or ICO photos (up to 5 MB each).</p>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
                <input type="file" id="productDesignPhotos" accept="image/*,.jfif,.jpe,.avif,.bmp,.ico" multiple class="hidden">
                <button type="button" onclick="document.getElementById('productDesignPhotos').click()" class="px-4 py-2 rounded-lg text-white text-xs font-semibold" style="background:#ff6b35;">Choose Photos</button>
                <button type="button" onclick="uploadProductPhotos()" id="uploadProductPhotosBtn" class="px-4 py-2 rounded-lg border border-orange-200 text-orange-600 text-xs font-semibold bg-white" disabled>Upload</button>
            </div>
        </div>

        <!-- Variants Grid -->
        <div id="variantsGrid" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
        </div>
        <div id="noVariants" class="text-center py-10 text-gray-400" style="display:none;">
            <svg class="w-12 h-12 mx-auto mb-3 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 3v18"/></svg>
            <p class="text-sm font-medium">No variants yet</p>
            <p class="text-xs mt-1">Add package options for this product</p>
        </div>
    </div>
</div>

<script>
const csrfToken = <?= json_encode(csrf_token()) ?>;

let currentAlbumProductId = null;
let existingAlbumVariants = [];

function renderPackageOptions() {
    const options = ['Bag', 'Sack', 'Bottle', 'Unit'];
    document.getElementById('variantSizeOptions').innerHTML = options.map(size => `<button type="button" class="variant-size-option" data-size="${size}" onclick="toggleVariantSize('${size}', this)">${size}</button>`).join('');
}

function openAlbumModal(productId, productName) {
    currentAlbumProductId = productId;
    existingAlbumVariants = [];
    document.getElementById('variantSizeOptions').style.display = 'flex';
    renderPackageOptions();
    document.getElementById('variantSize').value = '[]';
    document.getElementById('variantSizeConfig').innerHTML = '<p class="text-xs text-gray-400">Select package types above to set each price and stock quantity.</p>';
    document.getElementById('albumProductId').value = productId;
    document.getElementById('albumProductName').textContent = productName;
    document.getElementById('variantName').value = '';
    document.getElementById('variantName').readOnly = false;
    document.getElementById('existingVariantSelect').value = '';
    document.getElementById('variantSize').value = '[]';
    document.getElementById('addVariantBtn').textContent = '+ Add Variant';
    document.getElementById('albumModal').classList.remove('hidden');
    loadVariants(productId);
}

function closeAlbumModal() {
    document.getElementById('albumModal').classList.add('hidden');
    location.reload();
}

document.getElementById('productDesignPhotos').addEventListener('change', function() {
    const uploadBtn = document.getElementById('uploadProductPhotosBtn');
    uploadBtn.disabled = !this.files.length;
    uploadBtn.textContent = this.files.length ? `Upload ${this.files.length} Photo${this.files.length > 1 ? 's' : ''}` : 'Upload';
});

document.getElementById('albumModal').addEventListener('click', function(e) {
    if (e.target === this) closeAlbumModal();
});

document.getElementById('existingVariantSelect').addEventListener('change', syncVariantSelection);
document.getElementById('variantName').addEventListener('input', function() {
    document.getElementById('existingVariantSelect').value = '';
    syncVariantSelection();
});

function uploadProductPhotos() {
    const input = document.getElementById('productDesignPhotos');
    const btn = document.getElementById('uploadProductPhotosBtn');
    if (!input.files.length || !currentAlbumProductId) return;

    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'add_product_photos');
    fd.append('product_id', currentAlbumProductId);
    Array.from(input.files).forEach(file => fd.append('design_photos[]', file));

    btn.disabled = true;
    btn.textContent = 'Uploading...';
    fetch('products.php', { method: 'POST', body: fd })
        .then(async response => {
            const raw = await response.text();
            const start = raw.indexOf('{');
            const end = raw.lastIndexOf('}');
            if (start < 0 || end < start) {
                throw new Error(response.redirected ? 'Your admin session expired. Refresh the page and try again.' : 'Unexpected server response.');
            }
            return JSON.parse(raw.slice(start, end + 1));
        })
        .then(data => {
            if (data.success) {
                showToast('Photos Added', data.added + ' design photo' + (data.added > 1 ? 's' : '') + ' added to this product.', 'success');
                input.value = '';
                btn.textContent = 'Upload';
                loadVariants(currentAlbumProductId);
            } else {
                showToast('Upload Error', data.error || 'No valid photos were uploaded.', 'error');
                btn.textContent = 'Upload';
            }
            btn.disabled = true;
        })
        .catch(() => {
            showToast('Upload Error', 'Something went wrong while uploading the photos.', 'error');
            btn.disabled = false;
            btn.textContent = 'Upload';
        });
}

function loadVariants(productId) {
    const grid = document.getElementById('variantsGrid');
    const noMsg = document.getElementById('noVariants');
    grid.innerHTML = '<div class="col-span-full text-center py-6 text-gray-400 text-sm">Loading...</div>';

    fetch('products.php?get_variants=' + productId)
        .then(r => r.json())
        .then(variants => {
            if (String(currentAlbumProductId) !== String(productId)) return;
            existingAlbumVariants = Array.isArray(variants) ? variants : [];
            populateExistingVariantSelect();
            refreshVariantSizeAvailability();
            if (variants.length === 0) {
                grid.innerHTML = '';
                noMsg.style.display = 'block';
                return;
            }
            noMsg.style.display = 'none';
            const albumVariants = [...variants].sort((first, second) => {
                const nameOrder = (first.variant_name || '').localeCompare(second.variant_name || '', undefined, { numeric: true, sensitivity: 'base' });
                if (nameOrder !== 0) return nameOrder;
                const sizeOrder = getAlbumSizeRank(first.size) - getAlbumSizeRank(second.size);
                return sizeOrder || Number(first.variant_id) - Number(second.variant_id);
            });
            grid.innerHTML = albumVariants.map(v => `
                <div class="bg-gray-50 rounded-xl overflow-hidden border border-gray-100 hover:border-orange-200 transition-all group">
                    <div class="h-32 bg-gray-100 overflow-hidden">
                        ${v.image ? `<img src="../${escHtml(v.image)}" class="w-full h-full object-cover">` :
                        `<div class="h-full flex items-center justify-center"><svg class="w-8 h-8 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></div>`}
                    </div>
                    <div class="p-3">
                        <h4 class="text-sm font-semibold text-gray-900 truncate">${escHtml(v.variant_name)}</h4>
                        ${v.size ? `<p class="text-xs text-gray-500 mt-0.5">Size: ${escHtml(v.size)}</p>` : ''}
                        <div class="grid grid-cols-2 gap-1.5 mt-2">
                            <input type="number" id="variant-edit-price-${v.variant_id}" value="${Number(v.price || 0)}" min="0" step="0.01" placeholder="Price" class="w-full px-2 py-1 border border-gray-200 rounded text-xs">
                            <input type="number" id="variant-edit-qty-${v.variant_id}" value="${parseInt(v.quantity) || 0}" min="0" placeholder="Stock" class="w-full px-2 py-1 border border-gray-200 rounded text-xs">
                        </div>
                        <button type="button" onclick="saveVariant(${v.variant_id})" class="mt-2 w-full px-2 py-1 rounded text-xs font-semibold text-white" style="background:#ff6b35;">Save Stock / Price</button>
                        <div class="flex items-center justify-end mt-2">
                            <button onclick="deleteVariant(${v.variant_id})" class="text-xs text-red-400 hover:text-red-600 opacity-0 group-hover:opacity-100 transition-opacity" title="Delete variant">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M8 6V4a2 2 0 012-2h4a2 2 0 012 2v2m3 0v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6h14"/></svg>
                            </button>
                        </div>
                    </div>
                </div>
            `).join('');
        });
}

function getAlbumSizeRank(size) {
    const normalized = String(size || '').toLowerCase();
    const match = normalized.match(/(?:^|[^a-z0-9])(small|medium|large|5xl|4xl|3xl|2xl|xxl|xl|s|m|l)(?:$|[^a-z0-9])/);
    const rankBySize = { small: 0, s: 0, medium: 1, m: 1, large: 2, l: 2, xl: 3, '2xl': 4, xxl: 4, '3xl': 5, '4xl': 6, '5xl': 7 };
    return match ? (rankBySize[match[1]] ?? 99) : 99;
}

function addVariant() {
    const name = document.getElementById('variantName').value.trim();
    const sizes = getSelectedVariantSizes();
    const sizeOptions = sizes.map(size => ({
        size,
        price: document.getElementById('variant-price-' + size).value || '0',
        quantity: document.getElementById('variant-quantity-' + size).value || '0'
    }));
    const imgInput = document.getElementById('variantImg');
    const btn = document.getElementById('addVariantBtn');

    if (!name) { alert('Enter a variant name'); return; }
    if (!sizes.length) { alert('Select at least one size'); return; }

    btn.disabled = true;
    btn.textContent = 'Adding...';

    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'add_variant');
    fd.append('product_id', currentAlbumProductId);
    fd.append('variant_name', name);
    fd.append('sizes', JSON.stringify(sizes));
    fd.append('size_options', JSON.stringify(sizeOptions));
    fd.append('price', '0');
    if (imgInput.files.length > 0) {
        fd.append('variant_img', imgInput.files[0]);
    }

    fetch('products.php', { method: 'POST', body: fd })
        .then(response => response.text())
        .then(raw => {
            let data;
            try {
                data = JSON.parse(raw);
            } catch (error) {
                throw new Error(raw.slice(0, 300));
            }
            if (data.success) {
                document.getElementById('variantName').value = '';
                document.getElementById('existingVariantSelect').value = '';
                document.getElementById('variantName').readOnly = false;
                document.getElementById('variantSize').value = '[]';
                document.querySelectorAll('.variant-size-option').forEach(option => option.classList.remove('selected'));
                renderVariantSizeConfig([]);
                syncVariantSelection();
                imgInput.value = '';
                loadVariants(currentAlbumProductId);
                showToast('Variant Added', 'New variant has been added to the album.', 'success');
            } else {
                showToast('Error', data.error || 'Failed to add variant.', 'error');
            }
            btn.disabled = false;
            btn.textContent = '+ Add Variant';
        })
        .catch(error => {
            showToast('Error', error.message || 'Something went wrong.', 'error');
            btn.disabled = false;
            btn.textContent = '+ Add Variant';
        });
}

function saveVariant(variantId) {
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'update_variant');
    fd.append('variant_id', variantId);
    fd.append('price', document.getElementById('variant-edit-price-' + variantId).value || '0');
    fd.append('quantity', document.getElementById('variant-edit-qty-' + variantId).value || '0');
    fetch('products.php', { method: 'POST', body: fd })
        .then(async response => {
            const body = await response.text();
            let data;
            try { data = JSON.parse(body); }
            catch (error) { throw new Error(response.redirected ? 'Your admin session expired. Refresh the page and log in again.' : 'The server returned an invalid response. Check the PHP error log.'); }
            if (!response.ok || !data.success) throw new Error(data.error || data.message || 'Unable to update this variant.');
            return data;
        })
        .then(data => {
            showToast('Variant Updated', 'Stock and price have been saved.', 'success');
            loadVariants(currentAlbumProductId);
        })
        .catch(error => showToast('Error', error.message || 'Something went wrong while updating the variant.', 'error'));
}

function deleteVariant(variantId) {
    showConfirm({
        title: 'Delete Variant?',
        message: 'This variant will be permanently removed from the album.',
        type: 'danger',
        confirmText: 'Delete',
        onConfirm: () => { _doDeleteVariant(variantId); }
    });
}
function _doDeleteVariant(variantId) {
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'delete_variant');
    fd.append('variant_id', variantId);
    fetch('products.php', { method: 'POST', body: fd })
        .then(async response => {
            const body = await response.text();
            try {
                return JSON.parse(body);
            } catch (error) {
                throw new Error(response.redirected
                    ? 'Your admin session expired. Please log in again.'
                    : 'The server returned an invalid response. Check the PHP error log.');
            }
        })
        .then(data => {
            if (data.success) {
                loadVariants(currentAlbumProductId);
                showToast('Variant Deleted', 'Variant has been removed from the album.', 'success');
            } else {
                showToast('Error', 'Failed to delete variant.', 'error');
            }
        });
}

function escHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

function adjQty(inputId, delta) {
    const el = document.getElementById(inputId);
    if (!el) return;
    el.value = Math.max(0, (parseInt(el.value) || 0) + delta);
}

function getSelectedVariantSizes() {
    try {
        return JSON.parse(document.getElementById('variantSize').value || '[]');
    } catch (error) {
        return [];
    }
}

function populateExistingVariantSelect() {
    const select = document.getElementById('existingVariantSelect');
    const selectedName = select.value;
    const names = [...new Set(existingAlbumVariants.map(variant => (variant.variant_name || '').trim()).filter(Boolean))];
    select.innerHTML = '<option value="">Create a new variant</option>';
    names.forEach(name => {
        const option = document.createElement('option');
        option.value = name;
        option.textContent = name;
        select.appendChild(option);
    });
    if (names.includes(selectedName)) select.value = selectedName;
    syncVariantSelection();
}

function syncVariantSelection() {
    const select = document.getElementById('existingVariantSelect');
    const nameInput = document.getElementById('variantName');
    const addButton = document.getElementById('addVariantBtn');
    if (select.value) {
        nameInput.value = select.value;
        nameInput.readOnly = true;
        addButton.textContent = '+ Add Sizes to Variant';
    } else {
        nameInput.readOnly = false;
        addButton.textContent = '+ Add Variant';
    }
    refreshVariantSizeAvailability();
}

function refreshVariantSizeAvailability() {
    const name = document.getElementById('variantName')?.value.trim().toLocaleLowerCase();
    const existingSizes = new Set(existingAlbumVariants
        .filter(variant => (variant.variant_name || '').trim().toLocaleLowerCase() === name && name)
        .map(variant => (variant.size || '').trim().toLocaleLowerCase()));
    const selectedSizes = getSelectedVariantSizes();
    const remainingSizes = [];
    document.querySelectorAll('#variantSizeOptions .variant-size-option').forEach(button => {
        const alreadyExists = existingSizes.has((button.dataset.size || '').trim().toLocaleLowerCase());
        button.disabled = alreadyExists;
        button.title = alreadyExists ? 'This size has already been created for this variant.' : '';
        if (alreadyExists) {
            button.classList.remove('selected');
        } else if (selectedSizes.includes(button.dataset.size)) {
            remainingSizes.push(button.dataset.size);
        }
    });
    if (remainingSizes.length !== selectedSizes.length) {
        document.getElementById('variantSize').value = JSON.stringify(remainingSizes);
        renderVariantSizeConfig(remainingSizes);
    }
}

function toggleVariantSize(size, button) {
    if (button.disabled) return;
    const sizes = getSelectedVariantSizes();
    const index = sizes.indexOf(size);
    if (index >= 0) {
        sizes.splice(index, 1);
        button.classList.remove('selected');
    } else {
        sizes.push(size);
        button.classList.add('selected');
    }
    document.getElementById('variantSize').value = JSON.stringify(sizes);
    renderVariantSizeConfig(sizes);
}

function renderVariantSizeConfig(sizes) {
    const config = document.getElementById('variantSizeConfig');
    if (!sizes.length) {
        config.innerHTML = '<p class="text-xs text-gray-400">Select sizes above to set each price and stock quantity.</p>';
        return;
    }
    config.innerHTML = sizes.map(size => `
        <div class="grid grid-cols-3 gap-2 items-center">
            <div class="text-xs font-semibold text-gray-700">${size}</div>
            <input type="number" id="variant-price-${size}" step="0.01" min="0" placeholder="Price" class="w-full px-2 py-1.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-xs">
            <input type="number" id="variant-quantity-${size}" min="0" value="0" placeholder="Stock" class="w-full px-2 py-1.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-xs">
        </div>`).join('');
}

// ---- Edit Product ----
function openEditModal(id, name, desc, unit, isActive, img, categoryId, price, quantity, workingDays, merchantId) {
    document.getElementById('editProductId').value = id;
    document.getElementById('editProductCategory').value = categoryId || 0;
    document.getElementById('editProductMerchant').value = merchantId || 0;
    document.getElementById('editProductName').value = name;
    document.getElementById('editProductDesc').value = desc;
    document.getElementById('editProductUnit').value = unit || '';
    document.getElementById('editProductPrice').value = price > 0 ? price : '';
    document.getElementById('editProductQty').value = quantity || 0;
    document.getElementById('editProductWorkingDays').value = Math.max(1, Number(workingDays || 3));
    document.getElementById('editProductImg').value = '';
    document.getElementById('editRemoveImg').value = '0';

    const preview = document.getElementById('editImgPreview');
    const thumb = document.getElementById('editImgThumb');
    const removeBtn = document.getElementById('removeProductImgBtn');
    if (img) {
        thumb.src = '../' + img;
        preview.style.display = 'block';
        removeBtn.style.display = 'inline-block';
    } else {
        preview.style.display = 'none';
        removeBtn.style.display = 'none';
    }

    document.getElementById('editModal').classList.remove('hidden');
}

function removeProductImage() {
    document.getElementById('editRemoveImg').value = '1';
    document.getElementById('editImgPreview').style.display = 'none';
    document.getElementById('removeProductImgBtn').style.display = 'none';
    document.getElementById('editProductImg').value = '';
}

function openEditProductAlbum() {
    const productId = document.getElementById('editProductId').value;
    const productName = document.getElementById('editProductName').value.trim();
    if (!productId) return;
    document.getElementById('editModal').classList.add('hidden');
    openAlbumModal(productId, productName);
}

document.getElementById('editModal').addEventListener('click', function(e) {
    if (e.target === this) this.classList.add('hidden');
});

function saveProduct() {
    const btn = document.getElementById('saveProductBtn');
    const name = document.getElementById('editProductName').value.trim();
    if (!name) { alert('Product name is required'); return; }

    btn.disabled = true;
    btn.textContent = 'Saving...';

    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('action', 'edit_product');
    fd.append('product_id', document.getElementById('editProductId').value);
    fd.append('category_id', document.getElementById('editProductCategory').value);
    fd.append('merchant_id', document.getElementById('editProductMerchant').value);
    fd.append('product_name', name);
    fd.append('description', document.getElementById('editProductDesc').value.trim());
    fd.append('unit', document.getElementById('editProductUnit').value.trim());
    fd.append('price', document.getElementById('editProductPrice').value || '0');
    fd.append('quantity', document.getElementById('editProductQty').value || '0');
    fd.append('working_days', document.getElementById('editProductWorkingDays').value || '3');
    fd.append('is_active', '1');
    fd.append('remove_img', document.getElementById('editRemoveImg').value);

    const imgInput = document.getElementById('editProductImg');
    if (imgInput.files.length > 0) {
        fd.append('img', imgInput.files[0]);
    }

    fetch('products.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                document.getElementById('editModal').classList.add('hidden');
                const updatedCount = Number(data.variant_prices_updated || 0);
                const message = updatedCount
                    ? `Product updated. ${updatedCount} variant size${updatedCount === 1 ? '' : 's'} updated to the new base price.`
                    : 'Product updated. Variant sizes with custom prices were left unchanged.';
                showToast('Product Updated', message, 'success');
                setTimeout(() => location.reload(), 600);
            } else {
                showToast('Error', data.error || 'Failed to update product.', 'error');
            }
            btn.disabled = false;
            btn.textContent = 'Save Changes';
        })
        .catch(error => {
            showToast('Error', error.message || 'Something went wrong.', 'error');
            btn.disabled = false;
            btn.textContent = 'Save Changes';
        });
}
</script>
</body>
</html>
