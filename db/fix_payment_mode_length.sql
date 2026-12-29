ALTER TABLE customer_orders
    MODIFY COLUMN payment_mode VARCHAR(40) DEFAULT NULL;

UPDATE customer_orders
SET payment_mode = 'Cash on Delivery (COD)'
WHERE payment_mode = 'Cash on Delivery (CO';
