-- Run on the existing database, not on a replacement database.
-- Allows custom-only programs; existing values and records are not changed.
ALTER TABLE `workshops`
  MODIFY COLUMN `start_date` DATE NULL DEFAULT NULL,
  MODIFY COLUMN `end_date` DATE NULL DEFAULT NULL;
SHOW COLUMNS FROM `workshops` WHERE Field IN ('start_date', 'end_date', 'inclusive_dates');
