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
