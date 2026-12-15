CREATE TABLE IF NOT EXISTS `restream_watch_lines` (
  `user_id` int(11) NOT NULL,
  `enabled` tinyint(4) NOT NULL DEFAULT 1,
  `enabled_at` int(11) NOT NULL,
  `enabled_by` int(11) DEFAULT NULL,
  `original_ips` mediumtext DEFAULT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `restream_watch_ips` (
  `user_id` int(11) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `state` varchar(16) NOT NULL,
  `source` varchar(16) NOT NULL,
  `first_seen` int(11) NOT NULL,
  `last_seen` int(11) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `tool` tinyint(4) NOT NULL DEFAULT 0,
  `isp` varchar(190) NOT NULL DEFAULT '',
  `country` varchar(8) NOT NULL DEFAULT '',
  `decided_at` int(11) DEFAULT NULL,
  `decided_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`user_id`, `ip`),
  KEY `state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `restream_watch_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `time` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `kind` varchar(16) NOT NULL,
  `level` varchar(8) NOT NULL,
  `ips` text NOT NULL,
  `detail` text NOT NULL,
  `seen` tinyint(4) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `time` (`time`),
  KEY `user_id` (`user_id`, `time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `restream_watch_settings` (
  `name` varchar(32) NOT NULL,
  `value` text NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `restream_watch_seen` (
  `user_id` int(11) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `first_seen` int(11) NOT NULL,
  `last_seen` int(11) NOT NULL,
  `country` varchar(8) NOT NULL DEFAULT '',
  `isp` varchar(190) NOT NULL DEFAULT '',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`user_id`, `ip`),
  KEY `last_seen` (`last_seen`),
  KEY `ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `restream_watch_hosts` (
  `ip` varchar(45) NOT NULL,
  `checked_at` int(11) NOT NULL,
  `found` tinyint(4) NOT NULL DEFAULT 0,
  `port` int(11) NOT NULL DEFAULT 0,
  `what` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`ip`),
  KEY `checked_at` (`checked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
