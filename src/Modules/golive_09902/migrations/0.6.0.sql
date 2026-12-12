CREATE TABLE IF NOT EXISTS `golive_options` (
  `stream_id` int(11) NOT NULL,
  `clock_repair` varchar(8) NOT NULL DEFAULT 'auto',
  PRIMARY KEY (`stream_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
