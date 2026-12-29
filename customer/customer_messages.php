<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../security_headers.php';
require_once '../db_conn.php';
require_once 'check_customer.php';
require_once '../upload_helper.php';
require_once '../csrf_helper.php';
require_once '../admin_notification_helper.php';

$customerId = $_SESSION['user_id'];
$customerName = $_SESSION['username'] ?? 'Customer';

// Fetch product list for @mention
$productsList = [];
$prodRes = $conn->query("SELECT product_id, product_name, img FROM product WHERE is_active = 1 ORDER BY product_name ASC");
if ($prodRes) { while ($r = $prodRes->fetch_assoc()) $productsList[] = $r; }

// Check for inquire param
$inquireProduct = isset($_GET['inquire']) ? trim($_GET['inquire']) : '';

// Handle send message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    require_csrf_token();
    header('Content-Type: application/json');

    if ($_POST['action'] === 'send_message') {
        $message = trim($_POST['message'] ?? '');
        
        // Handle multiple photo uploads
        $imagePaths = [];
        if (isset($_FILES['photos'])) {
            $fileCount = count($_FILES['photos']['name']);
            $allowed = ['jpg','jpeg','png','gif','webp'];
            for ($i = 0; $i < $fileCount; $i++) {
                if ($_FILES['photos']['error'][$i] === UPLOAD_ERR_OK && is_valid_image_upload($_FILES['photos']['tmp_name'][$i], $_FILES['photos']['name'][$i])) {
                    $ext = strtolower(pathinfo($_FILES['photos']['name'][$i], PATHINFO_EXTENSION));
                    if (in_array($ext, $allowed)) {
                        $filename = 'msg_cust_' . $customerId . '_' . time() . '_' . mt_rand(1000,9999) . '_' . $i . '.' . $ext;
                        $dest = '../uploads/messages/' . $filename;
                        if (move_uploaded_file($_FILES['photos']['tmp_name'][$i], $dest)) {
                            $imagePaths[] = 'uploads/messages/' . $filename;
                        }
                    }
                }
            }
        }
        $imagePath = implode(',', $imagePaths);
        
        if (empty($message) && empty($imagePath)) { echo json_encode(['success' => false]); exit; }
        $stmt = $conn->prepare("INSERT INTO customer_messages (customer_id, sender, message, image, sent_at) VALUES (?, 'customer', ?, ?, NOW())");
        $stmt->bind_param('iss', $customerId, $message, $imagePath);
        $stmt->execute();
        
        // Notify admin of new message
        require_once '../notifications_helper.php';
        $custName = $_SESSION['username'] ?? 'Customer';
        $notifMsg = !empty($message) ? $message : '\xF0\x9F\x93\xB7 Sent a photo';
        $preview = mb_substr($notifMsg, 0, 60) . (mb_strlen($notifMsg) > 60 ? '...' : '');
        createNotification($conn, 'admin', 0, 'message', 'New Message', $custName . ': ' . $preview, 'messages.php');
        
        echo json_encode(['success' => true, 'image' => $imagePath]);
        exit;
    }

    if ($_POST['action'] === 'fetch_messages') {
        $msgs = [];
        $res = $conn->query("SELECT cm.* FROM customer_messages cm WHERE cm.customer_id = $customerId ORDER BY cm.sent_at ASC");
        while ($r = $res->fetch_assoc()) $msgs[] = $r;
        echo json_encode($msgs);
        exit;
    }

    // AJAX: fetch product album for preview popup
    if ($_POST['action'] === 'get_product_album') {
        $pid = (int)$_POST['product_id'];
        $product = $conn->query("SELECT product_id, product_name, img FROM product WHERE product_id = $pid")->fetch_assoc();
        $variants = [];
        $vRes = $conn->query("SELECT variant_id, variant_name, size, price, image FROM product_variants WHERE product_id = $pid AND is_active = 1 ORDER BY variant_id ASC");
        if ($vRes) { while ($v = $vRes->fetch_assoc()) $variants[] = $v; }
        echo json_encode(['product' => $product, 'variants' => $variants]);
        exit;
    }

    // AJAX: send an album/variant photo as a chat message
    if ($_POST['action'] === 'send_album_photo') {
        $imgPath = trim($_POST['image_path'] ?? '');
        $msg = trim($_POST['message'] ?? '');
        if (!empty($imgPath) && (strpos($imgPath, 'uploads/') === 0 || preg_match('/^[a-zA-Z0-9_\-\/\.]+$/', $imgPath))) {
            $stmt = $conn->prepare("INSERT INTO customer_messages (customer_id, sender, message, image, sent_at) VALUES (?, 'customer', ?, ?, NOW())");
            $stmt->bind_param('iss', $customerId, $msg, $imgPath);
            $stmt->execute();
            require_once '../notifications_helper.php';
            $custName = $_SESSION['username'] ?? 'Customer';
            $notifMsg = !empty($msg) ? $msg : '\xF0\x9F\x93\xB7 Sent a photo';
            $preview = mb_substr($notifMsg, 0, 60) . (mb_strlen($notifMsg) > 60 ? '...' : '');
            createNotification($conn, 'admin', 0, 'message', 'New Message', $custName . ': ' . $preview, 'messages.php');
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false]);
        }
        exit;
    }
}
$csrfForJs = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Messages – AgriFeeds Digital</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../css/customer.css?v=<?= time() ?>">
  <link rel="stylesheet" href="../css/customer_messages.css?v=<?= time() ?>">
