-- 1.2.0
CREATE TABLE IF NOT EXISTS `#__seitenwart_scan` (
  `path_hash` char(40) NOT NULL,
  `path` varchar(1024) NOT NULL,
  `size` bigint NOT NULL DEFAULT 0,
  `mtime` int NOT NULL DEFAULT 0,
  `hash` char(64) NOT NULL DEFAULT '',
  `run` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`path_hash`),
  KEY `idx_run` (`run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
