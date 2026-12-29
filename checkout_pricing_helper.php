<?php

const CHECKOUT_BANK_TRANSFER_MODE = 'Bank Transfer';
const CHECKOUT_COD_MODE = 'Cash on Delivery (COD)';
const CHECKOUT_GCASH_COD_MODE = 'GCash+COD';

function supportedCheckoutPaymentModes(): array
{
    return ['GCash', CHECKOUT_BANK_TRANSFER_MODE, CHECKOUT_COD_MODE];
}

function isManualVerificationPayment(string $paymentMode): bool
{
    return in_array($paymentMode, [
        'GCash',
        CHECKOUT_BANK_TRANSFER_MODE,
    ], true);
}

function isCashOnDeliveryPayment(string $paymentMode): bool
{
    return $paymentMode === CHECKOUT_COD_MODE;
}

function isCashOnDeliverySplitPayment(string $paymentMode): bool
{
    return false;
}

function checkoutPricingDefaults(): array
{
    return [
        'down_payment_cutoff' => 5000.00,
        'down_payment_low_rate' => 10.00,
        'down_payment_high_rate' => 15.00,
        'delivery_fee' => 0.00,
    ];
}

function loadCheckoutPricingConfig(mysqli $conn): array
{
    $config = checkoutPricingDefaults();
    $keys = [
        'checkout_down_payment_cutoff' => 'down_payment_cutoff',
        'checkout_down_payment_low_rate' => 'down_payment_low_rate',
        'checkout_down_payment_high_rate' => 'down_payment_high_rate',
        'checkout_delivery_fee' => 'delivery_fee',
    ];
    $stmt = $conn->prepare('SELECT meta_field, meta_value FROM system_info WHERE meta_field IN (?, ?, ?, ?)');
    if (!$stmt) {
        throw new RuntimeException('Unable to load checkout pricing settings.');
    }
    $fields = array_keys($keys);
    $stmt->bind_param('ssss', $fields[0], $fields[1], $fields[2], $fields[3]);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load checkout pricing settings.');
    }
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $key = $keys[$row['meta_field']] ?? null;
        if ($key === null || !is_numeric($row['meta_value'])) {
            continue;
        }
        $value = (float)$row['meta_value'];
        if (!is_finite($value)
            || $value < 0
            || ($key === 'down_payment_cutoff' && $value <= 0)
            || (($key === 'down_payment_low_rate' || $key === 'down_payment_high_rate') && ($value <= 0 || $value > 100))) {
            error_log('Ignoring invalid checkout pricing setting: ' . $row['meta_field']);
            continue;
        }
        $config[$key] = $value;
    }
    return $config;
}

