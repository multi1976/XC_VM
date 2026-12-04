DROP TABLE IF EXISTS `line_epg_tokens`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `images_base_url`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `epg_base_url`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `epg_token_links`;
