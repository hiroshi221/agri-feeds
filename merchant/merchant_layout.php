<?php

require_once __DIR__ . '/../csrf_helper.php';

function merchantPortalRenderHeader(string $title, string $activePage, string $storeName): void
{
    $links = [
        'merchant_dashboard.php' => 'Dashboard',
        'merchant_orders.php' => 'Orders',
        'merchant_products.php' => 'Products & stock',
        'merchant_statements.php' => 'Statements',
    ];
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= merchantPortalEscape($title) ?> - AgriFeeds Merchant Portal</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <style>
            :root { color-scheme: light; }
            body { background:#fffaf7; color:#1f2937; font-family:Inter,system-ui,sans-serif; }
            .merchant-orange { background:#ff6b35; }
            .merchant-link-active { background:#fff1e9; color:#d94b19; font-weight:700; }
        </style>
    </head>
    <body class="min-h-screen">
        <header class="border-b border-orange-100 bg-white">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6">
                <div>
                    <a href="merchant_dashboard.php" class="text-xl font-extrabold text-gray-900">AgriFeeds <span class="text-orange-600">Merchant</span></a>
                    <p class="mt-1 text-sm text-gray-500"><?= merchantPortalEscape($storeName) ?></p>
                </div>
                <form method="post" action="merchant_logout.php">
                    <input type="hidden" name="csrf_token" value="<?= merchantPortalEscape(csrf_token()) ?>">
                    <button class="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Sign out</button>
                </form>
            </div>
            <nav class="mx-auto flex max-w-7xl gap-2 overflow-x-auto px-4 pb-3 sm:px-6" aria-label="Merchant navigation">
                <?php foreach ($links as $file => $label): ?>
                    <a class="shrink-0 rounded-lg px-4 py-2 text-sm <?= $file === $activePage ? 'merchant-link-active' : 'text-gray-600 hover:bg-gray-50' ?>" href="<?= merchantPortalEscape($file) ?>"><?= merchantPortalEscape($label) ?></a>
                <?php endforeach; ?>
            </nav>
        </header>
        <main class="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8">
    <?php
}

function merchantPortalRenderFooter(): void
{
    ?>
        </main>
    </body>
    </html>
    <?php
}
