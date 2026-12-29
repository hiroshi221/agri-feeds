-- Allow product gender/size groups beyond the original male/female/unisex enum.
-- Converts existing enum values to text without changing their current values.
ALTER TABLE `product`
  MODIFY COLUMN `gender` VARCHAR(30) NOT NULL DEFAULT 'unisex';
