-- 0.7.0: auto-rank may apply its safe changes. One switch, off until the operator turns it on,
-- and on each record the batch of the change applied (undone from Changes and undo).
CREATE TABLE IF NOT EXISTS `source_health_settings` (
  `name` varchar(64) NOT NULL,
  `value` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `source_health_rank_decisions`
  ADD COLUMN IF NOT EXISTS `applied_batch` char(16) DEFAULT NULL AFTER `on_air`;
