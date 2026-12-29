<?php
require_once __DIR__ . '/../../session_bootstrap.php';
require_once __DIR__ . '/../../db_conn.php';
require_once __DIR__ . '/../../admin/check_admin.php';
require_once __DIR__ . '/../../csrf_helper.php';
require_once __DIR__ . '/../../checkout_pricing_helper.php';
$deliveryConfig = loadCheckoutDeliveryConfig();
$allowedVehicleTypes = $deliveryConfig['delivery_vehicle_types'] ?? ['E-trike', 'Motorcycle'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $driverId = (int)($_POST['driver_id'] ?? 0);
    if (in_array($_POST['action'] ?? '', ['approve_application', 'reject_application'], true)) {
        $newStatus = $_POST['action'] === 'approve_application' ? 'approved' : 'rejected';
        $applicationStmt = $conn->prepare('SELECT application_status, password_hash, license_document, valid_id_document FROM drivers WHERE driver_id=? LIMIT 1');
        if (!$applicationStmt) {
            error_log('Driver application review query preparation failed: ' . $conn->error);
            http_response_code(500);
            exit('Unable to review this application.');
        }
        $applicationStmt->bind_param('i', $driverId);
        if (!$applicationStmt->execute()) {
            error_log('Driver application review query failed: ' . $applicationStmt->error);
            http_response_code(500);
            exit('Unable to review this application.');
        }
        $application = $applicationStmt->get_result()->fetch_assoc();
        if (!$application) {
            http_response_code(404);
            exit('Driver application not found.');
        }
        if ($newStatus === 'approved' && (empty($application['password_hash']) || empty($application['license_document']) || empty($application['valid_id_document']))) {
            http_response_code(400);
            exit('This driver does not have the account credentials and verification documents required for approval.');
        }
        $reviewStmt = $conn->prepare('UPDATE drivers SET application_status=?, is_active=? WHERE driver_id=?');
        $isActive = $newStatus === 'approved' ? 1 : 0;
        $reviewStmt->bind_param('sii', $newStatus, $isActive, $driverId);
        if (!$reviewStmt->execute()) {
            error_log('Driver application status update failed: ' . $reviewStmt->error);
            http_response_code(500);
            exit('Unable to update the application status.');
        }
        if ($newStatus === 'rejected') {
            $revokeStmt = $conn->prepare('UPDATE driver_location_access SET revoked_at=NOW() WHERE driver_id=? AND revoked_at IS NULL');
            $revokeStmt->bind_param('i', $driverId);
            if (!$revokeStmt->execute()) {
                error_log('Rejected driver location access revocation failed: ' . $revokeStmt->error);
                http_response_code(500);
                exit('Application rejected, but rider location access could not be revoked.');
            }
        }
        header('Location: drivers.php?application=' . rawurlencode($newStatus));
        exit;
    }
    if (($_POST['action'] ?? '') === 'generate_location_link') {
        $driverCheck = $conn->prepare('SELECT full_name FROM drivers WHERE driver_id=? AND is_active=1 LIMIT 1');
        $driverCheck->bind_param('i', $driverId);
        $driverCheck->execute();
        $driver = $driverCheck->get_result()->fetch_assoc();
        if (!$driver) {
            http_response_code(404);
            exit('Active driver not found.');
        }
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $tokenStmt = $conn->prepare('INSERT INTO driver_location_access (driver_id, token_hash, revoked_at) VALUES (?, ?, NULL) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash), created_at=NOW(), revoked_at=NULL');
        $tokenStmt->bind_param('is', $driverId, $tokenHash);
        if (!$tokenStmt->execute()) {
            error_log('Rider link generation failed: ' . $tokenStmt->error);
            http_response_code(500);
            exit('Unable to generate the rider link.');
        }
        $appUrl = rtrim((string)getenv('AGRIFEEDS_APP_URL'), '/');
        if ($appUrl === '') {
            $host = $_SERVER['HTTP_HOST'] ?? '';
            if (!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/i', $host)) {
                http_response_code(400);
                exit('Set AGRIFEEDS_APP_URL to the public AgriFeeds address before generating rider links.');
            }
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $appPath = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/drivers.php'))), '/');
            $appUrl = $scheme . '://' . $host . $appPath;
        }
        $_SESSION['generated_driver_location_link'] = [
            'driver_name' => $driver['full_name'],
            'url' => $appUrl . '/driver/driver_dashboard.php?token=' . rawurlencode($token),
        ];
        header('Location: drivers.php?link=generated');
        exit;
    }
    if (($_POST['action'] ?? '') === 'revoke_location_link') {
        $revokeStmt = $conn->prepare('UPDATE driver_location_access SET revoked_at=NOW() WHERE driver_id=? AND revoked_at IS NULL');
        $revokeStmt->bind_param('i', $driverId);
        $revokeStmt->execute();
        header('Location: drivers.php?link=revoked');
        exit;
    }

    if ($driverId < 1) {
        http_response_code(400);
        exit('Drivers must submit their own application through the driver portal.');
    }
    $name = trim($_POST['full_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $vehicle = trim($_POST['vehicle_type'] ?? '');
    $isActive = (int)($_POST['is_active'] ?? 1) === 1 ? 1 : 0;
    if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))
        || !in_array($vehicle, $allowedVehicleTypes, true)) {
        http_response_code(400);
        exit('Enter a driver name, valid email address, and supported vehicle type.');
    }
    $statusStmt = $conn->prepare('SELECT application_status FROM drivers WHERE driver_id=? LIMIT 1');
    $statusStmt->bind_param('i', $driverId);
    if (!$statusStmt->execute() || !($statusRow = $statusStmt->get_result()->fetch_assoc())) {
        http_response_code(404);
        exit('Driver not found.');
    }
    $isActive = $statusRow['application_status'] === 'approved' ? $isActive : 0;
    $stmt = $conn->prepare('UPDATE drivers SET full_name=?, phone=?, email=?, vehicle_type=?, is_active=? WHERE driver_id=?');
    if (!$stmt) {
        error_log('Driver update preparation failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to save driver. Please try again.');
    }
    $stmt->bind_param('ssssii', $name, $phone, $email, $vehicle, $isActive, $driverId);
    if (!$stmt || !$stmt->execute()) {
        error_log('Driver save failed: ' . ($stmt ? $stmt->error : $conn->error));
        http_response_code(500);
        exit('Unable to save driver. Please try again.');
    }
    if ($driverId > 0 && !$isActive) {
        $revokeStmt = $conn->prepare('UPDATE driver_location_access SET revoked_at=NOW() WHERE driver_id=? AND revoked_at IS NULL');
        $revokeStmt->bind_param('i', $driverId);
        $revokeStmt->execute();
    }
    header('Location: drivers.php?saved=1');
    exit;
}

