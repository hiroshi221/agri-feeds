<?php
require_once __DIR__ . '/check_merchant.php';
require_once __DIR__ . '/../csrf_helper.php';
require_once __DIR__ . '/../merchant_portal_service.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if (strlen($password) < 12) {
        $error = 'Choose a password with at least 12 characters.';
    } elseif (!hash_equals($password, $confirm)) {
        $error = 'The passwords do not match.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE merchant_accounts SET password_hash = ?, must_change_password = 0, failed_attempts = 0, locked_until = NULL WHERE account_id = ? AND merchant_id = ?');
        if (!$stmt) {
            error_log('Merchant password change could not be prepared: ' . $conn->error);
            $error = 'Unable to save the password right now.';
        } else {
            $stmt->bind_param('sii', $hash, $merchantAccountId, $merchantId);
            if (!$stmt->execute()) {
                error_log('Merchant password change failed: ' . $stmt->error);
                $error = 'Unable to save the password right now.';
            } else {
                header('Location: merchant_dashboard.php');
                exit;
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
    <title>Change Password - AgriFeeds Merchant</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex min-h-screen items-center justify-center bg-orange-50 p-4">
    <main class="w-full max-w-md rounded-2xl bg-white p-7 shadow-xl">
        <h1 class="text-2xl font-bold text-gray-900">Change your password</h1>
        <p class="mt-2 text-sm text-gray-600">Set a new password before using the merchant portal.</p>
        <?php if ($error !== ''): ?><p role="alert" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700"><?= merchantPortalEscape($error) ?></p><?php endif; ?>
        <form method="post" class="mt-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
            <label class="block text-sm font-medium">New password
                <input type="password" name="password" minlength="12" autocomplete="new-password" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5">
            </label>
            <label class="block text-sm font-medium">Confirm new password
                <input type="password" name="confirm_password" minlength="12" autocomplete="new-password" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5">
            </label>
            <button class="w-full rounded-lg bg-orange-600 px-4 py-3 font-semibold text-white">Save password</button>
        </form>
    </main>
</body>
</html>
