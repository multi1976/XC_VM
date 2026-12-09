-- 0.10.0: what Source Health thinks of each source, for other modules to read (golive),
-- and the peak of each provider account's active connections over the last day (Overview).
CREATE TABLE IF NOT EXISTS `source_health_scores` (
  `stream_id` int(11) NOT NULL,
  `source_hash` char(32) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `score` smallint(6) DEFAULT NULL,
  `confidence` varchar(8) NOT NULL DEFAULT 'none',
  `status` varchar(8) NOT NULL DEFAULT '',
  `profile` varchar(190) NOT NULL DEFAULT '',
  `video_codec` varchar(32) NOT NULL DEFAULT '',
  `width` int(11) NOT NULL DEFAULT 0,
  `height` int(11) NOT NULL DEFAULT 0,
  `audio_codec` varchar(32) NOT NULL DEFAULT '',
  `excluded` tinyint(1) NOT NULL DEFAULT 0,
  `excluded_why` varchar(120) NOT NULL DEFAULT '',
  `excluded_since` int(11) NOT NULL DEFAULT 0,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`stream_id`, `source_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `source_health_account_samples` (
  `account_hash` char(32) NOT NULL,
  `at` int(11) NOT NULL,
  `active` int(11) NOT NULL,
  PRIMARY KEY (`account_hash`, `at`),
  KEY `at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `source_health_accounts`
  ADD COLUMN IF NOT EXISTS `peak_active` int(11) DEFAULT NULL AFTER `active_cons`,
  ADD COLUMN IF NOT EXISTS `peak_at` int(11) DEFAULT NULL AFTER `peak_active`;
