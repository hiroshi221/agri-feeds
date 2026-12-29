<?php

return [
    'free_delivery_subtotal' => 3000.00,
    'distance_tiers' => [
        ['max_km' => 3.00, 'fee' => 50.00],
        ['max_km' => 7.00, 'fee' => 70.00],
        ['max_km' => 12.00, 'fee' => 100.00],
        ['max_km' => 20.00, 'fee' => 150.00],
    ],
    'over_20_per_km' => 10.00,
    'heavy_order_threshold_kg' => 30.00,
    'heavy_order_surcharge_per_kg' => 2.00,
    'default_item_weight_kg' => 1.00,
    'low_stock_threshold' => 5,
    'etrike_capacity_kg' => 200.00,
    'delivery_vehicle_label' => 'e-trike',
    'delivery_vehicle_types' => ['E-trike', 'Motorcycle'],
    'delivered_auto_complete_days' => 7,
    'city_label' => 'Davao City',
    'geocode_context' => 'Toril, Davao City, Philippines',
    'default_store_location' => [
        'latitude' => 7.0228,
        'longitude' => 125.4984,
    ],
    'service_area' => [
        'center_latitude' => 7.0228,
        'center_longitude' => 125.4984,
        'radius_km' => 30.00,
    ],
    'barangays' => [
        'Bato', 'Bayabas', 'Binugao', 'Camansi', 'Catigan',
        'Crossing Bayabas', 'Daliao', 'Daliaon Plantation', 'Eden',
        'Kilate', 'Lizada', 'Lubogan', 'Marapangi', 'Mulig',
        'Sibulan', 'Sirawan', 'Tagluno', 'Tibuloy', 'Toril Proper',
        'Tungkalan',
    ],
    'delivery_time_slots' => [
        '08:00-10:00',
        '10:00-12:00',
        '12:00-14:00',
        '14:00-16:00',
        '16:00-18:00',
    ],
    'estimated_delivery_hours' => 2,
];
