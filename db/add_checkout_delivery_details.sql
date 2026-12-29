ALTER TABLE customer_orders
    ADD COLUMN delivery_barangay VARCHAR(120) DEFAULT NULL AFTER delivery_address,
    ADD COLUMN street_purok VARCHAR(180) DEFAULT NULL AFTER delivery_barangay,
    ADD COLUMN delivery_landmark VARCHAR(180) DEFAULT NULL AFTER street_purok,
    ADD COLUMN contact_name VARCHAR(120) DEFAULT NULL AFTER delivery_landmark,
    ADD COLUMN contact_phone VARCHAR(30) DEFAULT NULL AFTER contact_name,
    ADD COLUMN distance_km DECIMAL(8,2) DEFAULT NULL AFTER delivery_longitude,
    ADD COLUMN weight_kg DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER distance_km,
    ADD COLUMN store_id INT DEFAULT NULL AFTER merchant_id,
    ADD COLUMN delivery_discount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER delivery_fee,
    ADD COLUMN delivery_type VARCHAR(20) NOT NULL DEFAULT 'delivery' AFTER delivery_method,
    ADD COLUMN scheduled_date DATE DEFAULT NULL AFTER scheduled_release,
    ADD COLUMN scheduled_slot VARCHAR(30) DEFAULT NULL AFTER scheduled_date,
    ADD COLUMN rider_notes TEXT DEFAULT NULL AFTER order_notes;

ALTER TABLE product
    ADD COLUMN weight_kg DECIMAL(10,3) DEFAULT NULL AFTER unit;

ALTER TABLE product_variants
    ADD COLUMN weight_kg DECIMAL(10,3) DEFAULT NULL AFTER size;
