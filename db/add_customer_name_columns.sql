ALTER TABLE customer
  ADD COLUMN first_name varchar(100) DEFAULT NULL AFTER name,
  ADD COLUMN last_name varchar(100) DEFAULT NULL AFTER first_name;

UPDATE customer
SET first_name = TRIM(SUBSTRING_INDEX(name, ' ', 1)),
    last_name = TRIM(SUBSTRING(name, LENGTH(SUBSTRING_INDEX(name, ' ', 1)) + 1))
WHERE (first_name IS NULL OR first_name = '')
  AND (last_name IS NULL OR last_name = '')
  AND name IS NOT NULL
  AND name <> '';