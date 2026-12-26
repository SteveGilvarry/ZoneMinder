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

--
-- An option on a simple Options page has the page after its tab in Category.
-- What ZoneMinder keeps for itself leaves the pages.
--

SELECT 'Putting options on the simple pages';
UPDATE `Config` SET `Category` = 'web/general'
 WHERE `Name` IN (
   'ZM_CSS_DEFAULT',
   'ZM_LANG_DEFAULT',
   'ZM_LOCALE_DEFAULT',
   'ZM_WEB_HOMEVIEW',
   'ZM_WEB_TITLE'
 );
UPDATE `Config` SET `Category` = 'auth/login'
 WHERE `Name` IN (
   'ZM_OPT_USE_AUTH',
   'ZM_OPT_USE_REMEMBER_ME'
 );
UPDATE `Config` SET `Category` = 'system/login'
 WHERE `Name` IN (
   'ZM_OPT_USE_API'
 );
UPDATE `Config` SET `Category` = 'system/general'
 WHERE `Name` IN (
   'ZM_TIMEZONE'
 );
UPDATE `Config` SET `Category` = 'logging/system'
 WHERE `Name` IN (
   'ZM_LOG_DATABASE_LIMIT'
 );
UPDATE `Config` SET `Category` = 'web/alerts'
 WHERE `Name` IN (
   'ZM_WEB_SOUND_ON_ALARM',
   'ZM_WEB_ALARM_SOUND'
 );
UPDATE `Config` SET `Category` = 'mail/alerts'
 WHERE `Name` IN (
   'ZM_OPT_EMAIL',
   'ZM_EMAIL_HOST',
   'ZM_FROM_EMAIL',
   'ZM_URL'
 );
UPDATE `Config` SET `Category` = 'system/system'
 WHERE `Name` IN (
   'ZM_OPT_CONTROL',
   'ZM_CHECK_FOR_UPDATES'
 );
UPDATE `Config` SET `Category` = 'telemetry/system'
 WHERE `Name` IN (
   'ZM_TELEMETRY_DATA'
 );
UPDATE `Config` SET `Category` = 'dynamic'
 WHERE `Name` IN (
   'ZM_TELEMETRY_UUID',
   'ZM_TELEMETRY_LAST_UPLOAD',
   'ZM_DYN_LAST_VERSION',
   'ZM_DYN_CURR_VERSION',
   'ZM_DYN_DB_VERSION',
   'ZM_DYN_LAST_CHECK',
   'ZM_DYN_NEXT_REMINDER'
 );
UPDATE `Config` SET `Category` = 'web/recordings'
 WHERE `Name` IN (
   'ZM_WEB_EVENT_SORT_ORDER',
   'ZM_WEB_EVENTS_PER_PAGE',
   'ZM_WEB_LIST_THUMBS'
 );
UPDATE `Config` SET `Category` = 'system'
 WHERE `Name` IN (
   'ZM_UPDATE_CHECK_PROXY'
 );
