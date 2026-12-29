<?php
/**
 * Chatbot API for AgriFeeds Digital
 * Uses Google Gemini AI with context about products and orders.
 */
require_once __DIR__ . '/session_bootstrap.php';
require_once 'db_conn.php';
header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
$message = trim($input['message'] ?? '');
$history = $input['history'] ?? [];

if (empty($message)) {
    echo json_encode(['reply' => "Please type a message so I can help you!", 'quickReplies' => []]);
    exit;
}
if (mb_strlen($message) > 1000 || !is_array($history) || count($history) > 20) {
    http_response_code(413);
    echo json_encode(['reply' => 'Please shorten your message and try again.', 'quickReplies' => []]);
    exit;
}

$now = time();
$_SESSION['chatbot_requests'] = array_values(array_filter(
    $_SESSION['chatbot_requests'] ?? [],
    static fn($timestamp) => is_int($timestamp) && $timestamp > $now - 60
));
if (count($_SESSION['chatbot_requests']) >= 20) {
    http_response_code(429);
    echo json_encode(['reply' => 'Too many requests. Please wait a moment and try again.', 'quickReplies' => []]);
    exit;
}
$_SESSION['chatbot_requests'][] = $now;

// ── Gemini API key & Model ──
$geminiKey = getenv('GEMINI_API_KEY') ?: '';
$dbKeyRes = $conn->query("SELECT meta_value FROM system_info WHERE meta_field = 'gemini_api_key'");
if ($dbKeyRes && $dbKeyRes->num_rows > 0) {
    $row = $dbKeyRes->fetch_assoc();
    if (!empty($row['meta_value'])) {
        $geminiKey = $row['meta_value'];
    }
}

$geminiModel = getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash';
$dbModelRes = $conn->query("SELECT meta_value FROM system_info WHERE meta_field = 'gemini_model'");
if ($dbModelRes && $dbModelRes->num_rows > 0) {
    $row = $dbModelRes->fetch_assoc();
    if (!empty($row['meta_value'])) {
        $geminiModel = $row['meta_value'];
    }
}

// ── Fetch products from DB ──
$productInfo = [];
$res = $conn->query("SELECT p.product_name, p.description, p.unit FROM product p WHERE p.is_active = 1 ORDER BY p.product_name ASC");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $entry = $r['product_name'];
        if (!empty($r['description'])) $entry .= ' - ' . $r['description'];
        if (!empty($r['unit'])) $entry .= ' (Unit: ' . $r['unit'] . ')';
        $productInfo[] = $entry;
    }
}

