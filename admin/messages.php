<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once '../upload_helper.php';
require_once '../csrf_helper.php';

if (!isset($_SESSION['admin_id']) || ($_SESSION['type'] ?? '') !== 'admin') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Session expired. Please log in again.']);
        exit;
    }
    header('Location: ../admin_login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
}

// Get customers with messages
$customersRes = $conn->query("SELECT DISTINCT c.customer_id, c.username, c.email FROM customer_messages cm JOIN customer c ON cm.customer_id = c.customer_id ORDER BY (SELECT MAX(sent_at) FROM customer_messages WHERE customer_id = c.customer_id) DESC");
$customers = [];
while ($r = $customersRes->fetch_assoc()) {
    $customers[] = $r;
}

// Fetch products with images for @mention
$productsList = [];
$prodRes = $conn->query("SELECT p.product_id, p.product_name, p.img, pc.category_name FROM product p LEFT JOIN product_category pc ON pc.category_id = p.category_id WHERE p.is_active = 1 ORDER BY pc.category_name ASC, p.product_name ASC");
if ($prodRes) { while ($r = $prodRes->fetch_assoc()) $productsList[] = $r; }

// Get messages for selected customer
$selectedId = isset($_GET['customer_id']) ? (int)$_GET['customer_id'] : ($customers[0]['customer_id'] ?? 0);
$messages = [];
if ($selectedId > 0) {
    $msgRes = $conn->query("SELECT cm.* FROM customer_messages cm WHERE cm.customer_id = $selectedId ORDER BY cm.sent_at ASC");
    while ($r = $msgRes->fetch_assoc()) {
        $messages[] = $r;
    }
}

