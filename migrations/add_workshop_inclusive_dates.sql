-- Run on the existing database before deploying the changed PHP code.
-- NULL = automatic range; text = custom dates. No data deleted or replaced.
SET @qatalyst_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workshops'
          AND COLUMN_NAME = 'inclusive_dates'),
  'SELECT ''inclusive_dates already exists'' AS migration_status',
  'ALTER TABLE `workshops` ADD COLUMN `inclusive_dates` TEXT NULL AFTER `end_date`'
);
PREPARE qatalyst_migration FROM @qatalyst_sql;
EXECUTE qatalyst_migration;
DEALLOCATE PREPARE qatalyst_migration;
SHOW COLUMNS FROM `workshops` LIKE 'inclusive_dates';
