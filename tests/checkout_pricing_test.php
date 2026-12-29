<?php

require_once __DIR__ . '/../checkout_pricing_helper.php';

$config = loadCheckoutDeliveryConfig();
$checks = [
    '3 km costs 50' => calculateConfiguredDeliveryPricing(1000, 3, 0, $config)['delivery_fee'] === 50.00,
    '7 km costs 70' => calculateConfiguredDeliveryPricing(1000, 7, 0, $config)['delivery_fee'] === 70.00,
    '12 km costs 100' => calculateConfiguredDeliveryPricing(1000, 12, 0, $config)['delivery_fee'] === 100.00,
    '20 km costs 150' => calculateConfiguredDeliveryPricing(1000, 20, 0, $config)['delivery_fee'] === 150.00,
    'over 20 km uses configured extra rate' => calculateConfiguredDeliveryPricing(1000, 21, 0, $config)['delivery_fee'] === 160.00,
    'heavy order surcharge is configurable' => calculateConfiguredDeliveryPricing(1000, 3, 32, $config)['delivery_fee'] === 54.00,
    '3000 subtotal gets free delivery' => calculateConfiguredDeliveryPricing(3000, 12, 0, $config)['delivery_fee'] === 0.00,
    '2999.99 subtotal is not free' => calculateConfiguredDeliveryPricing(2999.99, 12, 0, $config)['delivery_fee'] === 100.00,
    'outside service area is rejected' => !checkoutLocationIsInServiceArea(8.0, 125.4984, $config),
    'service area center is accepted' => checkoutLocationIsInServiceArea(
        $config['service_area']['center_latitude'],
        $config['service_area']['center_longitude'],
        $config
    ),
];

$failed = [];
foreach ($checks as $name => $passed) {
    if (!$passed) {
        $failed[] = $name;
    }
}

if ($failed) {
    fwrite(STDERR, "Failed: " . implode(', ', $failed) . PHP_EOL);
    exit(1);
}

echo count($checks) . " checkout pricing checks passed." . PHP_EOL;