// Handle sending message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    if ($_POST['action'] === 'send_reply') {
        $cid = (int)$_POST['customer_id'];
        $msg = trim($_POST['message'] ?? '');
        
        // Handle multiple photo uploads
        $imagePaths = [];
        if (isset($_FILES['photos'])) {
            $fileCount = count($_FILES['photos']['name']);
            $allowed = ['jpg','jpeg','png','gif','webp'];
            for ($i = 0; $i < $fileCount; $i++) {
                    if ($_FILES['photos']['error'][$i] === UPLOAD_ERR_OK && is_valid_image_upload($_FILES['photos']['tmp_name'][$i], $_FILES['photos']['name'][$i])) {
                    $ext = strtolower(pathinfo($_FILES['photos']['name'][$i], PATHINFO_EXTENSION));
                    if (in_array($ext, $allowed)) {
                        $filename = 'msg_admin_' . time() . '_' . mt_rand(1000,9999) . '_' . $i . '.' . $ext;
                        $dest = '../uploads/messages/' . $filename;
                        if (move_uploaded_file($_FILES['photos']['tmp_name'][$i], $dest)) {
                            $imagePaths[] = 'uploads/messages/' . $filename;
                        }
                    }
                }
            }
        }
        $imagePath = implode(',', $imagePaths);
        
        if ($cid > 0 && (!empty($msg) || !empty($imagePath))) {
            $stmt = $conn->prepare("INSERT INTO customer_messages (customer_id, message, image, sender, sent_at) VALUES (?, ?, ?, 'admin', NOW())");
            $stmt->bind_param('iss', $cid, $msg, $imagePath);
            $stmt->execute();
            $newMsgId = $conn->insert_id;
            
            // Notify customer of admin reply
            require_once '../notifications_helper.php';
            $notifMsg = !empty($msg) ? $msg : '📷 Sent a photo';

            $preview = mb_substr($notifMsg, 0, 60) . (mb_strlen($notifMsg) > 60 ? '...' : '');
            createNotification($conn, 'customer', $cid, 'message', 'Admin Reply', 'Admin: ' . $preview, 'customer_messages.php');
            
            echo json_encode(['success' => true, 'image' => $imagePath]);
        } else {
            echo json_encode(['success' => false]);
        }
        exit;
    }

    if ($_POST['action'] === 'fetch_messages') {
        $cid = (int)$_POST['customer_id'];
        $msgs = [];
        if ($cid > 0) {
            $res = $conn->query("SELECT cm.* FROM customer_messages cm WHERE cm.customer_id = $cid ORDER BY cm.sent_at ASC");
            while ($r = $res->fetch_assoc()) $msgs[] = $r;
        }
        echo json_encode($msgs);
        exit;
    }

    // AJAX: fetch product variants for album preview
    if ($_POST['action'] === 'get_product_album') {
        $pid = (int)$_POST['product_id'];
        $product = $conn->query("SELECT product_id, product_name, description, unit, price, quantity, img FROM product WHERE product_id = $pid")->fetch_assoc();
        $variants = [];
        $vRes = $conn->query("SELECT variant_id, variant_name, size, price, image FROM product_variants WHERE product_id = $pid AND is_active = 1 ORDER BY variant_id ASC");
        if ($vRes) { while ($v = $vRes->fetch_assoc()) $variants[] = $v; }
        echo json_encode(['product' => $product, 'variants' => $variants]);
        exit;
    }

    // AJAX: send an album/variant photo as a chat message
    if ($_POST['action'] === 'send_album_photo') {
        $cid = (int)$_POST['customer_id'];
        $imgPath = trim($_POST['image_path'] ?? '');
        $msg = trim($_POST['message'] ?? '');
        // Validate the image path is a real product/variant image
        if ($cid > 0 && !empty($imgPath) && (strpos($imgPath, 'uploads/') === 0 || preg_match('/^[a-zA-Z0-9_\-\/\.]+$/', $imgPath))) {
            $stmt = $conn->prepare("INSERT INTO customer_messages (customer_id, message, image, sender, sent_at) VALUES (?, ?, ?, 'admin', NOW())");
            $stmt->bind_param('iss', $cid, $msg, $imgPath);
            $stmt->execute();
            require_once '../notifications_helper.php';
            $notifMsg = !empty($msg) ? $msg : '\xF0\x9F\x93\xB7 Sent a photo';
            $preview = mb_substr($notifMsg, 0, 60) . (mb_strlen($notifMsg) > 60 ? '...' : '');
            createNotification($conn, 'customer', $cid, 'message', 'Admin Reply', 'Admin: ' . $preview, 'customer_messages.php');
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false]);
        }
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages - AgriFeeds Digital Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>body { font-family: 'Inter', sans-serif; }</style>
</head>
<body class="bg-gray-50 admin-page">

<?php include 'sidebar.php'; ?>

