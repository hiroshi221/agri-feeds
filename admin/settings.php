<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once '../db_conn.php';
require_once 'check_admin.php';
require_once '../csrf_helper.php';
require_once '../checkout_pricing_helper.php';
require_once '../bank_transfer_config.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
}

// AJAX: Test Gemini Connection
if (isset($_GET['test_gemini'])) {
    header('Content-Type: application/json');
    $api_key = trim($_GET['test_gemini']);
    $model = trim($_GET['model'] ?? 'gemini-2.5-flash');
    if (empty($api_key)) {
        echo json_encode(['status' => 'failed', 'msg' => 'API Key is required']);
        exit;
    }
    
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . $api_key;
    $data = [
        'contents' => [
            [
                'parts' => [
                    ['text' => 'Say "Connection successful!" in one sentence.']
                ]
            ]
        ]
    ];
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200) {
        $result = json_decode($response, true);
        if (isset($result['candidates'])) {
            echo json_encode(['status' => 'success', 'msg' => 'Gemini API connected successfully!']);
        } else {
            echo json_encode(['status' => 'failed', 'msg' => 'Invalid API response from Gemini']);
        }
    } else {
        echo json_encode(['status' => 'failed', 'msg' => 'Connection failed (HTTP ' . $httpCode . ')']);
    }
    exit;
}

