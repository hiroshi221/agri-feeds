-- Additive migration for persisting the delivery fee charged when an order is placed.
ALTER TABLE customer_orders
    ADD COLUMN delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER delivery_method;