<main class="ml-64 p-8 min-h-screen">
    <div class="mb-8">
        <h1 class="text-2xl font-bold text-gray-900">Messages</h1>
        <p class="text-gray-500 text-sm mt-1">Chat with your customers</p>
    </div>

    <div class="grid grid-cols-3 gap-6" style="height: calc(100vh - 180px);">
        <!-- Customer List -->
        <div class="bg-white rounded-xl stat-card overflow-hidden">
            <div class="p-4 border-b border-gray-100">
                <h3 class="font-semibold text-gray-900">Conversations</h3>
            </div>
            <div class="overflow-auto" style="max-height: calc(100vh - 260px);">
                <?php if (empty($customers)): ?>
                    <p class="text-gray-400 text-sm text-center py-8">No messages yet</p>
                <?php else: ?>
                    <?php foreach ($customers as $c): ?>
                    <a href="messages.php?customer_id=<?= $c['customer_id'] ?>" class="block px-4 py-3 border-b border-gray-50 hover:bg-orange-50 transition-all <?= $selectedId == $c['customer_id'] ? 'bg-orange-50 border-l-3' : '' ?>" style="<?= $selectedId == $c['customer_id'] ? 'border-left:3px solid #ff6b35' : '' ?>">
                        <div class="flex items-center gap-3">
                            <div class="w-9 h-9 rounded-full flex items-center justify-center text-white text-xs font-bold" style="background:#ff6b35;">
                                <?= strtoupper(substr($c['username'] ?? 'U', 0, 1)) ?>
                            </div>
                            <div>
                                <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($c['username'] ?: 'Unknown') ?></div>
                                <div class="text-xs text-gray-400"><?= htmlspecialchars($c['email'] ?? '') ?></div>
                            </div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Chat Area -->
        <div class="col-span-2 bg-white rounded-xl stat-card flex flex-col overflow-hidden">
            <div class="p-4 border-b border-gray-100">
                <h3 class="font-semibold text-gray-900">
                    <?php
                    $selName = 'Select a conversation';
                    foreach ($customers as $c) {
                        if ($c['customer_id'] == $selectedId) {
                            $selName = htmlspecialchars($c['username'] ?: 'Customer');
                            break;
                        }
                    }
                    echo $selName;
                    ?>
                </h3>
            </div>
            <div class="flex-1 overflow-auto p-4 space-y-3" id="chatMessages" style="max-height: calc(100vh - 340px);">
                <?php foreach ($messages as $m): ?>
                <?php
                $rawMsg = $m['message'] ?? '';
                $isLegacyPayment = strpos($rawMsg, '__PAY__:') === 0 || strpos($rawMsg, '__BAL__:') === 0;
                ?>
                <div class="flex <?= $m['sender'] === 'admin' ? 'justify-end' : 'justify-start' ?>">
                <?php if ($isLegacyPayment): ?>
                    <div class="max-w-md px-4 py-2.5 rounded-2xl text-sm <?= $m['sender'] === 'admin' ? 'text-white' : 'bg-gray-100 text-gray-800' ?>" style="<?= $m['sender'] === 'admin' ? 'background:#ff6b35' : '' ?>">
                        Legacy payment message is no longer available.
                        <div class="text-xs mt-1 <?= $m['sender'] === 'admin' ? 'text-orange-100' : 'text-gray-400' ?>"><?= date('h:i A', strtotime($m['sent_at'])) ?></div>
                    </div>
                <?php else: ?>
                    <div class="max-w-md px-4 py-2.5 rounded-2xl text-sm <?= $m['sender'] === 'admin' ? 'text-white' : 'bg-gray-100 text-gray-800' ?>" style="<?= $m['sender'] === 'admin' ? 'background:#ff6b35' : '' ?>">
                        <?php if (!empty($m['image'])): ?>
                        <?php foreach (explode(',', $m['image']) as $img): $img = trim($img); if (!empty($img)): ?>
                        <a href="../<?= htmlspecialchars($img) ?>" target="_blank" style="display:inline-block;margin:0 4px 4px 0;"><img src="../<?= htmlspecialchars($img) ?>" style="max-width:220px; max-height:180px; border-radius:10px; object-fit:cover; cursor:pointer;" loading="lazy"></a>
                        <?php endif; endforeach; ?>
                        <?php endif; ?>
                        <?php if (!empty($m['message'])): ?>
                        <?php
                        $msgText = htmlspecialchars($m['message']);
                        $msgText = preg_replace_callback('/@([\w\s&.\'\-]+?)(?=\s@|\s*$|[.!?,])/', function($match) use ($productsList) {
                            $prodName = $match[1];
                            $imgTag = '';
                            foreach ($productsList as $p) {
                                if (strtolower(trim($p['product_name'])) === strtolower(trim($prodName))) {
                                    if (!empty($p['img'])) {
                                        $imgTag = '<img src="../' . htmlspecialchars($p['img']) . '" style="width:18px;height:18px;border-radius:4px;object-fit:cover;vertical-align:middle;margin-right:3px;">';
                                    }
                                    break;
                                }
                            }
                            return '<span class="mention-tag" style="background:rgba(255,107,53,0.15); color:#ff6b35; padding:1px 6px; border-radius:4px; font-weight:600; font-size:0.85em; cursor:pointer; display:inline-flex; align-items:center; gap:2px;" onclick="renderProductCard(\'' . addslashes($prodName) . '\')" title="Click to view album">' . $imgTag . '@' . $prodName . '</span>';
                        }, $msgText);
                        echo $msgText;
                        ?>
                        <?php endif; ?>
                        <div class="text-xs mt-1 <?= $m['sender'] === 'admin' ? 'text-orange-100' : 'text-gray-400' ?>"><?= date('h:i A', strtotime($m['sent_at'])) ?></div>
                    </div>
                <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if ($selectedId > 0): ?>
            <div class="p-4 border-t border-gray-100">
                <!-- Photo preview strip (multi) -->
                <div id="photoPreviewStrip" style="display:none; margin-bottom:0.5rem;"></div>
                <form onsubmit="sendReply(event)" class="flex gap-3 items-center" style="position:relative;">
                    <input type="file" id="photoInput" accept="image/*" multiple style="display:none;" onchange="previewMsgPhoto(this)">
                    <button type="button" onclick="document.getElementById('photoInput').click()" class="flex-shrink-0 w-10 h-10 flex items-center justify-center rounded-xl border border-gray-200 hover:border-orange-400 hover:bg-orange-50 transition-all" title="Attach photo">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-gray-400"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                    </button>

                    <!-- @mention dropdown -->
                    <div id="mentionDropdown" style="display:none; position:absolute; bottom:100%; left:0; right:0; max-height:260px; overflow-y:auto; background:#fff; border:1px solid #e5e7eb; border-radius:12px; margin-bottom:6px; z-index:20; box-shadow:0 8px 30px rgba(0,0,0,0.12);"></div>
                    <input type="text" id="replyInput" placeholder="Type @ to mention a product..." class="flex-1 px-4 py-2.5 border border-gray-200 rounded-xl text-sm focus:outline-none focus:border-orange-400" autocomplete="off">
                    <button type="submit" class="px-6 py-2.5 rounded-xl text-white text-sm font-semibold" style="background:#ff6b35;">Send</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<script>