$msg = '';

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'save_admin_phone') {
        $adminPhone = trim($_POST['admin_phone'] ?? '');
        if ($adminPhone !== '' && strlen(preg_replace('/\D+/', '', $adminPhone)) < 7) {
            $msg = 'error:Enter a valid mobile number';
        } else {
            $stmt = $conn->prepare('UPDATE admins SET phone = ? WHERE id = ?');
            $stmt->bind_param('si', $adminPhone, $_SESSION['admin_id']);
            $stmt->execute();
            $msg = 'success:Admin mobile number saved';
        }
    } elseif ($_POST['action'] === 'add_admin') {
        $email = trim($_POST['email']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $check = $conn->prepare("SELECT id FROM admins WHERE username = ?");
        $check->bind_param('s', $email);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $msg = 'error:Email already exists';
        } else {
            $stmt = $conn->prepare("INSERT INTO admins (username, password) VALUES (?, ?)");
            $stmt->bind_param('ss', $email, $password);
            $stmt->execute();
            $msg = 'success:Admin added successfully';
        }
    } elseif ($_POST['action'] === 'save_gemini') {
        $key = trim($_POST['gemini_api_key'] ?? '');
        $model = trim($_POST['gemini_model'] ?? 'gemini-2.5-flash');
        
        $success = true;
        $stmt = $conn->prepare("INSERT INTO system_info (meta_field, meta_value) VALUES ('gemini_api_key', ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)");
        if ($stmt) {
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $stmt->close();
        } else {
            $success = false;
        }
        
        $stmt2 = $conn->prepare("INSERT INTO system_info (meta_field, meta_value) VALUES ('gemini_model', ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)");
        if ($stmt2) {
            $stmt2->bind_param('s', $model);
            $stmt2->execute();
            $stmt2->close();
        } else {
            $success = false;
        }
        
        if ($success) {
            $msg = 'success:Gemini AI settings saved successfully';
        } else {
            $msg = 'error:Failed to save settings';
        }
    } elseif ($_POST['action'] === 'save_checkout_pricing') {
        $config = [
            'down_payment_cutoff' => filter_var($_POST['down_payment_cutoff'] ?? null, FILTER_VALIDATE_FLOAT),
            'down_payment_low_rate' => filter_var($_POST['down_payment_low_rate'] ?? null, FILTER_VALIDATE_FLOAT),
            'down_payment_high_rate' => filter_var($_POST['down_payment_high_rate'] ?? null, FILTER_VALIDATE_FLOAT),
            'delivery_fee' => filter_var($_POST['delivery_fee'] ?? null, FILTER_VALIDATE_FLOAT),
        ];
        $validConfig = !in_array(false, $config, true)
            && $config['down_payment_cutoff'] > 0
            && $config['down_payment_low_rate'] > 0
            && $config['down_payment_low_rate'] <= 100
            && $config['down_payment_high_rate'] > 0
            && $config['down_payment_high_rate'] <= 100
            && $config['delivery_fee'] >= 0;

        if (!$validConfig) {
            $msg = 'error:Enter a positive cutoff and down-payment rates from 0.01% to 100%; delivery fee cannot be negative.';
        } else {
            try {
                saveCheckoutPricingConfig($conn, $config);
                $msg = 'success:Checkout pricing settings saved';
            } catch (Throwable $error) {
                error_log('Checkout pricing settings save failed: ' . $error->getMessage());
                $msg = 'error:Unable to save checkout pricing settings';
            }
        }
    } elseif ($_POST['action'] === 'save_bank_transfer_settings') {
        $bankInputNames = ['bank_name', 'account_name', 'account_number', 'qr_image'];
        $bankInputsAreValid = true;
        foreach ($bankInputNames as $inputName) {
            if (isset($_POST[$inputName]) && !is_string($_POST[$inputName])) {
                $bankInputsAreValid = false;
            }
        }
        $bankSettings = [
            'bank_transfer_bank_name' => is_string($_POST['bank_name'] ?? null) ? trim($_POST['bank_name']) : '',
            'bank_transfer_account_name' => is_string($_POST['account_name'] ?? null) ? trim($_POST['account_name']) : '',
            'bank_transfer_account_number' => is_string($_POST['account_number'] ?? null) ? trim($_POST['account_number']) : '',
            'bank_transfer_qr_image' => is_string($_POST['qr_image'] ?? null) ? trim($_POST['qr_image']) : '',
        ];
        $deadlineHours = filter_var($_POST['deadline_hours'] ?? null, FILTER_VALIDATE_INT);
        $requiredBankDetails = array_slice($bankSettings, 0, 3);
        $providedBankDetailCount = count(array_filter($requiredBankDetails, static function ($value) {
            return $value !== '';
        }));
        $qrPathIsSafe = $bankSettings['bank_transfer_qr_image'] === ''
            || (strpos($bankSettings['bank_transfer_qr_image'], '..') === false
                && !preg_match('/^(?:[a-z][a-z0-9+.-]*:|\\/|\\\\)/i', $bankSettings['bank_transfer_qr_image']));

        if (!$bankInputsAreValid) {
            $msg = 'error:Bank transfer settings must be entered as text.';
        } elseif ($providedBankDetailCount > 0 && $providedBankDetailCount < 3) {
            $msg = 'error:Enter the bank name, account name, and account number together, or clear all three to disable bank transfer.';
        } elseif ($deadlineHours === false || $deadlineHours < 1 || $deadlineHours > 168) {
            $msg = 'error:Payment deadline must be between 1 and 168 hours.';
        } elseif (!$qrPathIsSafe) {
            $msg = 'error:QR image must be a relative path inside the website, such as uploads/bank-transfer-qr.png.';
        } else {
            $bankSettings['bank_transfer_deadline_hours'] = (string)$deadlineHours;
            if (!$conn->begin_transaction()) {
                $msg = 'error:Unable to start saving bank transfer settings.';
            } else {
                try {
                    $saveBankSetting = $conn->prepare('INSERT INTO system_info (meta_field, meta_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)');
                    if (!$saveBankSetting) {
                        throw new RuntimeException('Unable to prepare bank transfer settings.');
                    }
                    foreach ($bankSettings as $field => $value) {
                        $saveBankSetting->bind_param('ss', $field, $value);
                        if (!$saveBankSetting->execute()) {
                            throw new RuntimeException('Unable to write bank transfer settings.');
                        }
                    }
                    $saveBankSetting->close();
                    if (!$conn->commit()) {
                        throw new RuntimeException('Unable to commit bank transfer settings.');
                    }
                    $msg = 'success:Bank transfer settings saved. The customer checkout will use these account details.';
                } catch (Throwable $error) {
                    $conn->rollback();
                    error_log('Bank transfer settings save failed: ' . $error->getMessage());
                    $msg = 'error:Unable to save bank transfer settings.';
                }
            }
        }
    }
}

