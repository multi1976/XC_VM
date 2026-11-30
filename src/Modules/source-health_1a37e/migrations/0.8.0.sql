-- 0.8.0: old stream IDs pointed at new ones (StreamAliases), written as nginx rewrites.
CREATE TABLE IF NOT EXISTS `source_health_aliases` (
  `old_id` int(11) NOT NULL,
  `new_id` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`old_id`),
  KEY `new_id` (`new_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
