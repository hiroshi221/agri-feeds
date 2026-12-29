<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/bank_transfer_payment_helper.php';

echo 'Expired bank transfer orders: ' . expireUnpaidBankTransfers($conn) . PHP_EOL;