// Fetch admins
$admins = [];
$adminsRes = $conn->query("SELECT id, username, phone, created_at FROM admins ORDER BY id");
while ($r = $adminsRes->fetch_assoc()) $admins[] = $r;
$currentAdminPhone = '';
foreach ($admins as $admin) {
    if ((int)$admin['id'] === (int)$_SESSION['admin_id']) {
        $currentAdminPhone = $admin['phone'] ?? '';
        break;
    }
}

// Fetch Gemini settings
$dbKeyRes = $conn->query("SELECT meta_value FROM system_info WHERE meta_field = 'gemini_api_key'");
$currentGeminiKey = ($dbKeyRes && $dbKeyRes->num_rows > 0) ? $dbKeyRes->fetch_assoc()['meta_value'] : '';

$dbModelRes = $conn->query("SELECT meta_value FROM system_info WHERE meta_field = 'gemini_model'");
$currentGeminiModel = ($dbModelRes && $dbModelRes->num_rows > 0) ? $dbModelRes->fetch_assoc()['meta_value'] : 'gemini-2.5-flash';
$checkoutPricing = loadCheckoutPricingConfig($conn);
$bankTransferSettings = bankTransferConfig($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - AgriFeeds Digital Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>body { font-family: 'Inter', sans-serif; }</style>
</head>
<body class="bg-gray-50 admin-page">

<?php include 'sidebar.php'; ?>

<main class="ml-64 p-8 min-h-screen">
    <div class="mb-8">
        <h1 class="text-2xl font-bold text-gray-900">Settings</h1>
        <p class="text-gray-500 text-sm mt-1">Manage admin accounts and system settings</p>
        <a href="#bank-transfer-settings" class="inline-flex mt-3 px-4 py-2 rounded-lg text-sm font-semibold text-white" style="background:#ff6b35;">Configure Bank Transfer</a>
    </div>

    <?php if ($msg): 
        $parts = explode(':', $msg, 2);
    ?>
        <script>document.addEventListener('DOMContentLoaded', () => showToast('<?= $parts[0] === 'success' ? 'Success!' : 'Error!' ?>', '<?= addslashes(htmlspecialchars($parts[1])) ?>', '<?= $parts[0] === 'success' ? 'success' : 'error' ?>'));</script>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl stat-card p-6">
            <h3 class="text-lg font-semibold text-gray-900 mb-2">Admin Order Notifications</h3>
            <p class="text-gray-500 text-xs mb-4">New orders will be sent to this mobile number by SMS when an SMS gateway is configured.</p>
            <form method="POST" class="space-y-4">
                <input type="hidden" name="action" value="save_admin_phone">
                <label class="block text-sm font-medium text-gray-700">Mobile Number</label>
                <input type="text" name="admin_phone" value="<?= htmlspecialchars($currentAdminPhone, ENT_QUOTES) ?>" placeholder="09XX-XXX-XXXX" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                <button type="submit" class="w-full py-2.5 rounded-lg text-white text-sm font-semibold" style="background:#ff6b35;">Save Mobile Number</button>
            </form>
        </div>

        <!-- Add Admin -->
        <div class="bg-white rounded-xl stat-card p-6">
            <h3 class="text-lg font-semibold text-gray-900 mb-4">Add New Admin</h3>
            <form method="POST" class="space-y-4">
                <input type="hidden" name="action" value="add_admin">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Email</label>
                    <input type="email" name="email" required class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Password</label>
                    <input type="password" name="password" required minlength="6" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg text-white text-sm font-semibold" style="background:#ff6b35;">Add Admin</button>
            </form>
        </div>

        <!-- Admin List -->
        <div class="bg-white rounded-xl stat-card p-6">
            <h3 class="text-lg font-semibold text-gray-900 mb-4">Admin Accounts</h3>
            <div class="space-y-3">
                <?php foreach ($admins as $a): ?>
                <div class="flex items-center justify-between py-3 border-b border-gray-100 last:border-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-full flex items-center justify-center text-white text-xs font-bold" style="background:hsl(222 47% 11%);">
                            <?= strtoupper(substr($a['username'], 0, 1)) ?>
                        </div>
                        <div>
                            <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($a['username']) ?></div>
                            <div class="text-xs text-gray-400">Joined <?= date('M d, Y', strtotime($a['created_at'])) ?></div>
                        </div>
                    </div>
                    <span class="text-xs px-2.5 py-1 rounded-full bg-green-50 text-green-600 font-medium">Active</span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl stat-card p-6 mt-6">
        <h3 class="text-lg font-semibold text-gray-900 mb-2">Checkout Pricing</h3>
        <p class="text-gray-500 text-xs mb-4">Configure GCash down-payment rates and the flat delivery fee. Delivery zones are not configured; the fee applies equally to all delivery addresses.</p>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="save_checkout_pricing">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <label class="block text-sm font-medium text-gray-700">
                    Low-cost order cutoff (₱)
                    <input type="number" name="down_payment_cutoff" min="0.01" step="0.01" required value="<?= htmlspecialchars(number_format($checkoutPricing['down_payment_cutoff'], 2, '.', ''), ENT_QUOTES) ?>" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                    <span class="block mt-1 text-xs font-normal text-gray-500">Orders at or below this total use the lower rate.</span>
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    GCash down-payment rate at or below cutoff (%)
                    <input type="number" name="down_payment_low_rate" min="0.01" max="100" step="0.01" required value="<?= htmlspecialchars(number_format($checkoutPricing['down_payment_low_rate'], 2, '.', ''), ENT_QUOTES) ?>" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    GCash down-payment rate above cutoff (%)
                    <input type="number" name="down_payment_high_rate" min="0.01" max="100" step="0.01" required value="<?= htmlspecialchars(number_format($checkoutPricing['down_payment_high_rate'], 2, '.', ''), ENT_QUOTES) ?>" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    Flat delivery fee (₱)
                    <input type="number" name="delivery_fee" min="0" step="0.01" required value="<?= htmlspecialchars(number_format($checkoutPricing['delivery_fee'], 2, '.', ''), ENT_QUOTES) ?>" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                    <span class="block mt-1 text-xs font-normal text-gray-500">Current default is ₱0.00. No location-based fees are applied.</span>
                </label>
            </div>
            <button type="submit" class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90" style="background:#ff6b35;">Save Checkout Pricing</button>
        </form>
    </div>

    <div id="bank-transfer-settings" class="bg-white rounded-xl stat-card p-6 mt-6">
        <h3 class="text-lg font-semibold text-gray-900 mb-2">Bank Transfer Payment Details</h3>
        <p class="text-gray-500 text-sm mb-4">
            <?= $bankTransferSettings['bank_name'] !== '' && $bankTransferSettings['account_name'] !== '' && $bankTransferSettings['account_number'] !== ''
                ? 'Bank Transfer is enabled in customer checkout. These are the receiving details customers will see.'
                : 'Bank Transfer is currently unavailable in customer checkout. Enter the real receiving account below to enable it; do not use placeholder details.' ?>
        </p>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="save_bank_transfer_settings">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <label class="block text-sm font-medium text-gray-700">
                    Bank name
                    <input type="text" name="bank_name" maxlength="120" value="<?= htmlspecialchars($bankTransferSettings['bank_name'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Your bank or e-wallet name" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    Account name
                    <input type="text" name="account_name" maxlength="120" value="<?= htmlspecialchars($bankTransferSettings['account_name'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Name registered to the account" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    Account number
                    <input type="text" name="account_number" maxlength="80" value="<?= htmlspecialchars($bankTransferSettings['account_number'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Receiving account number" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    Optional QR image path
                    <input type="text" name="qr_image" maxlength="255" value="<?= htmlspecialchars($bankTransferSettings['qr_image'], ENT_QUOTES, 'UTF-8') ?>" placeholder="uploads/bank-transfer-qr.png" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                    <span class="block mt-1 text-xs font-normal text-gray-500">Upload the QR image into the website first, then enter its relative path.</span>
                </label>
                <label class="block text-sm font-medium text-gray-700">
                    Payment deadline (hours)
                    <input type="number" name="deadline_hours" min="1" max="168" step="1" required value="<?= (int)$bankTransferSettings['deadline_hours'] ?>" class="mt-1 w-full px-4 py-2.5 border border-gray-200 rounded-lg text-sm">
                    <span class="block mt-1 text-xs font-normal text-gray-500">Orders unpaid after this many hours are cancelled.</span>
                </label>
            </div>
            <button type="submit" class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90" style="background:#ff6b35;">Save Bank Transfer Details</button>
        </form>
    </div>

    <!-- Gemini AI Configuration -->
    <div class="bg-white rounded-xl stat-card p-6 mt-6">
        <h3 class="text-lg font-semibold text-gray-900 mb-2">🤖 Google Gemini AI (Chatbot)</h3>
        <p class="text-gray-500 text-xs mb-4">Configure the Gemini API key and model used by the customer assistant chatbot</p>
        
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="save_gemini">
            
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Gemini API Key</label>
                    <input type="text" name="gemini_api_key" id="gemini_api_key" value="<?= htmlspecialchars($currentGeminiKey) ?>" placeholder="AIzaSy..." class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Gemini Model</label>
                    <select name="gemini_model" id="gemini_model" class="w-full px-4 py-2.5 border border-gray-200 rounded-lg focus:outline-none focus:border-orange-400 text-sm bg-white">
                        <option value="gemini-2.5-flash" <?= $currentGeminiModel === 'gemini-2.5-flash' ? 'selected' : '' ?>>gemini-2.5-flash (Latest)</option>
                        <option value="gemini-2.0-flash" <?= $currentGeminiModel === 'gemini-2.0-flash' ? 'selected' : '' ?>>gemini-2.0-flash</option>
                        <option value="gemini-1.5-flash" <?= $currentGeminiModel === 'gemini-1.5-flash' ? 'selected' : '' ?>>gemini-1.5-flash</option>
                    </select>
                </div>
            </div>
            
            <div class="flex items-center justify-between pt-2">
                <div class="flex items-center gap-3">
                    <button type="button" onclick="testGeminiConnection()" class="px-4 py-2.5 border border-gray-200 rounded-lg text-slate-700 text-sm font-semibold hover:bg-slate-50 flex items-center gap-2">
                        <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
                        Test Connection
                    </button>
                    <span id="gemini-test-result" class="text-sm font-medium"></span>
                </div>
                <button type="submit" class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90" style="background:#ff6b35;">Save AI Settings</button>
            </div>
        </form>
    </div>
</main>

<script>
function testGeminiConnection() {
    const key = document.getElementById('gemini_api_key').value.trim();
    const model = document.getElementById('gemini_model').value;
    const resultSpan = document.getElementById('gemini-test-result');
    
    if (!key) {
        resultSpan.className = 'text-red-500 text-sm font-medium';
        resultSpan.textContent = 'Please enter API Key first';
        return;
    }
    
    resultSpan.className = 'text-blue-500 text-sm font-medium';
    resultSpan.textContent = 'Testing connection...';
    
    fetch(`settings.php?test_gemini=${encodeURIComponent(key)}&model=${encodeURIComponent(model)}`)
        .then(res => res.json())
        .then(data => {
            if (data.status === 'success') {
                resultSpan.className = 'text-green-600 text-sm font-medium';
                resultSpan.textContent = '✅ Connected successfully!';
            } else {
                resultSpan.className = 'text-red-500 text-sm font-medium';
                resultSpan.textContent = '❌ ' + data.msg;
            }
        })
        .catch(() => {
            resultSpan.className = 'text-red-500 text-sm font-medium';
            resultSpan.textContent = '❌ Request failed';
        });
}
</script>
</body>
</html>
