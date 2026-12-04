ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `epg_token_links` tinyint(1) DEFAULT '0';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `epg_base_url` varchar(255) DEFAULT '';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `images_base_url` varchar(255) DEFAULT '';
CREATE TABLE IF NOT EXISTS `line_epg_tokens` (
  `user_id` int(11) NOT NULL,
  `token` char(32) NOT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_bin;
