ALTER TABLE customer
    ADD COLUMN delivery_barangay VARCHAR(120) DEFAULT NULL AFTER address,
    ADD COLUMN delivery_street_purok VARCHAR(180) DEFAULT NULL AFTER delivery_barangay,
    ADD COLUMN delivery_landmark VARCHAR(180) DEFAULT NULL AFTER delivery_street_purok,
    ADD COLUMN delivery_latitude DECIMAL(10,7) DEFAULT NULL AFTER delivery_landmark,
    ADD COLUMN delivery_longitude DECIMAL(10,7) DEFAULT NULL AFTER delivery_latitude;
