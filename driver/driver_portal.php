<?php
require_once __DIR__ . '/driver_session_bootstrap.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../checkout_pricing_helper.php';
$deliveryConfig = loadCheckoutDeliveryConfig();
$allowedVehicleTypes = $deliveryConfig['delivery_vehicle_types'] ?? ['E-trike', 'Motorcycle'];

if (!empty($_SESSION['driver_id']) && !empty($_SESSION['driver_account_auth'])) {
    header('Location: driver_dashboard.php');
    exit;
}

$errors = [];
$notice = ($_GET['access'] ?? '') === 'unavailable'
    ? 'Your driver access is unavailable. Applications must be approved and the account must be active.'
    : '';
$email = '';
$mode = ($_GET['mode'] ?? '') === 'register' ? 'register' : 'login';
$allowedDocumentTypes = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

function driverPortalEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function validateDriverDocument(array $file, string $label, array $allowedTypes): ?string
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
    $mode = ($_POST['action'] ?? '') === 'register' ? 'register' : 'login';
    $email = strtolower(trim((string)($_POST['email'] ?? '')));

    if ($mode === 'login') {
        $password = (string)($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $errors[] = 'Enter your registered email and password.';
        } else {
            $stmt = $conn->prepare('SELECT driver_id, password_hash, application_status, is_active FROM drivers WHERE email=? ORDER BY driver_id DESC LIMIT 1');
            if (!$stmt) {
                error_log('Driver login query preparation failed: ' . $conn->error);
                http_response_code(500);
                exit('Unable to sign in right now.');
            }
            $stmt->bind_param('s', $email);
            if (!$stmt->execute()) {
                error_log('Driver login query failed: ' . $stmt->error);
                http_response_code(500);
                exit('Unable to sign in right now.');
            }
            $driver = $stmt->get_result()->fetch_assoc();
            if (!$driver || empty($driver['password_hash']) || !password_verify($password, $driver['password_hash'])) {
                $errors[] = 'The email or password is incorrect.';
            } elseif ($driver['application_status'] === 'pending') {
                $errors[] = 'Your application is Pending. You can sign in after an admin approves it.';
            } elseif ($driver['application_status'] === 'rejected') {
                $errors[] = 'Your application was Rejected. Please contact AgriFeeds support for assistance.';
            } elseif (!(int)$driver['is_active']) {
                $errors[] = 'Your account is currently disabled. Please contact AgriFeeds support.';
            } else {
                session_regenerate_id(true);
                $_SESSION['driver_id'] = (int)$driver['driver_id'];
                $_SESSION['driver_account_auth'] = true;
                unset($_SESSION['driver_location_token_hash']);
                header('Location: driver_dashboard.php');
                exit;
            }
        }
    } else {
        $name = trim((string)($_POST['full_name'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $vehicleType = trim((string)($_POST['vehicle_type'] ?? ''));
        $vehicleRegistration = trim((string)($_POST['vehicle_registration'] ?? ''));
        $licenseNumber = trim((string)($_POST['license_number'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $passwordConfirm = (string)($_POST['password_confirm'] ?? '');

        if ($name === '' || strlen($name) > 150) $errors[] = 'Enter your full name (up to 150 characters).';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) $errors[] = 'Enter a valid email address.';
        if ($phone === '' || strlen($phone) > 30) $errors[] = 'Enter a valid mobile number (up to 30 characters).';
        if ($address === '' || strlen($address) > 2000) $errors[] = 'Enter your complete address.';
        if (!in_array($vehicleType, $allowedVehicleTypes, true)) $errors[] = 'Select a supported vehicle type.';
        if ($vehicleRegistration === '' || strlen($vehicleRegistration) > 100) $errors[] = 'Enter your vehicle registration details.';
        if ($licenseNumber === '' || strlen($licenseNumber) > 100) $errors[] = 'Enter your driver license number.';
        if (strlen($password) < 8) $errors[] = 'Choose a password with at least 8 characters.';
        if ($password !== $passwordConfirm) $errors[] = 'The passwords do not match.';

        foreach (['license_document' => "Driver's license", 'valid_id_document' => 'Valid ID'] as $field => $label) {
            if (isset($_FILES[$field])) {
                $documentError = validateDriverDocument($_FILES[$field], $label, $allowedDocumentTypes);
                if ($documentError !== null) $errors[] = $documentError;
            } else {
                $errors[] = $label . ' upload is required.';
            }
        }

        if (!$errors) {
            $duplicateStmt = $conn->prepare('SELECT driver_id FROM drivers WHERE email=? LIMIT 1');
            if (!$duplicateStmt) {
                error_log('Driver registration query preparation failed: ' . $conn->error);
                http_response_code(500);
                exit('Unable to submit your application right now.');
            }
            $duplicateStmt->bind_param('s', $email);
            if (!$duplicateStmt->execute()) {
                error_log('Driver registration query failed: ' . $duplicateStmt->error);
                http_response_code(500);
                exit('Unable to submit your application right now.');
            }
            if ($duplicateStmt->get_result()->fetch_assoc()) {
                $errors[] = 'An account already uses this email. Sign in or contact support.';
            }
        }

        if (!$errors) {
            $documentDirectory = __DIR__ . '/../uploads/driver_documents';
            if (!is_dir($documentDirectory) && !mkdir($documentDirectory, 0750, true) && !is_dir($documentDirectory)) {
                error_log('Driver document directory could not be created.');
                http_response_code(500);
                exit('Unable to store application documents right now.');
            }
            $storedDocuments = [];
            foreach (['license_document', 'valid_id_document'] as $field) {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES[$field]['tmp_name']);
                $fileName = bin2hex(random_bytes(24)) . '.' . $allowedDocumentTypes[$mime];
                if (!move_uploaded_file($_FILES[$field]['tmp_name'], $documentDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                    foreach ($storedDocuments as $storedDocument) @unlink($documentDirectory . DIRECTORY_SEPARATOR . $storedDocument);
                    error_log('Driver document upload could not be stored.');
                    http_response_code(500);
                    exit('Unable to store application documents right now.');
                }
                $storedDocuments[$field] = $fileName;
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("INSERT INTO drivers (full_name, phone, email, vehicle_type, address, license_number, vehicle_registration, license_document, valid_id_document, password_hash, application_status, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0)");
            if (!$stmt) {
                foreach ($storedDocuments as $storedDocument) @unlink($documentDirectory . DIRECTORY_SEPARATOR . $storedDocument);
                error_log('Driver application insert preparation failed: ' . $conn->error);
                http_response_code(500);
                exit('Unable to submit your application right now.');
            }
            $stmt->bind_param('ssssssssss', $name, $phone, $email, $vehicleType, $address, $licenseNumber, $vehicleRegistration, $storedDocuments['license_document'], $storedDocuments['valid_id_document'], $passwordHash);
            if (!$stmt->execute()) {
                foreach ($storedDocuments as $storedDocument) @unlink($documentDirectory . DIRECTORY_SEPARATOR . $storedDocument);
                if ($stmt->errno === 1062) {
                    $errors[] = 'An account already uses this email. Sign in or contact support.';
                } else {
                    error_log('Driver application insert failed: ' . $stmt->error);
                    http_response_code(500);
                    exit('Unable to submit your application right now.');
                }
            } else {
                $mode = 'login';
                $notice = 'Application submitted. Status: Pending. You can sign in after an admin reviews and approves your details.';
                $email = '';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $mode === 'register' ? 'Driver Application' : 'Driver Sign In' ?> · AgriFeeds Digital</title>
    <style>
        :root{font-family:'Plus Jakarta Sans',Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;color:#20352b;background:#f3f7f2;font-synthesis:none;--accent:#ff6b35;--accent-hover:#e55a2b;--primary:#173b2b}
        *{box-sizing:border-box}body{margin:0;min-width:320px;min-height:100vh;background:radial-gradient(ellipse at 8% 4%,#e0f2e4 0,transparent 34%),#f5f7f3}
        a{color:inherit}.page{width:min(1080px,100%);margin:auto;padding:28px 22px 60px}.top{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:34px}
        .brand{display:flex;align-items:center;gap:11px;color:#155638;font-size:1.02rem;font-weight:800;letter-spacing:-.02em;text-decoration:none}.brand-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:linear-gradient(135deg,#173b2b,#1f6a49);color:white;font-size:1.25rem;box-shadow:0 2px 8px rgba(23,59,43,0.25)}
        .top a{color:#486254;text-decoration:none;font-size:.9rem;font-weight:650;transition:color .15s}.top a:hover{color:var(--accent)}
        .hero{max-width:700px;margin:0 auto 24px;text-align:center}.eyebrow{margin:0 0 9px;color:var(--accent);text-transform:uppercase;letter-spacing:.12em;font-size:.74rem;font-weight:800}
        h1{margin:0;color:#173e2b;font-size:clamp(1.9rem,4vw,2.7rem);line-height:1.15;letter-spacing:-.03em}.hero p{margin:12px auto 0;max-width:580px;color:#69776d;font-size:.98rem}
        .steps{display:grid;grid-template-columns:repeat(4,1fr);gap:9px;max-width:780px;margin:26px auto 28px}.step{padding:12px 8px;border:1px solid #dce7dd;border-radius:12px;background:#fff;text-align:center;color:#708077;font-size:.72rem;font-weight:650;box-shadow:0 2px 6px rgba(0,0,0,0.02)}.step b{display:grid;place-items:center;width:25px;height:25px;margin:0 auto 7px;border-radius:50%;background:#fff2eb;color:var(--accent);font-size:.75rem;font-weight:800}
        .card{max-width:820px;margin:auto;padding:clamp(20px,4vw,34px);border:1px solid #e0e8e0;border-radius:20px;background:#fff;box-shadow:0 18px 60px #1b4d2b0d}.card-header{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:23px}.card-header h2{margin:0;font-size:1.25rem;color:#1d3f2c}.card-header p{margin:4px 0 0;color:#7b887e;font-size:.82rem}.switch{display:flex;gap:4px;padding:4px;border-radius:999px;background:#f1f5f1}.switch a{padding:8px 16px;border-radius:999px;text-decoration:none;color:#68766d;font-size:.8rem;font-weight:700;transition:all .15s}.switch a.active{background:#fff;color:var(--accent);box-shadow:0 2px 8px rgba(0,0,0,0.08)}
        .messages{display:grid;gap:8px;margin-bottom:18px}.message{padding:12px 14px;border-radius:10px;font-size:.86rem;line-height:1.45}.error{background:#fff2ee;color:#a1422e;border:1px solid #ffd8cf}.success{background:#edf8ef;color:#28643d;border:1px solid #c7ebd1}
        .grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.field{display:grid;gap:6px}.field.full{grid-column:1/-1}.field label{font-size:.79rem;font-weight:700;color:#40584a}.field input,.field select,.field textarea{width:100%;min-height:45px;padding:11px 12px;border:1px solid #dce5dc;border-radius:10px;background:#fbfcfa;color:#23392d;font:inherit;font-size:.88rem;outline:none;transition:border-color .15s,box-shadow .15s}.field textarea{min-height:90px;resize:vertical}.field input:focus,.field select:focus,.field textarea:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(255,107,53,0.18);background:#fff}.hint{color:#829086;font-size:.7rem;line-height:1.4}.file-box{padding:12px;border:1.5px dashed #cddacf;border-radius:10px;background:#fbfcfa}.file-box input{min-height:34px;padding:4px;border:0;background:transparent;font-size:.77rem}.section-title{grid-column:1/-1;margin:5px 0 -5px;padding-top:12px;border-top:1px solid #edf1ec;color:#718077;font-size:.69rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
        .submit{width:100%;min-height:49px;margin-top:20px;border:0;border-radius:10px;background:linear-gradient(135deg,#ff6b35 0%,#e55a2b 100%);color:#fff;font:inherit;font-size:.92rem;font-weight:800;cursor:pointer;box-shadow:0 4px 14px rgba(255,107,53,0.35);transition:all .15s}.submit:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(255,107,53,0.45)}.footnote{margin:13px 0 0;color:#89948b;text-align:center;font-size:.75rem;line-height:1.5}.footnote a{color:var(--accent);font-weight:700;text-decoration:none}.footnote a:hover{text-decoration:underline}.login-card{max-width:510px}.workflow{max-width:820px;margin:25px auto 0;padding:18px 20px;border:1px solid #e1e9e1;border-radius:14px;background:#ffffffb8}.workflow strong{display:block;margin-bottom:8px;color:#31523e;font-size:.79rem}.workflow ol{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin:0;padding:0;list-style:none}.workflow li{color:#79867d;font-size:.72rem;line-height:1.45}.workflow li b{display:block;margin-bottom:3px;color:#3c5b47}
        @media(max-width:650px){.page{padding:20px 14px 36px}.top{margin-bottom:27px}.hero{margin-bottom:18px}.steps{gap:5px}.step{font-size:.63rem;padding:10px 4px}.grid{grid-template-columns:1fr;gap:13px}.field.full,.section-title{grid-column:1}.card-header{align-items:flex-start;flex-direction:column}.switch{align-self:stretch}.switch a{flex:1;text-align:center}.workflow ol{grid-template-columns:repeat(2,1fr)}}
    </style>
</head>
<body>
<main class="page">
    <header class="top">
        <a class="brand" href="../index.php"><span class="brand-icon" aria-hidden="true">A</span> AgriFeeds Digital</a>
        <a href="../index.php">Back to AgriFeeds</a>
    </header>
    <section class="hero">
        <p class="eyebrow">Driver partner program</p>
        <h1>Good deliveries start with you.</h1>
        <p>Apply to deliver with AgriFeeds. Our team verifies every application before a driver account can accept delivery assignments.</p>
    </section>
    <div class="steps" aria-label="Driver onboarding stages">
        <div class="step"><b>1</b>Apply</div><div class="step"><b>2</b>Admin review</div><div class="step"><b>3</b>Get approved</div><div class="step"><b>4</b>Deliver</div>
    </div>
    <section class="card <?= $mode === 'login' ? 'login-card' : '' ?>">
        <div class="card-header">
            <div><h2><?= $mode === 'register' ? 'Submit your application' : 'Welcome back, driver' ?></h2><p><?= $mode === 'register' ? 'Complete your details and upload your verification documents.' : 'Approved drivers can sign in to view and accept delivery requests.' ?></p></div>
            <nav class="switch" aria-label="Driver account">
                <a class="<?= $mode === 'login' ? 'active' : '' ?>" href="driver_portal.php">Sign in</a>
                <a class="<?= $mode === 'register' ? 'active' : '' ?>" href="driver_portal.php?mode=register">Apply</a>
            </nav>
        </div>
        <?php if ($notice !== '' || $errors): ?>
            <div class="messages" role="status">
                <?php if ($notice !== ''): ?><div class="message success"><?= driverPortalEscape($notice) ?></div><?php endif; ?>
                <?php foreach ($errors as $error): ?><div class="message error"><?= driverPortalEscape($error) ?></div><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($mode === 'register'): ?>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= driverPortalEscape(csrf_token()) ?>">
            <input type="hidden" name="action" value="register">
            <div class="grid">
                <div class="section-title">Personal and account details</div>
                <div class="field"><label for="full_name">Full name</label><input id="full_name" name="full_name" maxlength="150" autocomplete="name" required value="<?= driverPortalEscape((string)($_POST['full_name'] ?? '')) ?>"></div>
                <div class="field"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="255" autocomplete="email" required value="<?= driverPortalEscape($email) ?>"></div>
                <div class="field"><label for="phone">Mobile number</label><input id="phone" name="phone" type="tel" maxlength="30" autocomplete="tel" required value="<?= driverPortalEscape((string)($_POST['phone'] ?? '')) ?>"></div>
                <div class="field full"><label for="address">Complete address</label><textarea id="address" name="address" maxlength="2000" autocomplete="street-address" required><?= driverPortalEscape((string)($_POST['address'] ?? '')) ?></textarea></div>
                <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required></div>
                <div class="field"><label for="password_confirm">Confirm password</label><input id="password_confirm" name="password_confirm" type="password" minlength="8" autocomplete="new-password" required></div>
                <div class="section-title">Vehicle and verification</div>
                <div class="field"><label for="vehicle_type">Vehicle type</label><select id="vehicle_type" name="vehicle_type" required><option value="">Choose a vehicle</option><?php foreach ($allowedVehicleTypes as $vehicle): ?><option value="<?= driverPortalEscape($vehicle) ?>" <?= ($_POST['vehicle_type'] ?? '') === $vehicle ? 'selected' : '' ?>><?= driverPortalEscape($vehicle) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="vehicle_registration">Vehicle registration details</label><input id="vehicle_registration" name="vehicle_registration" maxlength="100" required value="<?= driverPortalEscape((string)($_POST['vehicle_registration'] ?? '')) ?>"></div>
                <div class="field"><label for="license_number">Driver license number</label><input id="license_number" name="license_number" maxlength="100" required value="<?= driverPortalEscape((string)($_POST['license_number'] ?? '')) ?>"></div>
                <div class="field"><label for="license_document">Driver's license document</label><div class="file-box"><input id="license_document" name="license_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required><span class="hint">PDF or clear image · up to 5 MB</span></div></div>
                <div class="field"><label for="valid_id_document">Valid ID document</label><div class="file-box"><input id="valid_id_document" name="valid_id_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required><span class="hint">PDF or clear image · up to 5 MB</span></div></div>
            </div>
            <button class="submit" type="submit">Submit application</button>
            <p class="footnote">Your documents are private and are only available to authorized administrators for application review. Your application status will be Pending until reviewed.</p>
        </form>
        <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= driverPortalEscape(csrf_token()) ?>">
            <input type="hidden" name="action" value="login">
            <div class="grid">
                <div class="field full"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="255" autocomplete="email" required value="<?= driverPortalEscape($email) ?>"></div>
                <div class="field full"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required></div>
            </div>
            <button class="submit" type="submit">Sign in to driver workspace</button>
            <p class="footnote">Pending and rejected applications cannot access delivery assignments. <a href="driver_portal.php?mode=register">Submit a driver application</a></p>
        </form>
        <?php endif; ?>
    </section>
    <section class="workflow" aria-label="Driver delivery workflow">
        <strong>After approval, your delivery flow</strong>
        <ol><li><b>Go online</b>Open your workspace and share GPS when ready.</li><li><b>Accept a request</b>Review assigned order details before accepting.</li><li><b>Pick up and deliver</b>Confirm pickup, navigate, and hand off the order.</li><li><b>Finish your shift</b>Confirm the customer received the delivery.</li></ol>
    </section>
</main>
</body>
</html>
