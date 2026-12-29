DROP TABLE IF EXISTS message_payments;

ALTER TABLE product_variants
    DROP COLUMN IF EXISTS upper_price,
    DROP COLUMN IF EXISTS upper_lower_price;
