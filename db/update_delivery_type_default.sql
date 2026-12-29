ALTER TABLE customer_orders
    MODIFY COLUMN delivery_type VARCHAR(20) NOT NULL DEFAULT 'delivery';