function saveCheckoutPricingConfig(mysqli $conn, array $config): void
{
    $settings = [
        'checkout_down_payment_cutoff' => $config['down_payment_cutoff'],
        'checkout_down_payment_low_rate' => $config['down_payment_low_rate'],
        'checkout_down_payment_high_rate' => $config['down_payment_high_rate'],
        'checkout_delivery_fee' => $config['delivery_fee'],
    ];
    $stmt = $conn->prepare('INSERT INTO system_info (meta_field, meta_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare checkout pricing settings.');
    }
    $conn->begin_transaction();
    try {
        foreach ($settings as $field => $value) {
            $valueText = number_format((float)$value, 2, '.', '');
            $stmt->bind_param('ss', $field, $valueText);
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to save checkout pricing settings.');
            }
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function calculateCheckoutPricing(float $productSubtotal, string $deliveryMethod, array $config): array
{
    $subtotal = round(max(0, $productSubtotal), 2);
    $deliveryFee = $deliveryMethod === 'Delivery' ? round(max(0, (float)$config['delivery_fee']), 2) : 0.00;
    $total = round($subtotal + $deliveryFee, 2);
    $rate = $total <= (float)$config['down_payment_cutoff']
        ? (float)$config['down_payment_low_rate']
        : (float)$config['down_payment_high_rate'];
    $downPayment = round($total * $rate / 100, 2);

    return [
        'product_subtotal' => $subtotal,
        'delivery_fee' => $deliveryFee,
        'total' => $total,
        'down_payment_rate' => $rate,
        'down_payment' => $downPayment,
        'remaining_balance' => round(max(0, $total - $downPayment), 2),
    ];
}

function gpsDeliveryPricingRules(): array
{
    $config = loadCheckoutDeliveryConfig();
    return [
        'origin_latitude' => (float)$config['service_area']['center_latitude'],
        'origin_longitude' => (float)$config['service_area']['center_longitude'],
        'free_delivery_subtotal' => (float)$config['free_delivery_subtotal'],
        'tiers' => array_map(static function (array $tier): array {
            return ['max_distance_km' => $tier['max_km'], 'fee' => $tier['fee']];
        }, $config['distance_tiers']),
        'over_20_per_km' => (float)$config['over_20_per_km'],
    ];
}

function loadCheckoutDeliveryConfig(): array
{
    $config = require __DIR__ . '/checkout_delivery_config.php';
    if (!is_array($config)) {
        throw new RuntimeException('Checkout delivery configuration must return an array.');
    }
    return $config;
}

function calculateHaversineDistanceKm(float $originLatitude, float $originLongitude, float $latitude, float $longitude): float
{
    foreach ([$originLatitude, $originLongitude, $latitude, $longitude] as $coordinate) {
        if (!is_finite($coordinate)) {
            throw new InvalidArgumentException('Valid coordinates are required.');
        }
    }
    if (abs($originLatitude) > 90 || abs($latitude) > 90
        || abs($originLongitude) > 180 || abs($longitude) > 180) {
        throw new InvalidArgumentException('Coordinates are outside their valid range.');
    }

    $originLatitudeRadians = deg2rad($originLatitude);
    $latitudeRadians = deg2rad($latitude);
    $latitudeDelta = $latitudeRadians - $originLatitudeRadians;
    $longitudeDelta = deg2rad($longitude - $originLongitude);
    $haversine = sin($latitudeDelta / 2) ** 2
        + cos($originLatitudeRadians) * cos($latitudeRadians) * sin($longitudeDelta / 2) ** 2;
    return 6371.0088 * 2 * atan2(sqrt($haversine), sqrt(max(0, 1 - $haversine)));
}

function checkoutLocationIsInServiceArea(float $latitude, float $longitude, ?array $config = null): bool
{
    $config = $config ?? loadCheckoutDeliveryConfig();
    $serviceArea = $config['service_area'];
    $distance = calculateHaversineDistanceKm(
        (float)$serviceArea['center_latitude'],
        (float)$serviceArea['center_longitude'],
        $latitude,
        $longitude
    );
    return $distance <= (float)$serviceArea['radius_km'];
}

function checkoutWeightFromLabel(string $label): float
{
    if (preg_match('/(\d+(?:\.\d+)?)\s*(?:kg|kilograms?)\b/i', $label, $matches) === 1) {
        return (float)$matches[1];
    }
    return 0.00;
}

function calculateConfiguredDeliveryPricing(
    float $subtotal,
    float $distanceKm,
    float $weightKg,
    ?array $config = null
): array {
    if (!is_finite($subtotal) || $subtotal < 0
        || !is_finite($distanceKm) || $distanceKm < 0
        || !is_finite($weightKg) || $weightKg < 0) {
        throw new InvalidArgumentException('Subtotal, distance, and weight must be non-negative numbers.');
    }
    $config = $config ?? loadCheckoutDeliveryConfig();
    $baseFee = 0.00;
    $tiers = $config['distance_tiers'];
    foreach ($tiers as $tier) {
        if ($distanceKm <= (float)$tier['max_km']) {
            $baseFee = (float)$tier['fee'];
            break;
        }
    }
    $lastTier = $tiers[count($tiers) - 1];
    if ($distanceKm > (float)$lastTier['max_km']) {
        $baseFee = (float)$lastTier['fee']
            + ($distanceKm - (float)$lastTier['max_km']) * (float)$config['over_20_per_km'];
    }

    $weightSurcharge = max(0, $weightKg - (float)$config['heavy_order_threshold_kg'])
        * (float)$config['heavy_order_surcharge_per_kg'];
    $preDiscountFee = round($baseFee + $weightSurcharge, 2);
    $deliveryDiscount = $subtotal >= (float)$config['free_delivery_subtotal'] ? $preDiscountFee : 0.00;

    return [
        'distance_km' => round($distanceKm, 2),
        'base_fee' => round($baseFee, 2),
        'weight_surcharge' => round($weightSurcharge, 2),
        'delivery_discount' => round($deliveryDiscount, 2),
        'delivery_fee' => round(max(0, $preDiscountFee - $deliveryDiscount), 2),
    ];
}

function calculateGpsDeliveryPricing(float $productSubtotal, float $latitude, float $longitude): array
{
    if (!is_finite($productSubtotal)
        || !is_finite($latitude)
        || !is_finite($longitude)
        || $latitude < -90
        || $latitude > 90
        || $longitude < -180
        || $longitude > 180) {
        throw new InvalidArgumentException('Valid delivery coordinates and order subtotal are required.');
    }

    $rules = gpsDeliveryPricingRules();
    $distanceKm = calculateHaversineDistanceKm(
        $rules['origin_latitude'],
        $rules['origin_longitude'],
        $latitude,
        $longitude
    );
    $delivery = calculateConfiguredDeliveryPricing($productSubtotal, $distanceKm, 0);
    return [
        'distance_km' => round($distanceKm, 2),
        'delivery_fee' => $delivery['delivery_fee'],
    ];
}

function validateCheckoutPayment(string $paymentMode, float $submittedAmount, array $pricing): ?string
{
    if (!is_finite($submittedAmount) || $submittedAmount < 0) {
        return 'Invalid payment amount.';
    }

    if (!in_array($paymentMode, supportedCheckoutPaymentModes(), true)) {
        return 'Choose a valid payment method.';
    }

    if ($paymentMode === CHECKOUT_COD_MODE) {
        return $submittedAmount > 0 ? 'Cash on Delivery does not require a payment amount in advance.' : null;
    }

    if ($submittedAmount === 0.0) {
        return (float)$pricing['total'] > 0
            ? 'Enter the calculated amount for the selected payment method.'
            : null;
    }

    $amount = round($submittedAmount, 2);
    if (abs($amount - (float)$pricing['total']) <= 0.01) {
        return null;
    }
    return 'The amount must match the full order total for this payment method.';
}