const chat = document.getElementById('chatMessages');
const selectedId = '<?= $selectedId ?>';
const replyInput = document.getElementById('replyInput');
const dropdown = document.getElementById('mentionDropdown');
let isSending = false;
let pendingPhotos = [];

// Product list for @mention
const products = <?= json_encode($productsList) ?>;

if (chat) chat.scrollTop = chat.scrollHeight;

function formatMentions(text) {
    return text.replace(/@([\w\s&.'\-]+?)(?=\s@|\s*$|[.!?,])/g, function(match, name) {
        // Find matching product to show image
        const prod = products.find(p => p.product_name.toLowerCase() === name.trim().toLowerCase());
        let imgTag = '';
        if (prod && prod.img) {
            imgTag = '<img src="../' + prod.img + '" style="width:18px;height:18px;border-radius:4px;object-fit:cover;vertical-align:middle;margin-right:3px;">';
        }
        return '<span style="background:rgba(255,107,53,0.15); color:#ff6b35; padding:1px 6px; border-radius:4px; font-weight:600; font-size:0.85em; display:inline-flex; align-items:center; gap:2px;">' + imgTag + '@' + name + '</span>';
    });
}

// Format mentions in server-rendered HTML (used by PHP initial render)
function formatMentionsStatic(text) {
    return formatMentions(text);
}

function renderImageBubble(imgPath) {
    if (!imgPath) return '';
    return imgPath.split(',').map(function(p) {
        p = p.trim();
        if (!p) return '';
        return '<a href="../' + p + '" target="_blank" style="display:inline-block;margin:0 4px 4px 0;"><img src="../' + p + '" style="max-width:220px; max-height:180px; border-radius:10px; object-fit:cover; cursor:pointer;" loading="lazy"></a>';
    }).join('');
}

// Render product album card (shown when @mention is clicked)
function renderProductCard(productName) {
    const prod = products.find(p => p.product_name.toLowerCase() === productName.trim().toLowerCase());
    if (!prod) return;
    
    // Fetch album variants
    const fd = new FormData();
    fd.append('action', 'get_product_album');
    fd.append('product_id', prod.product_id);
    fetch('messages.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (!data.product) return;
            // Build album popup
            const overlay = document.createElement('div');
            overlay.id = 'albumOverlay';
            overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:1100;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(3px);';
            overlay.onclick = (e) => { if (e.target === overlay) overlay.remove(); };
            
            let albumHtml = '<div style="background:#fff;border-radius:16px;padding:1.5rem;width:90%;max-width:550px;max-height:80vh;overflow-y:auto;position:relative;">';
            albumHtml += '<button onclick="this.closest(\'div[style*=fixed]\').remove()" style="position:absolute;top:0.8rem;right:1rem;background:none;border:none;font-size:1.3rem;color:#999;cursor:pointer;">&times;</button>';
            albumHtml += '<div style="display:flex;align-items:center;gap:0.8rem;margin-bottom:0.5rem;">';
            if (data.product.img) {
                albumHtml += '<img src="../' + escapeHtml(data.product.img) + '" style="width:50px;height:50px;border-radius:10px;object-fit:cover;">';
            }
            albumHtml += '<div><h3 style="font-size:1.1rem;font-weight:700;color:#111;">' + escapeHtml(data.product.product_name) + '</h3>';
            albumHtml += '<span style="font-size:0.75rem;color:#888;">' + (data.variants.length ? data.variants.length + ' variant' + (data.variants.length !== 1 ? 's' : '') + ' &mdash; Click a photo to add to chat' : 'Product details') + '</span></div></div>';
            
            if (data.variants.length > 0) {
                albumHtml += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:0.8rem;margin-top:0.8rem;">';
                data.variants.forEach(v => {
                    const safeImg = (v.image || '').replace(/'/g, "\\'");
                    const safeName = (v.variant_name || '').replace(/'/g, "\\'");
                    albumHtml += '<div style="background:#f9f9f9;border:1px solid #eee;border-radius:12px;overflow:hidden;cursor:pointer;transition:all 0.2s;" onmouseover="this.style.borderColor=\'#ff6b35\';this.style.transform=\'translateY(-2px)\';this.style.boxShadow=\'0 4px 12px rgba(255,107,53,0.15)\'" onmouseout="this.style.borderColor=\'#eee\';this.style.transform=\'none\';this.style.boxShadow=\'none\'" onclick="sendAlbumPhoto(\'' + safeImg + '\', \'' + safeName + '\')">';
                    if (v.image) {
                        albumHtml += '<img src="../' + v.image + '" style="width:100%;height:110px;object-fit:cover;">';
                    } else {
                        albumHtml += '<div style="width:100%;height:110px;background:#f0f0f0;display:flex;align-items:center;justify-content:center;color:#bbb;font-size:0.75rem;">No image</div>';
                    }
                    albumHtml += '<div style="padding:0.5rem;"><div style="font-size:0.78rem;font-weight:600;color:#333;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + v.variant_name + '</div>';
                    if (v.size) albumHtml += '<div style="font-size:0.68rem;color:#888;">' + v.size + '</div>';
                    albumHtml += '<div style="margin-top:0.4rem;display:flex;align-items:center;gap:4px;color:#ff6b35;font-size:0.72rem;font-weight:600;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14"/><path d="M5 12h14"/></svg> Add to Chat</div>';
                    albumHtml += '</div></div>';
                });
                albumHtml += '</div>';
            } else {
                const description = data.product.description
                    ? escapeHtml(data.product.description).replace(/\r?\n/g, '<br>')
                    : 'No product description available.';
                const price = Number(data.product.price || 0).toLocaleString('en-PH', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
                const unit = data.product.unit ? ' / ' + escapeHtml(data.product.unit) : '';
                albumHtml += '<div style="margin-top:1rem;padding:1rem;background:#f9fafb;border:1px solid #eee;border-radius:12px;">';
                albumHtml += '<div style="font-size:0.85rem;color:#444;line-height:1.5;white-space:normal;">' + description + '</div>';
                albumHtml += '<div style="margin-top:0.75rem;font-size:1rem;font-weight:700;color:#ff6b35;">Price: ₱' + price + unit + '</div>';
                albumHtml += '<div style="margin-top:0.25rem;font-size:0.75rem;color:#888;">Available quantity: ' + Number(data.product.quantity || 0) + '</div>';
                albumHtml += '</div>';
            }
            albumHtml += '</div>';
            
            overlay.innerHTML = albumHtml;
            document.body.appendChild(overlay);
        });
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (char) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
    });
}

// Add a variant album photo to the chat input preview
function sendAlbumPhoto(imagePath, variantName) {
    if (!imagePath || !selectedId || selectedId === '0') return;
    // Close the album popup
    const overlay = document.getElementById('albumOverlay');
    if (overlay) overlay.remove();
    
    // Fetch the image as a File and add to pendingPhotos
    fetch('../' + imagePath)
        .then(r => r.blob())
        .then(blob => {
            const ext = imagePath.split('.').pop();
            const fname = (variantName || 'album_photo') + '.' + ext;
            const file = new File([blob], fname, { type: blob.type });
            pendingPhotos.push(file);
            renderPhotoPreview();
            showToast('Photo Added', 'Album photo added to input. Press Send when ready.', 'success');
        })
        .catch(() => showToast('Error', 'Failed to load photo.', 'error'));
}

function previewMsgPhoto(input) {
    if (input.files && input.files.length > 0) {
        for (let i = 0; i < input.files.length; i++) {
            pendingPhotos.push(input.files[i]);
        }
        renderPhotoPreview();
    }
}

function renderPhotoPreview() {
    const strip = document.getElementById('photoPreviewStrip');
    if (pendingPhotos.length === 0) { strip.style.display = 'none'; strip.innerHTML = ''; return; }
    strip.style.display = 'block';
    strip.innerHTML = '<div style="display:flex; flex-wrap:wrap; gap:0.4rem; align-items:center;">' +
        pendingPhotos.map(function(f, i) {
            const url = URL.createObjectURL(f);
            return '<div style="position:relative; display:inline-flex; align-items:center; gap:0.3rem; background:#f9f9f9; border:1px solid #e5e7eb; border-radius:10px; padding:4px 8px;">' +
                '<img src="' + url + '" style="height:40px; width:40px; object-fit:cover; border-radius:8px;">' +
                '<span class="text-xs text-gray-500" style="max-width:70px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">' + f.name + '</span>' +
                '<button type="button" onclick="removePhoto(' + i + ')" class="text-gray-400 hover:text-red-500" style="background:none; border:none; cursor:pointer; font-size:1rem; line-height:1;">&times;</button>' +
                '</div>';
        }).join('') +
        '<button type="button" onclick="clearPhotoPreview()" class="text-xs text-red-400 hover:text-red-600" style="background:none; border:none; cursor:pointer; margin-left:4px;">Clear all</button>' +
        '</div>';
}

function removePhoto(idx) {
    pendingPhotos.splice(idx, 1);
    renderPhotoPreview();
    if (pendingPhotos.length === 0) document.getElementById('photoInput').value = '';
}

function clearPhotoPreview() {
    pendingPhotos = [];
    document.getElementById('photoInput').value = '';
    document.getElementById('photoPreviewStrip').style.display = 'none';
    document.getElementById('photoPreviewStrip').innerHTML = '';
}

function renderMessage(msg, sender, imagePath) {
    const wrapper = document.createElement('div');
    wrapper.className = 'flex ' + (sender === 'admin' ? 'justify-end' : 'justify-start');
    const bubble = document.createElement('div');
    bubble.className = 'max-w-md px-4 py-2.5 rounded-2xl text-sm ' + (sender === 'admin' ? 'text-white' : 'bg-gray-100 text-gray-800');
    if (sender === 'admin') bubble.style.background = '#ff6b35';
    const time = document.createElement('div');
    time.className = 'text-xs mt-1 ' + (sender === 'admin' ? 'text-orange-100' : 'text-gray-400');
    time.textContent = new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    let html = '';
    if (imagePath) html += renderImageBubble(imagePath);
    if (msg) html += formatMentions(msg);
    bubble.innerHTML = html;
    bubble.appendChild(time);
    wrapper.appendChild(bubble);
    return wrapper;
}

// Make @mentions in chat clickable to show product album
function makeClickableMentions(container) {
    container.querySelectorAll('span[style*="color:#ff6b35"]').forEach(span => {
        const text = span.textContent.trim();
        if (text.startsWith('@')) {
            span.style.cursor = 'pointer';
            span.title = 'Click to view product album';
            span.addEventListener('click', () => {
                renderProductCard(text.substring(1));
            });
        }
    });
}

function fetchMessages() {
    if (isSending || !selectedId || selectedId === '0') return;
    const fd = new FormData();
    fd.append('action', 'fetch_messages');
    fd.append('customer_id', selectedId);
    fetch('messages.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(msgs => {
            if (!msgs || !chat) return;
            chat.innerHTML = '';
            msgs.forEach(m => {
                const wrapper = document.createElement('div');
                wrapper.className = 'flex ' + (m.sender === 'admin' ? 'justify-end' : 'justify-start');
                const timeStr = new Date(m.sent_at).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
                const bubble = document.createElement('div');
                bubble.className = 'max-w-md px-4 py-2.5 rounded-2xl text-sm ' + (m.sender === 'admin' ? 'text-white' : 'bg-gray-100 text-gray-800');
                if (m.sender === 'admin') bubble.style.background = '#ff6b35';
                let html = '';
                if (m.image) html += renderImageBubble(m.image);
                const message = m.message && (m.message.startsWith('__PAY__:') || m.message.startsWith('__BAL__:'))
                    ? 'Legacy payment message is no longer available.'
                    : m.message;
                if (message) html += formatMentions(message);
                html += '<div class="text-xs mt-1 ' + (m.sender === 'admin' ? 'text-orange-100' : 'text-gray-400') + '">' + timeStr + '</div>';
                bubble.innerHTML = html;
                makeClickableMentions(bubble);
                wrapper.appendChild(bubble);
                chat.appendChild(wrapper);
            });
            chat.scrollTop = chat.scrollHeight;
        })
        .catch(() => {});
}

