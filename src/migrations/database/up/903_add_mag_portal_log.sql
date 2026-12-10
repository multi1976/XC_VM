CREATE TABLE IF NOT EXISTS `mag_portal_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `time` int(11) NOT NULL,
  `event` varchar(16) NOT NULL,
  `mag_id` int(11) DEFAULT NULL,
  `mac_hash` char(32) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `country` char(2) NOT NULL DEFAULT '',
  `isp` varchar(64) NOT NULL DEFAULT '',
  `sn_tail` varchar(8) NOT NULL DEFAULT '',
  `stb_type` varchar(20) NOT NULL DEFAULT '',
  `firmware` varchar(64) NOT NULL DEFAULT '',
  `user_agent` varchar(128) NOT NULL DEFAULT '',
  `detail` varchar(255) NOT NULL DEFAULT '',
  `server_id` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `time` (`time`),
  KEY `mag_time` (`mag_id`, `time`),
  KEY `mac_time` (`mac_hash`, `time`),
  KEY `ip_time` (`ip`, `time`),
  KEY `event_time` (`event`, `time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE `mag_devices` ADD COLUMN IF NOT EXISTS `seen_nets` varchar(255) NOT NULL DEFAULT '';
