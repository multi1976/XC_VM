-- 0.13.0: golive's lines of the streams' errors, so they are found without reading the whole log.
CREATE TABLE IF NOT EXISTS `source_health_golive_lines` (
  `error_id` bigint(20) NOT NULL,
  `date` int(11) NOT NULL,
  `stream_id` int(11) NOT NULL,
  `server_id` int(11) NOT NULL DEFAULT 0,
  `error` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`error_id`, `date`),
  KEY `stream_date` (`stream_id`, `date`),
  KEY `date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
