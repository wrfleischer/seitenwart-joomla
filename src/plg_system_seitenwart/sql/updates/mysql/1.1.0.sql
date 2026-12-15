ALTER TABLE `#__seitenwart_files` ADD COLUMN `target` varchar(20) NOT NULL DEFAULT 'drive' AFTER `status`;
UPDATE `#__seitenwart_files` SET `source_key` = CONCAT('drive:', `source_key`) WHERE `source_key` NOT LIKE 'drive:%' AND `source_key` NOT LIKE 'webdav%';
