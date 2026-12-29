<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/check_admin.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../merchant_portal_service.php';
$checkoutDeliveryConfig = require __DIR__ . '/../checkout_delivery_config.php';

function validatePartnerDocument(array $file, string $label, array $allowedTypes): ?string
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return $label . ' upload is required.';
    }
    if (($file['size'] ?? 0) < 1 || $file['size'] > 5242880) {
        return $label . ' must be 5 MB or smaller.';
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowedTypes[$mime])) {
        return $label . ' must be a PDF, JPG, PNG, or WebP file.';
    }
    if (str_starts_with($mime, 'image/') && @getimagesize($file['tmp_name']) === false) {
        return $label . ' is not a valid image.';
    }
    if ($mime === 'application/pdf' && file_get_contents($file['tmp_name'], false, null, 0, 5) !== '%PDF-') {
        return $label . ' is not a valid PDF.';
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $accountAction = (string)($_POST['action'] ?? '');
    if (in_array($accountAction, ['create_merchant_login', 'reset_merchant_password', 'disable_merchant_login'], true)) {
        $merchantId = filter_var($_POST['merchant_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$merchantId || $merchantId < 1) {
            http_response_code(400);
            exit('Select a valid partner store.');
        }

        $temporaryPassword = null;
        try {
            $conn->begin_transaction();
            $storeStmt = $conn->prepare('SELECT merchant_id, business_name, email, status FROM partner_stores WHERE merchant_id = ? FOR UPDATE');
            if (!$storeStmt) {
                throw new RuntimeException('Unable to prepare partner login check.');
            }
            $storeStmt->bind_param('i', $merchantId);
            if (!$storeStmt->execute()) {
                throw new RuntimeException('Unable to load the partner store.');
            }
            $store = $storeStmt->get_result()->fetch_assoc();
            if (!$store) {
                throw new RuntimeException('The partner store no longer exists.');
            }

            $accountStmt = $conn->prepare('SELECT account_id, email, is_active FROM merchant_accounts WHERE merchant_id = ? FOR UPDATE');
            if (!$accountStmt) {
                throw new RuntimeException('Unable to prepare merchant account check.');
            }
            $accountStmt->bind_param('i', $merchantId);
            if (!$accountStmt->execute()) {
                throw new RuntimeException('Unable to load the merchant account.');
            }
            $account = $accountStmt->get_result()->fetch_assoc();

            if ($accountAction === 'create_merchant_login') {
                $email = trim((string)($store['email'] ?? ''));
                if ($store['status'] !== 'active') {
                    throw new DomainException('Merchant logins can only be created for active stores.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Add a valid email address to the partner store before creating a login.');
                }
                if ($account) {
                    throw new DomainException('This partner store already has a merchant login. Use Reset password instead.');
                }
                $temporaryPassword = merchantPortalTemporaryPassword();
                $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
                $createStmt = $conn->prepare('INSERT INTO merchant_accounts (merchant_id, email, password_hash, is_active, must_change_password) VALUES (?, ?, ?, 1, 1)');
                if (!$createStmt) {
                    throw new RuntimeException('Unable to prepare merchant login creation.');
                }
                $createStmt->bind_param('iss', $merchantId, $email, $passwordHash);
                if (!$createStmt->execute()) {
                    throw new RuntimeException('Unable to create the merchant login.');
                }
            } elseif ($accountAction === 'reset_merchant_password') {
                if (!$account) {
                    throw new DomainException('Create a merchant login before resetting its password.');
                }
                $temporaryPassword = merchantPortalTemporaryPassword();
                $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
                $resetStmt = $conn->prepare('UPDATE merchant_accounts SET password_hash = ?, must_change_password = 1, failed_attempts = 0, locked_until = NULL WHERE merchant_id = ?');
                if (!$resetStmt) {
                    throw new RuntimeException('Unable to prepare merchant password reset.');
                }
                $resetStmt->bind_param('si', $passwordHash, $merchantId);
                if (!$resetStmt->execute()) {
                    throw new RuntimeException('Unable to reset the merchant password.');
                }
            } else {
                if (!$account) {
                    throw new DomainException('This partner store does not have a merchant login.');
                }
                $disableStmt = $conn->prepare('UPDATE merchant_accounts SET is_active = 0 WHERE merchant_id = ?');
                if (!$disableStmt) {
                    throw new RuntimeException('Unable to prepare merchant login disable.');
                }
                $disableStmt->bind_param('i', $merchantId);
                if (!$disableStmt->execute()) {
                    throw new RuntimeException('Unable to disable the merchant login.');
                }
            }

            $auditDetails = json_encode([
                'business_name' => $store['business_name'],
                'email' => $accountAction === 'create_merchant_login' ? $store['email'] : ($account['email'] ?? ''),
            ], JSON_THROW_ON_ERROR);
            $auditStmt = $conn->prepare('INSERT INTO merchant_account_audit (merchant_id, admin_id, action, details_json) VALUES (?, ?, ?, ?)');
            if (!$auditStmt) {
                throw new RuntimeException('Unable to prepare merchant account audit entry.');
            }
            $adminId = (int)$_SESSION['admin_id'];
            $auditStmt->bind_param('iiss', $merchantId, $adminId, $accountAction, $auditDetails);
            if (!$auditStmt->execute()) {
                throw new RuntimeException('Unable to record merchant account audit entry.');
            }
            $conn->commit();

            if ($temporaryPassword !== null) {
                $_SESSION['merchant_credential_notice'] = [
                    'email' => $accountAction === 'create_merchant_login' ? (string)$store['email'] : (string)$account['email'],
                    'password' => $temporaryPassword,
                    'action' => $accountAction,
                ];
            } else {
                $_SESSION['merchant_account_message'] = 'Merchant login disabled.';
            }
            header('Location: partners.php');
            exit;
        } catch (DomainException $error) {
            $conn->rollback();
            $_SESSION['merchant_account_error'] = $error->getMessage();
            header('Location: partners.php');
            exit;
        } catch (Throwable $error) {
            $conn->rollback();
            error_log('Merchant account action failed for store ' . $merchantId . ': ' . $error->getMessage());
            $_SESSION['merchant_account_error'] = 'Unable to update the merchant login. Check the database migration and server log.';
            header('Location: partners.php');
            exit;
        }
    }

    $merchantId = (int)($_POST['merchant_id'] ?? 0);
    $businessName = trim($_POST['business_name'] ?? '');
    $partnerType = $_POST['partner_type'] ?? 'Agrivet Store';
    $contactName = trim($_POST['contact_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $latitudeInput = trim($_POST['latitude'] ?? '');
    $longitudeInput = trim($_POST['longitude'] ?? '');
    $latitude = $latitudeInput === '' ? null : filter_var($latitudeInput, FILTER_VALIDATE_FLOAT);
    $longitude = $longitudeInput === '' ? null : filter_var($longitudeInput, FILTER_VALIDATE_FLOAT);
    $status = $merchantId > 0 ? ($_POST['status'] ?? 'pending') : 'active';
    $allowedDocumentTypes = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $storedDocuments = [];

    if (
        $businessName === ''
        || !in_array($partnerType, ['Agrivet Store', 'Supplier', 'Cooperative'], true)
        || !in_array($status, ['pending', 'active', 'suspended'], true)
    ) {
        http_response_code(400);
        exit('A business name, valid partner type, and valid partner status are required.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        exit('Enter a valid partner email address.');
    }
    if (($latitudeInput === '') !== ($longitudeInput === '')
        || ($latitudeInput !== '' && ($latitude === false || $latitude < -90 || $latitude > 90))
        || ($longitudeInput !== '' && ($longitude === false || $longitude < -180 || $longitude > 180))) {
        http_response_code(400);
        exit('Enter both valid store coordinates, or leave both blank.');
    }
    if ($status === 'active' && ($latitude === null || $longitude === null)) {
        http_response_code(400);
        exit('Set the verified store map pin before activating this partner.');
    }

    if ($merchantId === 0) {
        foreach (['business_permit' => 'Business permit', 'licenses' => 'Applicable licenses and certifications'] as $field => $label) {
            $uploadError = validatePartnerDocument($_FILES[$field] ?? [], $label, $allowedDocumentTypes);
            if ($uploadError !== null) {
                http_response_code(400);
                exit(htmlspecialchars($uploadError, ENT_QUOTES, 'UTF-8'));
            }
        }
    }

    if ($merchantId > 0) {
        $stmt = $conn->prepare('UPDATE partner_stores SET business_name=?, partner_type=?, contact_name=?, email=?, phone=?, address=?, latitude=?, longitude=?, status=? WHERE merchant_id=?');
        $stmt->bind_param('ssssssddsi', $businessName, $partnerType, $contactName, $email, $phone, $address, $latitude, $longitude, $status, $merchantId);
    } else {
        $documentDirectory = __DIR__ . '/../uploads/partner_documents';
        if (!is_dir($documentDirectory) && !mkdir($documentDirectory, 0750, true) && !is_dir($documentDirectory)) {
            error_log('Partner document directory could not be created.');
            http_response_code(500);
            exit('Unable to store partner documents right now.');
        }
        foreach (['business_permit', 'licenses'] as $field) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES[$field]['tmp_name']);
            $fileName = bin2hex(random_bytes(24)) . '.' . $allowedDocumentTypes[$mime];
            if (!move_uploaded_file($_FILES[$field]['tmp_name'], $documentDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                foreach ($storedDocuments as $storedDocument) @unlink($documentDirectory . DIRECTORY_SEPARATOR . $storedDocument);
                error_log('Partner document upload could not be stored.');
                http_response_code(500);
                exit('Unable to store partner documents right now.');
            }
            $storedDocuments[$field] = $fileName;
        }

        $stmt = $conn->prepare('INSERT INTO partner_stores (business_name, partner_type, contact_name, email, phone, address, latitude, longitude, status, business_permit_document, licenses_document) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        if ($stmt) {
            $stmt->bind_param('ssssssddsss', $businessName, $partnerType, $contactName, $email, $phone, $address, $latitude, $longitude, $status, $storedDocuments['business_permit'], $storedDocuments['licenses']);
        }
    }
    if (!$stmt || !$stmt->execute()) {
        if ($merchantId === 0) {
            foreach ($storedDocuments as $storedDocument) @unlink(__DIR__ . '/../uploads/partner_documents/' . $storedDocument);
        }
        error_log('Partner store save failed: ' . ($stmt ? $stmt->error : $conn->error));
        http_response_code(500);
        exit('Unable to save partner store. Please try again.');
    }
    header('Location: partners.php?saved=1');
    exit;
}

$partners = [];
$result = $conn->query('SELECT * FROM partner_stores ORDER BY created_at DESC');
if (!$result) {
    error_log('Partner store listing failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load partner stores.');
}
while ($row = $result->fetch_assoc()) $partners[] = $row;
$merchantAccounts = [];
$merchantTableCheck = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
if (!$merchantTableCheck) {
    error_log('Merchant login table check could not be prepared: ' . $conn->error);
    http_response_code(500);
    exit('Unable to check merchant login availability.');
}
$merchantTableName = 'merchant_accounts';
$merchantTableCheck->bind_param('s', $merchantTableName);
if (!$merchantTableCheck->execute()) {
    error_log('Merchant login table check failed: ' . $merchantTableCheck->error);
    http_response_code(500);
    exit('Unable to check merchant login availability.');
}
$merchantAccountTablesReady = (bool)$merchantTableCheck->get_result()->fetch_row();
if ($merchantAccountTablesReady) {
    $accountResult = $conn->query('SELECT merchant_id, email, is_active, must_change_password FROM merchant_accounts');
    if (!$accountResult) {
        error_log('Merchant account listing failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to load merchant login status.');
    }
    while ($account = $accountResult->fetch_assoc()) {
        $merchantAccounts[(int)$account['merchant_id']] = $account;
    }
}
$merchantCredentialNotice = $_SESSION['merchant_credential_notice'] ?? null;
$merchantAccountError = $_SESSION['merchant_account_error'] ?? null;
$merchantAccountMessage = $_SESSION['merchant_account_message'] ?? null;
unset($_SESSION['merchant_credential_notice'], $_SESSION['merchant_account_error'], $_SESSION['merchant_account_message']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Partner Stores - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
    <link rel="stylesheet" href="../js/leaflet/leaflet.css">
</head>
<body class="bg-gray-50 admin-page">
<?php include 'sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <div class="mb-8 flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Partner Agrivet Stores</h1>
            <p class="mt-1 text-sm text-gray-500">Manage suppliers participating in the AgriFeeds marketplace.</p>
        </div>
        <button type="button" onclick="openPartnerModal()" class="rounded-lg px-5 py-2.5 text-sm font-semibold text-white" style="background:#ff6b35; box-shadow:0 4px 14px rgba(255,107,53,0.35);">
            + Add Partner
        </button>
    </div>
    <?php if (isset($_GET['saved'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Partner store saved.</p><?php endif; ?>
    <?php if ($merchantAccountError): ?><p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700"><?= htmlspecialchars($merchantAccountError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if ($merchantAccountMessage): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700"><?= htmlspecialchars($merchantAccountMessage, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if ($merchantCredentialNotice): ?>
    <section class="mb-6 rounded-xl border border-orange-200 bg-orange-50 p-5">
        <h2 class="font-semibold text-orange-900">One-time merchant login credentials</h2>
        <p class="mt-1 text-sm text-orange-800">Copy and securely share these now. The temporary password is shown only once and must be changed on first login.</p>
        <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
            <div><dt class="font-medium">Email</dt><dd><?= htmlspecialchars($merchantCredentialNotice['email'], ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt class="font-medium">Temporary password</dt><dd><code class="select-all"><?= htmlspecialchars($merchantCredentialNotice['password'], ENT_QUOTES, 'UTF-8') ?></code></dd></div>
        </dl>
    </section>
    <?php endif; ?>
    <?php if (!$merchantAccountTablesReady): ?><p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Merchant logins are unavailable until <code>db/add_merchant_portal.sql</code> has been applied by a database administrator.</p><?php endif; ?>
    <section class="space-y-4">
        <h2 class="text-lg font-semibold">Registered Stores</h2>
        <?php if (!$partners): ?><p class="rounded-xl bg-white p-5 text-sm text-gray-500">No partner stores have been registered yet.</p><?php endif; ?>
        <?php foreach ($partners as $partner): ?>
        <details class="rounded-xl border border-gray-200 bg-white p-5">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-3">
                <span class="font-semibold text-gray-900"><?= htmlspecialchars($partner['business_name']) ?> <span class="font-normal text-gray-500">· <?= htmlspecialchars($partner['partner_type'] ?? 'Agrivet Store') ?></span></span>
                <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $partner['status'] === 'active' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700' ?>"><?= htmlspecialchars(ucfirst($partner['status'])) ?></span>
            </summary>
            <form method="post" class="mt-5 grid gap-4 border-t pt-4 md:grid-cols-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                <input type="hidden" name="merchant_id" value="<?= (int)$partner['merchant_id'] ?>">
                <label class="text-sm">Business name
                    <input required name="business_name" maxlength="150" value="<?= htmlspecialchars($partner['business_name']) ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Partner type
                    <select required name="partner_type" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        <?php foreach (['Agrivet Store', 'Supplier', 'Cooperative'] as $type): ?>
                        <option value="<?= htmlspecialchars($type) ?>" <?= ($partner['partner_type'] ?? 'Agrivet Store') === $type ? 'selected' : '' ?>><?= htmlspecialchars($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="text-sm">Representative
                    <input name="contact_name" maxlength="120" value="<?= htmlspecialchars($partner['contact_name'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Email
                    <input type="email" name="email" maxlength="255" value="<?= htmlspecialchars($partner['email'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Contact
                    <input type="tel" name="phone" maxlength="30" value="<?= htmlspecialchars($partner['phone'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm md:col-span-2">Address
                    <textarea name="address" rows="2" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5"><?= htmlspecialchars($partner['address'] ?? '') ?></textarea>
                </label>
                <div class="md:col-span-2">
                    <p class="text-sm font-medium">Store map pin</p>
                    <p class="mt-1 text-xs text-gray-500">Click the map or drag the marker to the exact store entrance. Delivery fees use these coordinates.</p>
                    <div class="partner-store-map mt-2" data-store-map
                        data-latitude="<?= htmlspecialchars((string)($partner['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                        data-longitude="<?= htmlspecialchars((string)($partner['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                        <label class="text-sm">Latitude
                            <input name="latitude" type="number" step="any" min="-90" max="90" value="<?= htmlspecialchars((string)($partner['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" class="partner-coordinate mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        </label>
                        <label class="text-sm">Longitude
                            <input name="longitude" type="number" step="any" min="-180" max="180" value="<?= htmlspecialchars((string)($partner['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" class="partner-coordinate mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        </label>
                    </div>
                </div>
                <?php foreach (['business_permit_document' => 'Business permit', 'licenses_document' => 'Applicable licenses and certifications'] as $documentField => $documentLabel): ?>
                <?php if (!empty($partner[$documentField])): ?>
                <p class="text-sm"><span class="font-medium"><?= htmlspecialchars($documentLabel) ?>:</span> <a class="text-orange-600 underline" target="_blank" rel="noopener" href="partner_document.php?merchant_id=<?= (int)$partner['merchant_id'] ?>&amp;document=<?= rawurlencode($documentField) ?>">View document</a></p>
                <?php endif; ?>
                <?php endforeach; ?>
                <label class="text-sm">Status
                    <select name="status" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                        <?php foreach (['pending' => 'Pending approval', 'active' => 'Active', 'suspended' => 'Suspended'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $partner['status'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="flex items-end"><button class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold">Save Changes</button></div>
            </form>
            <?php if ($merchantAccountTablesReady): ?>
            <?php $account = $merchantAccounts[(int)$partner['merchant_id']] ?? null; ?>
            <section class="mt-5 border-t pt-4">
                <h3 class="font-semibold text-gray-900">Merchant login</h3>
                <?php if ($account): ?>
                <p class="mt-1 text-sm text-gray-600">
                    <?= htmlspecialchars($account['email'], ENT_QUOTES, 'UTF-8') ?> ·
                    <?= (int)$account['is_active'] === 1 ? 'Enabled' : 'Disabled' ?>
                    <?= (int)$account['must_change_password'] === 1 ? ' · Password change required' : '' ?>
                </p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="reset_merchant_password">
                        <input type="hidden" name="merchant_id" value="<?= (int)$partner['merchant_id'] ?>">
                        <button class="rounded-lg border border-orange-300 px-4 py-2 text-sm font-semibold text-orange-700">Reset password</button>
                    </form>
                    <?php if ((int)$account['is_active'] === 1): ?>
                    <form method="post" onsubmit="return confirm('Disable this merchant login?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="disable_merchant_login">
                        <input type="hidden" name="merchant_id" value="<?= (int)$partner['merchant_id'] ?>">
                        <button class="rounded-lg border border-red-300 px-4 py-2 text-sm font-semibold text-red-700">Disable login</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php elseif ($partner['status'] === 'active'): ?>
                <form method="post" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="create_merchant_login">
                    <input type="hidden" name="merchant_id" value="<?= (int)$partner['merchant_id'] ?>">
                    <button class="rounded-lg px-4 py-2 text-sm font-semibold text-white" style="background:#ff6b35">Create merchant login</button>
                </form>
                <?php else: ?>
                <p class="mt-1 text-sm text-gray-500">Activate this store before creating a merchant login.</p>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </details>
        <?php endforeach; ?>
    </section>
</main>
<div id="addPartnerModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-4 backdrop-blur-sm" onclick="if(event.target === this) this.classList.add('hidden')">
    <section role="dialog" aria-modal="true" aria-labelledby="addPartnerTitle" class="partner-application max-h-[90vh] w-full max-w-[540px] overflow-y-auto rounded-2xl p-7 shadow-2xl">
        <div class="mb-5 flex items-start justify-between gap-4">
            <div>
                <h2 id="addPartnerTitle" class="partner-title">Register Partner Store</h2>
                <p class="partner-subtitle">New stores are activated immediately after registration. A verified map pin is required for delivery.</p>
            </div>
            <button type="button" aria-label="Close" onclick="document.getElementById('addPartnerModal').classList.add('hidden')" class="partner-close-btn">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        </div>
        <form method="post" enctype="multipart/form-data" class="partner-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
            <input type="hidden" name="merchant_id" value="0">
            <div class="partner-fields-stack">
                <div class="partner-field-group">
                    <label for="partnerBusinessName" class="partner-label">Business name</label>
                    <input id="partnerBusinessName" required name="business_name" maxlength="150" placeholder="Enter registered business name" class="partner-input">
                </div>
                <div class="partner-field-group">
                    <span class="partner-label">Partner type</span>
                    <div class="partner-radio-group">
                        <?php foreach (['Agrivet Store', 'Supplier', 'Cooperative'] as $index => $type): ?>
                        <label class="partner-radio">
                            <input type="radio" name="partner_type" value="<?= htmlspecialchars($type) ?>" <?= $index === 0 ? 'checked' : '' ?> required>
                            <span><?= htmlspecialchars($type) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="partner-field-group">
                    <label for="partnerContactName" class="partner-label">Owner / authorized representative</label>
                    <input id="partnerContactName" name="contact_name" maxlength="120" placeholder="Full name" class="partner-input">
                </div>
                <div class="partner-field-group">
                    <label for="partnerEmail" class="partner-label">Email address</label>
                    <input id="partnerEmail" type="email" name="email" maxlength="255" placeholder="business@example.com" class="partner-input">
                </div>
                <div class="partner-field-group">
                    <label for="partnerPhone" class="partner-label">Contact number</label>
                    <input id="partnerPhone" type="tel" name="phone" maxlength="30" placeholder="09XX XXX XXXX" class="partner-input">
                </div>
                <div class="partner-field-group">
                    <label for="partnerAddress" class="partner-label">Business address</label>
                    <textarea id="partnerAddress" name="address" rows="2" placeholder="Enter complete business address" class="partner-textarea"></textarea>
                </div>
                <div class="partner-field-group">
                    <span class="partner-label">Store map pin</span>
                    <p class="mb-2 text-xs text-gray-400">Click the map or drag the marker to the store entrance. Required to calculate delivery fees.</p>
                    <div class="partner-store-map" data-store-map></div>
                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                        <label class="text-sm text-gray-300">Latitude
                            <input name="latitude" type="number" step="any" min="-90" max="90" required class="partner-coordinate partner-input" placeholder="7.xxxxxx">
                        </label>
                        <label class="text-sm text-gray-300">Longitude
                            <input name="longitude" type="number" step="any" min="-180" max="180" required class="partner-coordinate partner-input" placeholder="125.xxxxxx">
                        </label>
                    </div>
                </div>
            </div>
            <section class="partner-documents mt-5 border-t border-[#1f232b] pt-5">
                <h3 class="text-sm font-semibold text-white">Required document uploads</h3>
                <p class="mt-1 text-xs text-[#9ca3af]">Upload PDF, JPG, PNG, or WebP files (maximum 5 MB each).</p>
                <div class="mt-3.5 space-y-3">
                    <label class="partner-upload">
                        <div class="partner-upload-header">
                            <div>
                                <strong>Business permit</strong>
                                <small>Proof of business authorization</small>
                            </div>
                            <span class="partner-required">Required</span>
                        </div>
                        <input type="file" name="business_permit" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required>
                    </label>
                    <label class="partner-upload">
                        <div class="partner-upload-header">
                            <div>
                                <strong>Applicable licenses and certifications</strong>
                                <small>Based on the products being sold</small>
                            </div>
                            <span class="partner-required">Required</span>
                        </div>
                        <input type="file" name="licenses" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required>
                    </label>
                </div>
            </section>
            <div class="mt-6 flex items-center justify-end gap-3">
                <button type="button" onclick="document.getElementById('addPartnerModal').classList.add('hidden')" class="partner-btn-cancel">Cancel</button>
                <button type="submit" class="partner-btn-submit">Register Store</button>
            </div>
        </form>
    </section>
</div>
<style>
    #addPartnerModal {
        z-index: 2000;
    }
    .partner-application {
        background-color: #050505;
        border: 1px solid #1e222a;
        color: #f4f7fb;
        box-shadow: 0 25px 60px -15px rgba(0, 0, 0, 0.95), 0 0 0 1px rgba(255, 255, 255, 0.04);
        scrollbar-width: thin;
        scrollbar-color: #32363f #050505;
    }
    .partner-application::-webkit-scrollbar {
        width: 8px;
    }
    .partner-application::-webkit-scrollbar-track {
        background: #050505;
        border-radius: 0 16px 16px 0;
    }
    .partner-application::-webkit-scrollbar-thumb {
        background: #32363f;
        border-radius: 9999px;
        border: 2px solid #050505;
    }
    .partner-application::-webkit-scrollbar-thumb:hover {
        background: #4b525d;
    }

    .partner-title {
        font-size: 1.375rem;
        font-weight: 700;
        color: #ffffff !important;
        letter-spacing: -0.015em;
        line-height: 1.25;
        margin: 0;
    }
    .partner-subtitle {
        font-size: 0.84rem;
        color: #9ca3af !important;
        margin-top: 4px;
        margin-bottom: 0;
    }

    .partner-close-btn {
        background: transparent;
        border: none;
        color: #71717a;
        cursor: pointer;
        padding: 5px;
        border-radius: 6px;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: color 0.15s ease, background-color 0.15s ease;
    }
    .partner-close-btn:hover {
        color: #ffffff;
        background-color: rgba(255, 255, 255, 0.08);
    }

    .partner-fields-stack {
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    .partner-field-group {
        display: flex;
        flex-direction: column;
    }
    .partner-label {
        font-size: 0.85rem;
        font-weight: 500;
        color: #f3f4f6;
        margin-bottom: 7px;
        display: block;
    }

    .partner-input {
        display: block;
        width: 100%;
        height: 44px;
        background-color: #000000;
        border: 1px solid #23272f;
        border-radius: 9999px;
        padding: 0 18px;
        color: #ffffff;
        font-size: 0.875rem;
        outline: none;
        box-sizing: border-box;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .partner-input::placeholder {
        color: #6b7280;
        opacity: 1;
    }
    .partner-input:focus {
        border-color: #ff6b35;
        box-shadow: 0 0 0 2.5px rgba(255, 107, 53, 0.2);
    }

    .partner-textarea {
        display: block;
        width: 100%;
        min-height: 80px;
        background-color: #000000;
        border: 1px solid #23272f;
        border-radius: 14px;
        padding: 12px 18px;
        color: #ffffff;
        font-size: 0.875rem;
        outline: none;
        resize: vertical;
        box-sizing: border-box;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .partner-textarea::placeholder {
        color: #6b7280;
        opacity: 1;
    }
    .partner-textarea:focus {
        border-color: #ff6b35;
        box-shadow: 0 0 0 2.5px rgba(255, 107, 53, 0.2);
    }

    .partner-radio-group {
        display: flex;
        flex-direction: column;
        gap: 9px;
        margin-top: 2px;
    }
    .partner-radio {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        font-size: 0.86rem;
        color: #f3f4f6;
        cursor: pointer;
        user-select: none;
    }
    .partner-radio input[type="radio"] {
        appearance: none;
        -webkit-appearance: none;
        margin: 0;
        width: 14px;
        height: 14px;
        border-radius: 50%;
        background-color: #ffffff;
        border: 1px solid #ffffff;
        cursor: pointer;
        flex-shrink: 0;
        outline: none;
        transition: all 0.15s ease-in-out;
    }
    .partner-radio input[type="radio"]:checked {
        background-color: #ff6b35;
        border: 2px solid #ff6b35;
        box-shadow: inset 0 0 0 2.5px #050505;
    }
    .partner-radio:hover input[type="radio"] {
        opacity: 0.9;
    }

    .partner-upload {
        display: flex;
        flex-direction: column;
        gap: 8px;
        background-color: #0a0b0f;
        border: 1px solid #1e222a;
        border-radius: 12px;
        padding: 12px 14px;
        transition: border-color 0.2s ease;
        cursor: pointer;
    }
    .partner-upload:hover {
        border-color: #2f3542;
    }
    .partner-upload-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }
    .partner-upload-header strong {
        display: block;
        color: #f3f4f6;
        font-size: 0.83rem;
        font-weight: 600;
    }
    .partner-upload-header small {
        display: block;
        color: #8b949e;
        font-size: 0.73rem;
        margin-top: 2px;
    }
    .partner-required {
        background-color: #1a1e26;
        color: #ff8c5a;
        border: 1px solid rgba(255, 107, 53, 0.35);
        border-radius: 9999px;
        padding: 2px 8px;
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .partner-upload input[type="file"] {
        width: 100%;
        color: #9ca3af;
        font-size: 0.78rem;
        margin-top: 2px;
    }
    .partner-upload input[type="file"]::file-selector-button {
        background-color: #1e222a;
        color: #e5e7eb;
        border: 1px solid #2d3340;
        border-radius: 9999px;
        padding: 4px 12px;
        font-size: 0.75rem;
        font-weight: 500;
        cursor: pointer;
        margin-right: 10px;
        transition: all 0.15s ease;
    }
    .partner-upload input[type="file"]::file-selector-button:hover {
        background-color: #ff6b35;
        border-color: #ff6b35;
        color: #ffffff;
    }

    .partner-btn-cancel {
        padding: 9px 20px;
        border-radius: 9999px;
        border: 1px solid #2d3340;
        background: transparent;
        color: #d1d5db;
        font-size: 0.85rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .partner-btn-cancel:hover {
        background-color: #1a1e26;
        border-color: #4b5563;
        color: #ffffff;
    }
    .partner-btn-submit {
        padding: 9px 22px;
        border-radius: 9999px;
        border: none;
        background: linear-gradient(135deg, #ff6b35 0%, #e55a2b 100%);
        color: #ffffff;
        font-size: 0.85rem;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 4px 14px rgba(255, 107, 53, 0.35);
        transition: all 0.15s ease;
    }
    .partner-btn-submit:hover {
        box-shadow: 0 6px 18px rgba(255, 107, 53, 0.45);
        transform: translateY(-1px);
    }
</style>
<style>
    .partner-store-map {
        height: 240px;
        border: 1px solid #d1d5db;
        border-radius: 10px;
        background: #e5e7eb;
        z-index: 0;
    }
</style>
<script src="../js/leaflet/leaflet.js"></script>
<script>
const defaultStoreLocation = <?= json_encode(
    $checkoutDeliveryConfig['default_store_location'],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?>;
const partnerMaps = [];

function openPartnerModal() {
    document.getElementById('addPartnerModal').classList.remove('hidden');
    window.setTimeout(() => {
        partnerMaps.forEach(({ element, map }) => {
            if (element.closest('#addPartnerModal')) map.invalidateSize();
        });
    }, 50);
}

document.querySelectorAll('[data-store-map]').forEach(mapElement => {
    const form = mapElement.closest('form');
    const latitudeInput = form.querySelector('[name="latitude"]');
    const longitudeInput = form.querySelector('[name="longitude"]');
    const center = [Number(defaultStoreLocation.latitude), Number(defaultStoreLocation.longitude)];
    const hasCoordinates = latitudeInput.value !== '' && longitudeInput.value !== '';
    const initialPoint = hasCoordinates
        ? [Number(latitudeInput.value), Number(longitudeInput.value)]
        : center;
    const map = L.map(mapElement).setView(initialPoint, hasCoordinates ? 16 : 12);
    partnerMaps.push({ element: mapElement, map });
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);
    let marker = hasCoordinates ? L.marker(initialPoint, { draggable: true }).addTo(map) : null;

    const setCoordinates = point => {
        latitudeInput.value = Number(point.lat).toFixed(7);
        longitudeInput.value = Number(point.lng).toFixed(7);
        if (!marker) {
            marker = L.marker(point, { draggable: true }).addTo(map);
            marker.on('dragend', () => setCoordinates(marker.getLatLng()));
        } else {
            marker.setLatLng(point);
        }
    };

    if (marker) marker.on('dragend', () => setCoordinates(marker.getLatLng()));
    map.on('click', event => setCoordinates(event.latlng));
    [latitudeInput, longitudeInput].forEach(input => input.addEventListener('change', () => {
        const latitude = Number(latitudeInput.value);
        const longitude = Number(longitudeInput.value);
        if (latitudeInput.value === '' || longitudeInput.value === ''
            || !Number.isFinite(latitude) || !Number.isFinite(longitude)
            || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) return;
        const point = L.latLng(latitude, longitude);
        if (!marker) {
            marker = L.marker(point, { draggable: true }).addTo(map);
            marker.on('dragend', () => setCoordinates(marker.getLatLng()));
        } else {
            marker.setLatLng(point);
        }
        map.setView(point, Math.max(map.getZoom(), 16));
    }));

    mapElement.closest('details')?.addEventListener('toggle', () => {
        if (mapElement.closest('details').open) window.setTimeout(() => map.invalidateSize(), 50);
    });
    document.getElementById('addPartnerModal')?.addEventListener('transitionend', () => map.invalidateSize());
});
</script>
</body>
</html>
