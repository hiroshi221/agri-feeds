<?php
require_once __DIR__ . '/../session_bootstrap.php';
require_once __DIR__ . '/../security_headers.php';
require_once __DIR__ . '/../db_conn.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../merchant_portal_service.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $now = new DateTimeImmutable('now');
    $sessionLockUntil = (int)($_SESSION['merchant_unknown_lock_until'] ?? 0);

    if ($sessionLockUntil > time()) {
        $error = 'Too many unsuccessful attempts. Please wait before trying again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $error = 'Invalid email or password.';
    } else {
        $stmt = $conn->prepare("
            SELECT ma.account_id, ma.merchant_id, ma.email, ma.password_hash, ma.is_active,
                   ma.must_change_password, ma.failed_attempts, ma.locked_until, ps.status
            FROM merchant_accounts ma
            INNER JOIN partner_stores ps ON ps.merchant_id = ma.merchant_id
            WHERE ma.email = ?
            LIMIT 1
        ");
        if (!$stmt) {
            error_log('Merchant login query could not be prepared: ' . $conn->error);
            http_response_code(503);
            exit('Merchant login is temporarily unavailable.');
        }
        $stmt->bind_param('s', $email);
        if (!$stmt->execute()) {
            error_log('Merchant login query failed: ' . $stmt->error);
            http_response_code(503);
            exit('Merchant login is temporarily unavailable.');
        }
        $account = $stmt->get_result()->fetch_assoc();
        $locked = $account && !empty($account['locked_until'])
            && new DateTimeImmutable((string)$account['locked_until']) > $now;
        $valid = $account
            && !$locked
            && (int)$account['is_active'] === 1
            && $account['status'] === 'active'
            && password_verify($password, (string)$account['password_hash']);

        if ($valid) {
            session_regenerate_id(true);
            unset(
                $_SESSION['admin_id'],
                $_SESSION['admin_email'],
                $_SESSION['user_id'],
                $_SESSION['username'],
                $_SESSION['email']
            );
            $_SESSION['type'] = 'merchant';
            $_SESSION['merchant_id'] = (int)$account['merchant_id'];
            $_SESSION['merchant_account_id'] = (int)$account['account_id'];
            $_SESSION['merchant_email'] = (string)$account['email'];
            unset($_SESSION['merchant_unknown_failures'], $_SESSION['merchant_unknown_lock_until'], $_SESSION['csrf_token']);
            csrf_token();
            $resetStmt = $conn->prepare('UPDATE merchant_accounts SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE account_id = ?');
            if (!$resetStmt) {
                error_log('Merchant login state update could not be prepared: ' . $conn->error);
                http_response_code(503);
                exit('Merchant login is temporarily unavailable.');
            }
            $accountId = (int)$account['account_id'];
            $resetStmt->bind_param('i', $accountId);
            if (!$resetStmt->execute()) {
                error_log('Merchant login state update failed: ' . $resetStmt->error);
                http_response_code(503);
                exit('Merchant login is temporarily unavailable.');
            }
            header('Location: ' . ((int)$account['must_change_password'] === 1 ? 'merchant_change_password.php' : 'merchant_dashboard.php'));
            exit;
        }

        if ($account && !$locked) {
            $failStmt = $conn->prepare('UPDATE merchant_accounts SET locked_until = IF(failed_attempts + 1 >= 5, DATE_ADD(NOW(), INTERVAL 15 MINUTE), NULL), failed_attempts = failed_attempts + 1 WHERE account_id = ?');
            if (!$failStmt) {
                error_log('Merchant failed-login update could not be prepared: ' . $conn->error);
            } elseif (!$account) {
                $accountId = (int)$account['account_id'];
                $failStmt->bind_param('i', $accountId);
                if (!$failStmt->execute()) {
                    error_log('Merchant failed-login update failed: ' . $failStmt->error);
                }
            }
        } else {
            $unknownFailures = (int)($_SESSION['merchant_unknown_failures'] ?? 0) + 1;
            $_SESSION['merchant_unknown_failures'] = $unknownFailures;
            if (merchantPortalLoginLockMinutes($unknownFailures) > 0) {
                $_SESSION['merchant_unknown_lock_until'] = time() + 900;
            }
        }
        $error = 'Invalid email or password.';
    }
}

if (($_GET['disabled'] ?? '') === '1') {
    $error = 'This merchant login is disabled or the store is not active. Contact AgriFeeds support.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Merchant Login - AgriFeeds</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex min-h-screen items-center justify-center bg-orange-50 p-4">
    <main class="w-full max-w-md rounded-2xl border border-orange-100 bg-white p-7 shadow-xl">
        <a href="../index.php" class="text-sm font-semibold text-orange-600">AgriFeeds</a>
        <h1 class="mt-3 text-2xl font-bold text-gray-900">Merchant Portal</h1>
        <p class="mt-2 text-sm text-gray-600">Sign in with the separate merchant login provided by AgriFeeds.</p>
        <?php if ($error !== ''): ?><p role="alert" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700"><?= merchantPortalEscape($error) ?></p><?php endif; ?>
        <form method="post" class="mt-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
            <label class="block text-sm font-medium text-gray-700">Email
                <input type="email" name="email" autocomplete="username" required maxlength="255" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5">
            </label>
            <label class="block text-sm font-medium text-gray-700">Password
                <input type="password" name="password" autocomplete="current-password" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5">
            </label>
            <button class="w-full rounded-lg bg-orange-600 px-4 py-3 font-semibold text-white hover:bg-orange-700">Sign in</button>
        </form>
        <p class="mt-5 text-xs text-gray-500">Merchant access is separate from administrator and customer accounts.</p>
    </main>
</body>
</html>
