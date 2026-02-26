-- Fix MySQL definer issue for views and stored procedures
-- Run this script as root user: mysql -u root wheninbaguiotest < fix_definers.sql

USE wheninbaguiotest;

-- Get current user
SET @current_user = SUBSTRING_INDEX(USER(), '@', 1);
SET @current_host = SUBSTRING_INDEX(USER(), '@', -1);

-- Fix views with CURRENT_USER definer
SELECT CONCAT('ALTER DEFINER=`', @current_user, '`@`', @current_host, '` VIEW `', TABLE_NAME, '` AS ', VIEW_DEFINITION, ';') AS fix_sql
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = 'wheninbaguiotest'
AND DEFINER LIKE 'CURRENT_USER@%'
INTO OUTFILE 'c:/xampp/htdocs/restomulti/fix_views.sql'
LINES TERMINATED BY '\n';

-- Alternative: Update definer directly (MySQL 5.7.6+)
-- This will update all views to use the current user
SET @sql = CONCAT('UPDATE information_schema.VIEWS SET DEFINER = ''', @current_user, '@', @current_host, ''' WHERE TABLE_SCHEMA = ''wheninbaguiotest'' AND DEFINER LIKE ''CURRENT_USER@%''');
-- Note: Can't directly update information_schema, need to use ALTER VIEW instead

-- For stored procedures
SELECT CONCAT('ALTER DEFINER=`', @current_user, '`@`', @current_host, '` PROCEDURE `', ROUTINE_NAME, '`;') AS fix_sql
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = 'wheninbaguiotest'
AND DEFINER LIKE 'CURRENT_USER@%'
INTO OUTFILE 'c:/xampp/htdocs/restomulti/fix_procedures.sql'
LINES TERMINATED BY '\n';
