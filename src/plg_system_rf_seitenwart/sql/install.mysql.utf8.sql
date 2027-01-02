CREATE TABLE IF NOT EXISTS `#__rf_seitenwart_state` (
  `name` varchar(100) NOT NULL,
  `value` mediumtext NOT NULL,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__rf_seitenwart_files` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `source_key` varchar(255) NOT NULL,
  `backup_ref` varchar(100) NOT NULL DEFAULT '',
  `backup_time` varchar(32) NOT NULL DEFAULT '',
  `local_path` varchar(1024) NOT NULL DEFAULT '',
  `remote_name` varchar(255) NOT NULL DEFAULT '',
  `part` int NOT NULL DEFAULT 1,
  `parts` int NOT NULL DEFAULT 1,
  `size` bigint NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'neu',
  `target` varchar(20) NOT NULL DEFAULT 'drive',
  `job` text,
  `upload_path` varchar(1024) DEFAULT NULL,
  `upload_size` bigint NOT NULL DEFAULT 0,
  `upload_session` text,
  `upload_offset` bigint NOT NULL DEFAULT 0,
  `drive_file_id` varchar(128) NOT NULL DEFAULT '',
  `attempts` int NOT NULL DEFAULT 0,
  `error` text,
  `uploaded` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_source_key` (`source_key`(191)),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__rf_seitenwart_scan` (
  `path_hash` char(40) NOT NULL,
  `path` varchar(1024) NOT NULL,
  `size` bigint NOT NULL DEFAULT 0,
  `mtime` int NOT NULL DEFAULT 0,
  `hash` char(64) NOT NULL DEFAULT '',
  `run` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`path_hash`),
  KEY `idx_run` (`run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
