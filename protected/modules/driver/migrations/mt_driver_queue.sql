-- Driver Queue table (WIB Riders) – single row per driver, UNIQUE(driver_id).
-- Run with your DB prefix; default prefix is mt_ (table name: mt_driver_queue).

-- Create table if not exists (adjust prefix if different)
CREATE TABLE IF NOT EXISTS `mt_driver_queue` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `driver_id` int(11) NOT NULL,
  `joined_at` datetime NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'queued',
  PRIMARY KEY (`id`),
  UNIQUE KEY `driver_id` (`driver_id`),
  KEY `status_joined` (`status`,`joined_at`,`driver_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- If table already existed without UNIQUE(driver_id), add it (run only if needed):
-- ALTER TABLE `mt_driver_queue` ADD UNIQUE KEY `driver_id` (`driver_id`);

-- Optional: drop left_at if you had it from an older schema (uncomment if desired):
-- ALTER TABLE `mt_driver_queue` DROP COLUMN IF EXISTS `left_at`;
