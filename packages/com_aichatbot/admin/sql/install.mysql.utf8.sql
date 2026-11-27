CREATE TABLE IF NOT EXISTS `#__aichatbot_kb` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `type` VARCHAR(20) NOT NULL DEFAULT 'text',
  `source` VARCHAR(2048) NOT NULL DEFAULT '',
  `crawl_depth` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `crawl_page_limit` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
  `content` LONGTEXT NULL,
  `status` TINYINT NOT NULL DEFAULT 1,
  `checked_out` INT UNSIGNED NOT NULL DEFAULT 0,
  `checked_out_time` DATETIME NULL,
  `chunk_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_indexed` DATETIME NULL,
  `index_status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `error` TEXT NULL,
  `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL,
  `modified` DATETIME NULL,
  `language` CHAR(7) NOT NULL DEFAULT '*',
  `ordering` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `#__aichatbot_chunks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kb_id` INT UNSIGNED NOT NULL,
  `chunk_index` INT UNSIGNED NOT NULL DEFAULT 0,
  `chunk_text` MEDIUMTEXT NULL,
  `embedding` LONGTEXT NULL,
  `vector_id` VARCHAR(128) NULL,
  `token_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kb` (`kb_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `#__aichatbot_crawl_queue` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kb_id` INT UNSIGNED NOT NULL,
  `url` VARCHAR(2048) NOT NULL,
  `depth` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `created` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kb` (`kb_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `#__aichatbot_chats` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` VARCHAR(64) NOT NULL,
  `role` VARCHAR(10) NOT NULL,
  `message` MEDIUMTEXT NULL,
  `ip` VARCHAR(64) NULL,
  `created` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_conv` (`conversation_id`),
  KEY `idx_created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `#__aichatbot_rate_limit` (
  `token` VARCHAR(64) NOT NULL,
  `window_start` DATETIME NOT NULL,
  `hits` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
