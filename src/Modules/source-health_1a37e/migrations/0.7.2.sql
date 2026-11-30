-- 0.7.2: loops, sources whose server pulls the same stream from this panel (LoopGuard).
-- Rebuilt by the cron every 15 minutes.
CREATE TABLE IF NOT EXISTS `source_health_loops` (
  `stream_id` int(11) NOT NULL,
  `source_hash` char(32) NOT NULL,
  `kind` varchar(8) NOT NULL,
  `host` varchar(190) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `line_id` int(11) NOT NULL,
  `line_name` varchar(64) NOT NULL DEFAULT '',
  `checked_at` int(11) NOT NULL,
  PRIMARY KEY (`stream_id`, `source_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
