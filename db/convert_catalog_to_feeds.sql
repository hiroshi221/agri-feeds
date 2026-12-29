START TRANSACTION;

INSERT INTO product_category (category_name)
SELECT 'Commercial Feeds (Bulk)'
WHERE NOT EXISTS (
    SELECT 1 FROM product_category WHERE category_name = 'Commercial Feeds (Bulk)'
);

INSERT INTO product_category (category_name)
SELECT 'Retail Feeds & Supplements'
WHERE NOT EXISTS (
    SELECT 1 FROM product_category WHERE category_name = 'Retail Feeds & Supplements'
);

INSERT INTO product_category (category_name)
SELECT 'Veterinary Medicines'
WHERE NOT EXISTS (
    SELECT 1 FROM product_category WHERE category_name = 'Veterinary Medicines'
);

INSERT INTO product_category (category_name)
SELECT 'Other Agricultural Products'
WHERE NOT EXISTS (
    SELECT 1 FROM product_category WHERE category_name = 'Other Agricultural Products'
);

UPDATE product AS p
INNER JOIN product_category AS old_category
    ON old_category.category_id = p.category_id
INNER JOIN product_category AS new_category
    ON new_category.category_name = 'Other Agricultural Products'
SET p.category_id = new_category.category_id
WHERE old_category.category_name = 'Farm Tools & Equipment';

UPDATE product_variants AS pv
INNER JOIN product AS p ON p.product_id = pv.product_id
INNER JOIN product_category AS pc ON pc.category_id = p.category_id
SET pv.is_active = 0
WHERE pc.category_name IN (
    'Document Printing',
    'Tarpaulin',
    'ID & Cards',
    'Invitations',
    'Stickers & Labels',
    'Photo Printing',
    'T-shirt / Sublimation',
    'Cap Printing',
    'Sash Printing',
    'Trophy & Plaque',
    'Other Printing',
    'Campaign T-Shirt',
    'Jersey Sublimation',
    'Printed Products'
);

UPDATE product_variants AS pv
INNER JOIN product AS p ON p.product_id = pv.product_id
SET pv.is_active = 0
WHERE pv.is_active = 1
  AND p.product_name IN (
      'Swine Feed Sack',
      'Poultry Feed Sack',
      'Retail Feed Bag',
      'Feed Premix',
      'Vitamin Supplement',
      'Dewormer',
      'Antibiotic',
      'Vaccine',
      'Feed Additive',
      'Automatic Feeder',
      'Drinker',
      'Livestock Syringe'
  )
  AND p.price = 0;

UPDATE product AS p
INNER JOIN product_category AS pc ON pc.category_id = p.category_id
SET p.is_active = 0,
    p.category_id = 0
WHERE pc.category_name IN (
    'Document Printing',
    'Tarpaulin',
    'ID & Cards',
    'Invitations',
    'Stickers & Labels',
    'Photo Printing',
    'T-shirt / Sublimation',
    'Cap Printing',
    'Sash Printing',
    'Trophy & Plaque',
    'Other Printing',
    'Campaign T-Shirt',
    'Jersey Sublimation',
    'Printed Products'
);

UPDATE product
SET is_active = 0
WHERE price = 0
  AND product_name IN (
      'Swine Feed Sack',
      'Poultry Feed Sack',
      'Retail Feed Bag',
      'Feed Premix',
      'Vitamin Supplement',
      'Dewormer',
      'Antibiotic',
      'Vaccine',
      'Feed Additive',
      'Automatic Feeder',
      'Drinker',
      'Livestock Syringe'
  );

SET @delete_legacy_category_map = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = 'product_category_map'
    ),
    'DELETE pcm FROM product_category_map AS pcm INNER JOIN product_category AS pc ON pc.category_id = pcm.category_id WHERE pc.category_name IN (''Document Printing'', ''Tarpaulin'', ''ID & Cards'', ''Invitations'', ''Stickers & Labels'', ''Photo Printing'', ''T-shirt / Sublimation'', ''Cap Printing'', ''Sash Printing'', ''Trophy & Plaque'', ''Other Printing'', ''Campaign T-Shirt'', ''Jersey Sublimation'', ''Printed Products'', ''Farm Tools & Equipment'')',
    'SELECT 1'
);
PREPARE delete_legacy_category_map FROM @delete_legacy_category_map;
EXECUTE delete_legacy_category_map;
DEALLOCATE PREPARE delete_legacy_category_map;

DELETE FROM product_category
WHERE category_name IN (
    'Document Printing',
    'Tarpaulin',
    'ID & Cards',
    'Invitations',
    'Stickers & Labels',
    'Photo Printing',
    'T-shirt / Sublimation',
    'Cap Printing',
    'Sash Printing',
    'Trophy & Plaque',
    'Other Printing',
    'Campaign T-Shirt',
    'Jersey Sublimation',
    'Printed Products',
    'Farm Tools & Equipment'
);

COMMIT;