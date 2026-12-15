CREATE TABLE IF NOT EXISTS `golive_loops` (
  `stream_id` int(11) NOT NULL,
  `server_id` int(11) NOT NULL DEFAULT 0,
  `since` int(11) NOT NULL,
  `source` varchar(32) NOT NULL DEFAULT '',
  `msg` varchar(190) NOT NULL DEFAULT '',
  `switched_to` varchar(32) NOT NULL DEFAULT '',
  `ended` int(11) NOT NULL DEFAULT 0,
  `seen` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`stream_id`, `server_id`, `since`),
  KEY `since` (`since`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
