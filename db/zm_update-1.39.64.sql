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

--
-- The high, medium and low bandwidth profiles are gone. The two settings that
-- stay as options take the value the high profile had, which most systems use.
-- zmupdate.pl -f removes the rows of the others.
--

SELECT 'Keeping the timeouts of the high bandwidth profile';
UPDATE IGNORE `Config` SET `Name` = 'ZM_WEB_VIEWING_TIMEOUT', `Category` = 'web'
  WHERE `Name` = 'ZM_WEB_H_VIEWING_TIMEOUT';
UPDATE IGNORE `Config` SET `Name` = 'ZM_WEB_AJAX_TIMEOUT', `Category` = 'web'
  WHERE `Name` = 'ZM_WEB_H_AJAX_TIMEOUT';

SELECT 'Checking for MaxBandwidth in Users';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Users'
  AND table_schema = DATABASE()
  AND column_name = 'MaxBandwidth'
  ) > 0,
"ALTER TABLE `Users` DROP COLUMN `MaxBandwidth`",
"SELECT 'Column MaxBandwidth already removed from Users'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
