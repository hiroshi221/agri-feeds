<?php
if (!function_exists('set_security_headers')) {
    function set_security_headers(): void {
        if (headers_sent()) {
            return;
        }

        $isEmbeddedShopCheckout = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'customer_dashboard.php'
            && ($_GET['checkout_embed'] ?? '') === '1';

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: ' . ($isEmbeddedShopCheckout ? 'SAMEORIGIN' : 'DENY'));
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=' . ($isEmbeddedShopCheckout ? '(self)' : '()') . ', microphone=(), camera=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-XSS-Protection: 0');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        $frameAncestors = $isEmbeddedShopCheckout ? "'self'" : "'none'";
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https:; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.tailwindcss.com; font-src 'self' https://fonts.gstatic.com data:; script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors $frameAncestors;");
    }
}

set_security_headers();
