ALTER TABLE customer_orders
    ADD COLUMN delivery_proof_image VARCHAR(255) DEFAULT NULL AFTER delivered_at,
    ADD COLUMN cancellation_reason VARCHAR(500) DEFAULT NULL AFTER delivery_proof_image;

ALTER TABLE delivery_tracking
    ADD COLUMN actor_type VARCHAR(24) NOT NULL DEFAULT 'system' AFTER driver_id,
    ADD COLUMN actor_name VARCHAR(120) DEFAULT NULL AFTER actor_type;