// @mention autocomplete
if (replyInput) {
    replyInput.addEventListener('input', function() {
        const val = this.value;
        const atIdx = val.lastIndexOf('@');
        if (atIdx === -1) { dropdown.style.display = 'none'; return; }
        const afterLastSpace = val.substring(val.lastIndexOf(' ', atIdx - 1) + 1);
        if (!afterLastSpace.startsWith('@') && val.charAt(atIdx - 1) !== undefined && val.charAt(atIdx - 1) !== ' ' && atIdx !== 0) {
            dropdown.style.display = 'none'; return;
        }
        const query = val.substring(atIdx + 1).toLowerCase();
        let matches;
        if (query.length === 0 && val.charAt(val.length - 1) === '@') {
            matches = products;
        } else {
            matches = products.filter(p => p.product_name.toLowerCase().includes(query));
        }
        if (matches.length === 0) { dropdown.style.display = 'none'; return; }
        showMentionDropdown(matches, atIdx);
    });

    replyInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && dropdown.style.display !== 'none') {
            // Let autocomplete handle it if visible
        }
        if (e.key === 'Escape') dropdown.style.display = 'none';
    });
}

function showMentionDropdown(items, atIdx) {
    dropdown.innerHTML = '';
    items.forEach(p => {
        const item = document.createElement('div');
        item.style.cssText = 'padding:10px 14px; cursor:pointer; font-size:0.85rem; color:#333; border-bottom:1px solid #f0f0f0; display:flex; align-items:center; gap:10px; transition:background 0.15s;';
        let imgHtml = '';
        if (p.img) {
            imgHtml = '<img src="../' + p.img + '" style="width:32px;height:32px;border-radius:8px;object-fit:cover;flex-shrink:0;">';
        } else {
            imgHtml = '<div style="width:32px;height:32px;border-radius:8px;background:#f0f0f0;flex-shrink:0;display:flex;align-items:center;justify-content:center;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#bbb" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></div>';
        }
        item.innerHTML = imgHtml + '<div><span style="font-weight:600;color:#ff6b35;">@</span>' + p.product_name + '</div>';
        item.addEventListener('mouseenter', () => item.style.background = '#fff7ed');
        item.addEventListener('mouseleave', () => item.style.background = 'transparent');
        item.addEventListener('click', () => {
            replyInput.value = replyInput.value.substring(0, atIdx) + '@' + p.product_name + ' ';
            dropdown.style.display = 'none';
            replyInput.focus();
        });
        dropdown.appendChild(item);
    });
    dropdown.style.display = items.length ? 'block' : 'none';
}