</head>
<body>

<?php include 'sidebar.php'; ?>

<div class="cm-page-wrap">
  <div class="cm-card">

    <!-- Chat header -->
    <div class="cm-chat-header">
      <div class="cm-store-avatar">
        <img src="../img/agrifeeds-logo.png" alt="AgriFeeds Digital"
             onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <div class="cm-store-avatar-fallback" style="display:none">🌾</div>
      </div>
      <div class="cm-store-info">
        <div class="cm-store-name">AgriFeeds Digital</div>
        <div class="cm-store-status">
          <span class="cm-status-dot"></span>
          Typically replies within a few hours
        </div>
      </div>
    </div>

    <!-- Messages area -->
    <div class="cm-messages-area" id="messagesArea"
         role="log" aria-live="polite" aria-label="Chat messages">
      <!-- skeleton / empty state / messages rendered by JS -->
    </div>

    <!-- Typing indicator (inside card, hidden by default) -->
    <div id="typingIndicator" class="cm-typing-indicator" style="display:none" aria-hidden="true">
      <div class="cm-avatar">🌾</div>
      <div class="cm-typing-bubble">
        <span class="cm-dot"></span>
        <span class="cm-dot"></span>
        <span class="cm-dot"></span>
      </div>
    </div>

    <!-- Input bar -->
    <div class="cm-input-bar">
      <div id="photoPreviewStrip" class="cm-photo-preview-strip" style="display:none"></div>
      <div class="cm-input-row">
        <input type="file" id="photoInput" accept="image/*" multiple style="display:none"
               onchange="previewMsgPhoto(this)">

        <button type="button" id="photoAttachBtn" class="cm-icon-btn"
                aria-label="Attach photo" title="Attach photo"
                onclick="document.getElementById('photoInput').click()">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <rect x="3" y="3" width="18" height="18" rx="2"/>
            <circle cx="8.5" cy="8.5" r="1.5"/>
            <path d="M21 15l-5-5L5 21"/>
          </svg>
        </button>

        <button type="button" id="mentionBtn" class="cm-icon-btn"
                aria-label="Mention a product" title="Mention a product (@)"
                onclick="triggerMention()">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="12" cy="12" r="4"/>
            <path d="M16 8v5a3 3 0 006 0v-1a10 10 0 10-3.92 7.94"/>
          </svg>
        </button>

        <div class="cm-textarea-wrap">
          <div id="mentionDropdown" class="cm-mention-dropdown" style="display:none"></div>
          <textarea id="msgInput" class="cm-textarea" rows="1"
                    placeholder="Message AgriFeeds Digital..."
                    aria-label="Type a message"></textarea>
        </div>

        <button type="button" id="sendBtn" class="cm-send-btn"
                aria-label="Send message" onclick="sendMessage()" disabled>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <line x1="22" y1="2" x2="11" y2="13"/>
            <polygon points="22 2 15 22 11 13 2 9 22 2"/>
          </svg>
        </button>
      </div>
    </div>

    <!-- Scroll to bottom button -->
    <button id="scrollBotBtn" class="cm-scroll-bot-btn" style="display:none"
            aria-label="Scroll to latest messages" onclick="scrollToBottom()">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
        <polyline points="6 9 12 15 18 9"/>
      </svg>
      <span id="scrollBotCount"></span>
    </button>

  </div><!-- .cm-card -->
</div><!-- .cm-page-wrap -->


<script>
// PHP → JS bridge
const csrfToken      = <?= json_encode($csrfForJs) ?>;
const products       = <?= json_encode($productsList) ?>;
const inquireProduct = '<?= addslashes($inquireProduct) ?>';
</script>
<script src="../js/customer_messages.js?v=<?= time() ?>"></script>

<?php include 'chatbot_widget.php'; ?>
</body>
</html>
