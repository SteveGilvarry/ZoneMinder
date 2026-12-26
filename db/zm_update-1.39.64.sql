--
-- This updates a 1.39.63 database to 1.39.64
--

--
-- X10 support is gone: the daemon, its options, the Devices page and the X10
-- tab on a monitor. These tables and the column held only X10 settings.
--

SELECT 'Removing the X10 tables';
DROP TABLE IF EXISTS `TriggersX10`;
DROP TABLE IF EXISTS `Devices`;
DELETE FROM `Menu_Items` WHERE `MenuKey` = 'Devices';

SELECT 'Checking for Triggers in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'Triggers'
  ) > 0,
"ALTER TABLE `Monitors` DROP COLUMN `Triggers`",
"SELECT 'Column Triggers already removed from Monitors'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