document.addEventListener('click', function(e) {
    if (dropdown && !dropdown.contains(e.target) && e.target !== replyInput) dropdown.style.display = 'none';
});

function sendReply(e) {
    e.preventDefault();
    const msg = replyInput.value.trim();
    if (!msg && pendingPhotos.length === 0) return;
    replyInput.value = '';
    dropdown.style.display = 'none';
    isSending = true;

    // Show message instantly (with local preview if photos)
    if (pendingPhotos.length > 0) {
        const wrapper = document.createElement('div');
        wrapper.className = 'flex justify-end';
        const bubble = document.createElement('div');
        bubble.className = 'max-w-md px-4 py-2.5 rounded-2xl text-sm text-white';
        bubble.style.background = '#ff6b35';
        let html = '';
        pendingPhotos.forEach(function(f) {
            const localUrl = URL.createObjectURL(f);
            html += '<a href="' + localUrl + '" target="_blank" style="display:inline-block;margin:0 4px 4px 0;"><img src="' + localUrl + '" style="max-width:220px; max-height:180px; border-radius:10px; object-fit:cover; cursor:pointer;" loading="lazy"></a>';
        });
        if (msg) html += formatMentions(msg);
        html += '<div class="text-xs mt-1 text-orange-100">' + new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }) + '</div>';
        bubble.innerHTML = html;
        makeClickableMentions(bubble);
        wrapper.appendChild(bubble);
        chat.appendChild(wrapper);
    } else {
        const el = renderMessage(msg, 'admin', null);
        makeClickableMentions(el);
        chat.appendChild(el);
    }
    chat.scrollTop = chat.scrollHeight;

    const fd = new FormData();
    fd.append('action', 'send_reply');
    fd.append('customer_id', selectedId);
    fd.append('message', msg);
    pendingPhotos.forEach(function(f) { fd.append('photos[]', f); });
    
    clearPhotoPreview();

    fetch('messages.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(() => { isSending = false; replyInput.focus(); showToast('Message Sent', 'Your reply has been sent.', 'success'); })
        .catch(() => { isSending = false; replyInput.focus(); showToast('Error', 'Failed to send message.', 'error'); });
}

// Make initial server-rendered mentions clickable
if (chat) makeClickableMentions(chat);

if (selectedId && selectedId !== '0') {
    setInterval(fetchMessages, 5000);
}
</script>
</body>
</html>