// ── Fetch variants with prices ──
$variantInfo = [];
$vRes = $conn->query("SELECT pv.variant_name, pv.size, pv.price, p.product_name 
    FROM product_variants pv 
    JOIN product p ON pv.product_id = p.product_id 
    WHERE pv.is_active = 1 ORDER BY p.product_name, pv.variant_name");
if ($vRes) {
    while ($v = $vRes->fetch_assoc()) {
        $line = $v['product_name'] . ' > ' . $v['variant_name'];
        if (!empty($v['size'])) $line .= ' (' . $v['size'] . ')';
        if (!empty($v['price'])) $line .= ' - ₱' . number_format($v['price'], 2);
        $variantInfo[] = $line;
    }
}

// ── Fetch customer orders if logged in ──
$orderInfo = '';
$orderCards = [];
$customerId = $_SESSION['user_id'] ?? null;
$customerName = $_SESSION['username'] ?? 'Guest';
if ($customerId) {
    $oRes = $conn->prepare("SELECT product_name, variant_name, size, quantity, price, status, payment_mode, down_payment_amount, created_at, batch_id
        FROM customer_orders WHERE customer_id = ? AND status != 'In Cart' ORDER BY created_at DESC LIMIT 10");
    $oRes->bind_param('i', $customerId);
    $oRes->execute();
    $oResult = $oRes->get_result();
    $orders = [];
    while ($o = $oResult->fetch_assoc()) {
        $orders[] = '- ' . $o['product_name'] 
            . (!empty($o['variant_name']) ? ' (' . $o['variant_name'] . ')' : '')
            . ' x' . $o['quantity'] 
            . ' | ₱' . number_format($o['price'], 2) 
            . ' | Status: ' . $o['status'] 
            . ' | Ordered: ' . date('M j, Y', strtotime($o['created_at']));
        
        $orderCards[] = [
            'product' => $o['product_name'],
            'variant' => $o['variant_name'] ?? '',
            'size' => $o['size'] ?? '',
            'qty' => (int)$o['quantity'],
            'price' => number_format($o['price'], 2),
            'status' => $o['status'],
            'payment' => $o['payment_mode'] ?? '',
            'down' => $o['down_payment_amount'] ? number_format($o['down_payment_amount'], 2) : '',
            'date' => date('M j, Y', strtotime($o['created_at'])),
            'batch' => $o['batch_id'] ?? ''
        ];
    }
    if (!empty($orders)) {
        $orderInfo = "\n\nCURRENT CUSTOMER ORDERS for {$customerName}:\n" . implode("\n", $orders);
    } else {
        $orderInfo = "\n\nThis customer ({$customerName}) has no active orders yet.";
    }
}

$productsList = !empty($productInfo) ? implode("\n", $productInfo) : 'No products loaded';
$variantsList = !empty($variantInfo) ? implode("\n", $variantInfo) : 'No variants loaded';

// ── Build system prompt ──
$systemPrompt = "You are the AgriFeeds Digital Assistant, a friendly and helpful AI chatbot for AgriFeeds Digital located in Toril, Davao City.

ABOUT THE SHOP:
- AgriFeeds Digital is an online marketplace connecting farmers and livestock raisers with feed suppliers in Toril, Davao City
- Product categories include Commercial Feeds (Bulk), Retail Feeds & Supplements, Veterinary Medicines, and Other Agricultural Products
- Listings may include swine and poultry feed sacks, retail feed bags, premixes, vitamins, dewormers, antibiotics, vaccines, additives, feeders, drinkers, and livestock syringes
- Partner merchants confirm product formulation, package, stock, price, and preparation before an order is fulfilled
- Customers coordinate pickup or delivery after merchant confirmation
- Business Hours: Monday-Saturday 8:00 AM - 6:00 PM, Sunday Closed
- Contact: +63 9XX-XXX-XXXX | hello@agrifeedsdigital.com
- Online orders accepted 24/7 through the website

AVAILABLE PRODUCTS:
{$productsList}

PRODUCT VARIANTS & PRICES:
{$variantsList}

HOW TO ORDER:
1. Create an Account - Register on the website with name, email, and password
2. Browse feed, supplement, veterinary, and farm equipment listings
3. Check the product unit, listed stock, and price; ask the seller to confirm current availability
4. Select the product and quantity, then submit the order
5. The partner merchant confirms the requested products and prepares the order
6. Choose pickup or delivery and a payment method during checkout
7. Follow order updates and contact the seller through Messages if needed

ORDER STATUS FLOW:
Order Placed → Order Confirmed → Preparing Order → Ready for Pickup or Delivery → Completed
(Orders can also be Cancelled)

PAYMENT OPTIONS:
- Choose GCash, Bank Transfer, or Cash on Delivery during checkout
- GCash and Bank Transfer payments require a reference number and staff verification
- Cash on Delivery is paid at pickup or delivery
- Never request or accept payment through the messaging system
{$orderInfo}

RULES:
- Be friendly, concise, and helpful
- Use emojis sparingly to keep it engaging
- If asked about specific pricing, refer to the variant prices listed above
- If a product is not in the list, say we don't currently offer it but they can message the admin
- For order status questions, refer to their order data above
- If the customer is not logged in, encourage them to log in or create an account
- You can understand and respond in both English and Filipino/Bisaya
- Keep responses concise (2-4 short paragraphs max)
- Always suggest relevant quick reply options at the end
- Format quick replies as a JSON array in the last line like: [QUICK_REPLIES: option1, option2, option3]";

// ── Build messages for Gemini ──
$contents = [];

// Add conversation history (last 10 messages max)
$historySlice = array_slice($history, -10);
foreach ($historySlice as $h) {
    $role = ($h['role'] === 'user') ? 'user' : 'model';
    $contents[] = ['role' => $role, 'parts' => [['text' => $h['text']]]];
}

// Add current user message
$contents[] = ['role' => 'user', 'parts' => [['text' => $message]]];

// ── Call Gemini API ──
$geminiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/' . $geminiModel . ':generateContent?key=' . urlencode($geminiKey);

$payload = [
    'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
    'contents' => $contents,
    'generationConfig' => [
        'temperature' => 0.7,
        'maxOutputTokens' => 512,
    ]
];

$ch = curl_init($geminiUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_TIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => true,
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

// ── Parse response ──
$reply = '';
$quickReplies = ['Services', 'How to Order', 'My Orders', 'Contact'];

if ($curlErr || $httpCode !== 200) {
    $reply = "I'm having trouble connecting right now. Please try again in a moment! 🔄";
} else {
    $data = json_decode($response, true);
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    
    if (empty($text)) {
        $reply = "I'm sorry, I couldn't generate a response. Please try rephrasing your question! 🤔";
    } else {
        // Extract quick replies if present
        if (preg_match('/\[QUICK_REPLIES:\s*(.+?)\]\s*$/', $text, $m)) {
            $text = preg_replace('/\[QUICK_REPLIES:\s*.+?\]\s*$/', '', $text);
            $quickReplies = array_map('trim', explode(',', $m[1]));
        }
        $reply = trim($text);
    }
}

// ── Detect order-tracking queries and attach order cards ──
$msgLower = strtolower($message);
$isOrderQuery = preg_match('/(track|order|status|progress|my order|orders|aking order|update|where.*order|ano.*status)/i', $msgLower);
$responseData = [
    'reply' => $reply,
    'quickReplies' => $quickReplies
];

if ($isOrderQuery && !empty($orderCards) && $customerId) {
    $responseData['orderCards'] = $orderCards;
}

echo json_encode($responseData);