$drivers = [];
$locationAccess = [];
$accessResult = $conn->query('SELECT driver_id, revoked_at FROM driver_location_access');
if ($accessResult) {
    while ($access = $accessResult->fetch_assoc()) {
        $locationAccess[(int)$access['driver_id']] = empty($access['revoked_at']);
    }
}
$generatedLocationLink = $_SESSION['generated_driver_location_link'] ?? null;
unset($_SESSION['generated_driver_location_link']);
$result = $conn->query('SELECT * FROM drivers ORDER BY full_name');
if (!$result) {
    error_log('Driver listing failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load drivers.');
}
while ($row = $result->fetch_assoc()) $drivers[] = $row;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Delivery Drivers - AgriFeeds Digital</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="../css/admin.css?v=<?= time() ?>">
</head>
<body class="bg-gray-50 admin-page">
<?php include __DIR__ . '/../../admin/sidebar.php'; ?>
<main class="ml-64 min-h-screen p-8">
    <h1 class="mb-2 text-2xl font-bold text-gray-900">Delivery Drivers</h1>
    <p class="mb-6 text-sm text-gray-500">Drivers register through the driver portal. Review applications, manage approved riders, and monitor their latest GPS positions here.</p>
    <?php if (isset($_GET['saved'])): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Driver saved.</p><?php endif; ?>
    <?php if (isset($_GET['application']) && in_array($_GET['application'], ['approved', 'rejected'], true)): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Driver application <?= htmlspecialchars($_GET['application']) ?>.</p><?php endif; ?>
    <?php if (isset($_GET['link']) && $_GET['link'] === 'revoked'): ?><p class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">Rider location link revoked.</p><?php endif; ?>
    <?php if ($generatedLocationLink): ?>
    <section class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4">
        <p class="text-sm font-semibold text-amber-900">New rider link for <?= htmlspecialchars($generatedLocationLink['driver_name']) ?></p>
        <p class="mt-1 text-xs text-amber-800">This link is shown once. Generate a new link to revoke this one.</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <input id="generatedRiderLink" readonly value="<?= htmlspecialchars($generatedLocationLink['url'], ENT_QUOTES) ?>" class="min-w-0 flex-1 rounded-lg border border-amber-300 bg-white p-2 text-sm">
            <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('generatedRiderLink').value)" class="rounded-lg bg-amber-900 px-4 py-2 text-sm font-semibold text-white">Copy link</button>
        </div>
    </section>
    <?php endif; ?>
    <section class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">Driver Roster</h2>
                <p id="driverResultCount" class="mt-1 text-xs text-gray-500"><?= count($drivers) ?> driver<?= count($drivers) === 1 ? '' : 's' ?></p>
            </div>
            <?php if ($drivers): ?>
            <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row">
                <label class="sr-only" for="driverSearch">Search drivers</label>
                <input id="driverSearch" type="search" placeholder="Search name, email, phone..." class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm outline-none focus:border-green-600 sm:w-72">
                <label class="sr-only" for="driverStatusFilter">Filter by application status</label>
                <select id="driverStatusFilter" class="rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-green-600">
                    <option value="">All statuses</option>
                    <option value="pending">Pending</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                </select>
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$drivers): ?><p class="rounded-xl bg-white p-5 text-sm text-gray-500">No drivers registered.</p><?php endif; ?>
        <?php foreach ($drivers as $driver): ?>
        <?php
            $applicationStatus = $driver['application_status'] ?? 'approved';
            $searchText = implode(' ', array_filter([
                $driver['full_name'] ?? '',
                $driver['email'] ?? '',
                $driver['phone'] ?? '',
                $driver['vehicle_type'] ?? '',
                $driver['address'] ?? '',
                $driver['license_number'] ?? '',
                $driver['vehicle_registration'] ?? '',
                $applicationStatus,
            ]));
        ?>
        <details class="driver-card rounded-xl border border-gray-200 bg-white p-5" data-status="<?= htmlspecialchars($applicationStatus, ENT_QUOTES) ?>" data-search="<?= htmlspecialchars($searchText, ENT_QUOTES) ?>">
            <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 [&::-webkit-details-marker]:hidden">
                <div>
                    <h3 class="font-semibold text-gray-900"><?= htmlspecialchars($driver['full_name']) ?></h3>
                    <p class="mt-1 text-xs text-gray-500"><?= htmlspecialchars(ucfirst($applicationStatus)) ?> application · <?= htmlspecialchars($driver['email'] ?? 'No email') ?> · <?= htmlspecialchars($driver['phone'] ?? 'No phone') ?></p>
                </div>
                <div class="flex items-center gap-3">
                    <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $applicationStatus === 'approved' ? 'bg-green-100 text-green-800' : ($applicationStatus === 'rejected' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800') ?>"><?= htmlspecialchars(ucfirst($applicationStatus)) ?></span>
                    <span class="text-sm text-gray-400" aria-hidden="true">▼</span>
                    <span class="sr-only">Toggle driver details</span>
                </div>
            </summary>
            <div class="mt-4 border-t border-gray-100 pt-4">
            <?php if (!empty($driver['password_hash'])): ?>
            <div class="mb-4 grid gap-2 rounded-lg bg-slate-50 p-4 text-sm text-slate-700 md:grid-cols-2">
                <p><strong>Address:</strong> <?= htmlspecialchars($driver['address'] ?? 'Not provided') ?></p>
                <p><strong>Driver license:</strong> <?= htmlspecialchars($driver['license_number'] ?? 'Not provided') ?></p>
                <p><strong>Vehicle registration:</strong> <?= htmlspecialchars($driver['vehicle_registration'] ?? 'Not provided') ?></p>
                <p><strong>Verification:</strong>
                    <?php if (!empty($driver['license_document'])): ?><button type="button" class="driver-document-link font-semibold text-green-800 underline" data-document-url="driver_document.php?driver_id=<?= (int)$driver['driver_id'] ?>&document=license_document" data-document-title="Driver license">View license</button><?php endif; ?>
                    <?php if (!empty($driver['valid_id_document'])): ?> · <button type="button" class="driver-document-link font-semibold text-green-800 underline" data-document-url="driver_document.php?driver_id=<?= (int)$driver['driver_id'] ?>&document=valid_id_document" data-document-title="Valid ID">View valid ID</button><?php endif; ?>
                </p>
            </div>
            <?php endif; ?>
            <?php if ($applicationStatus === 'pending'): ?>
            <div class="mb-4 flex flex-wrap gap-2">
                <form method="post" onsubmit="return confirm('Approve this driver application?')">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="approve_application">
                    <input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>">
                    <button class="rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white">Approve application</button>
                </form>
                <form method="post" onsubmit="return confirm('Reject this driver application?')">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="reject_application">
                    <input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>">
                    <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700">Reject application</button>
                </form>
            </div>
            <?php endif; ?>
            <form method="post" class="grid gap-4 md:grid-cols-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                <input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>">
                <label class="text-sm">Full name
                    <input required name="full_name" maxlength="150" value="<?= htmlspecialchars($driver['full_name']) ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Phone
                    <input name="phone" maxlength="30" value="<?= htmlspecialchars($driver['phone'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Email
                    <input type="email" name="email" maxlength="255" value="<?= htmlspecialchars($driver['email'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5">
                </label>
                <label class="text-sm">Vehicle type
                    <select name="vehicle_type" class="mt-1 w-full rounded-lg border border-gray-300 p-2.5"><?php foreach ($allowedVehicleTypes as $vehicleType): ?><option value="<?= htmlspecialchars($vehicleType, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp((string)($driver['vehicle_type'] ?? ''), $vehicleType) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($vehicleType, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                </label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" <?= $driver['is_active'] ? 'checked' : '' ?>> Available for assignments</label>
                <div><button class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold">Save Driver</button></div>
            </form>
            <div class="mt-4 border-t pt-4">
                <p class="mb-2 text-sm text-gray-600">
                    Current position:
                    <?= $driver['last_latitude'] !== null ? htmlspecialchars($driver['last_latitude'] . ', ' . $driver['last_longitude']) : 'Not shared' ?>
                    <?= $driver['last_location_at'] ? ' · ' . htmlspecialchars($driver['last_location_at']) : '' ?>
                </p>
                <?php if ($driver['is_active']): ?>
                <div class="flex flex-wrap items-center gap-2">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="generate_location_link">
                    <input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>">
                    <button class="rounded-lg bg-slate-100 px-4 py-2 text-sm font-semibold hover:bg-slate-200"><?= !empty($locationAccess[(int)$driver['driver_id']]) ? 'Rotate rider link' : 'Generate rider link' ?></button>
                </form>
                <?php if (!empty($locationAccess[(int)$driver['driver_id']])): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="revoke_location_link">
                    <input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>">
                    <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700">Revoke link</button>
                </form>
                <?php endif; ?>
                <span class="text-xs text-gray-500">Riders share GPS from their own phone.</span>
                </div>
                <?php endif; ?>
            </div>
            </div>
        </details>
        <?php endforeach; ?>
        <p id="noDriverMatches" class="hidden rounded-xl bg-white p-5 text-sm text-gray-500">No drivers match your search.</p>
    </section>
</main>
<div id="driverDocumentModal" class="fixed inset-0 z-[2000] hidden items-center justify-center bg-black/90" role="dialog" aria-modal="true" aria-label="Driver document preview" style="z-index:2000">
    <iframe id="driverDocumentFrame" title="Driver verification document preview" class="absolute inset-0 h-full w-full border-0 bg-transparent" src="about:blank"></iframe>
    <button id="closeDriverDocument" type="button" aria-label="Close document preview" class="absolute left-4 top-4 z-10 grid h-12 w-12 place-items-center rounded-full bg-white/70 text-3xl leading-none text-gray-950 shadow hover:bg-white focus:outline-none focus:ring-2 focus:ring-white">&times;</button>
</div>
<script>
const driverDocumentModal = document.getElementById('driverDocumentModal');
const driverDocumentFrame = document.getElementById('driverDocumentFrame');
const closeDriverDocument = document.getElementById('closeDriverDocument');
let lastDocumentTrigger = null;
let previousBodyOverflow = '';

function closeDocumentPreview() {
    driverDocumentModal.classList.add('hidden');
    driverDocumentModal.classList.remove('flex');
    driverDocumentFrame.src = 'about:blank';
    document.body.style.overflow = previousBodyOverflow;
    if (lastDocumentTrigger) lastDocumentTrigger.focus();
}

document.querySelectorAll('.driver-document-link').forEach(button => {
    button.addEventListener('click', () => {
        lastDocumentTrigger = button;
        driverDocumentModal.setAttribute('aria-label', button.dataset.documentTitle + ' preview');
        driverDocumentFrame.src = button.dataset.documentUrl;
        previousBodyOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        driverDocumentModal.classList.remove('hidden');
        driverDocumentModal.classList.add('flex');
        closeDriverDocument.focus();
    });
});

closeDriverDocument.addEventListener('click', closeDocumentPreview);
driverDocumentModal.addEventListener('click', event => {
    if (event.target === driverDocumentModal) closeDocumentPreview();
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !driverDocumentModal.classList.contains('hidden')) closeDocumentPreview();
});

const driverSearch = document.getElementById('driverSearch');
const driverStatusFilter = document.getElementById('driverStatusFilter');
const driverCards = Array.from(document.querySelectorAll('.driver-card'));
const driverResultCount = document.getElementById('driverResultCount');
const noDriverMatches = document.getElementById('noDriverMatches');

function filterDrivers() {
    const query = driverSearch.value.trim().toLocaleLowerCase();
    const status = driverStatusFilter.value;
    let visibleCount = 0;

    driverCards.forEach(card => {
        const matchesSearch = card.dataset.search.toLocaleLowerCase().includes(query);
        const matchesStatus = status === '' || card.dataset.status === status;
        const visible = matchesSearch && matchesStatus;
        card.hidden = !visible;
        if (visible) visibleCount++;
    });

    driverResultCount.textContent = visibleCount + ' driver' + (visibleCount === 1 ? '' : 's');
    noDriverMatches.classList.toggle('hidden', visibleCount !== 0);
}

if (driverSearch && driverStatusFilter) {
    driverSearch.addEventListener('input', filterDrivers);
    driverStatusFilter.addEventListener('change', filterDrivers);
}
</script>
</body>
</html>
