CREATE TABLE IF NOT EXISTS `channel_matcher_undo` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch` char(16) NOT NULL,
  `stream_id` int(11) NOT NULL,
  `kind` varchar(8) NOT NULL,
  `epg_id` int(11) DEFAULT NULL,
  `channel_id` varchar(255) DEFAULT NULL,
  `epg_lang` varchar(255) DEFAULT NULL,
  `stream_icon` mediumtext DEFAULT NULL,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `batch` (`batch`),
  KEY `kind_created` (`kind`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
