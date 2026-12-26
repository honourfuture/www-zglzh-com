-- MySQL 5.7 / PHP 7.4，发布前按已验证的数据库前缀替换 mac_。不修改 mac_vod。
CREATE TABLE IF NOT EXISTS mac_vod_tag_page (
  tag_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tag_name VARCHAR(48) NOT NULL,
  category_id TINYINT UNSIGNED NOT NULL COMMENT '0 跨类，1 电影，2 电视剧，3 综艺，4 动漫',
  aliases JSON NOT NULL,
  match_rules JSON NOT NULL,
  seo_title VARCHAR(55) NOT NULL,
  seo_keywords JSON NOT NULL,
  seo_description VARCHAR(130) NOT NULL,
  intro VARCHAR(250) NOT NULL,
  faq JSON NOT NULL,
  priority TINYINT UNSIGNED NOT NULL DEFAULT 50,
  status TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 待审，1 上线，2 合并，3 下线',
  redirect_tag_id INT UNSIGNED NULL COMMENT '确有等价目标才设置，只指向上线主标签',
  active_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
  valid_count INT UNSIGNED NOT NULL DEFAULT 0,
  review_reason VARCHAR(255) NOT NULL DEFAULT '',
  batch_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
  content_hash CHAR(64) CHARACTER SET ascii NOT NULL COMMENT '规范文案、规则和有序映射的快照摘要',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  checked_at DATETIME NOT NULL,
  PRIMARY KEY (tag_id),
  UNIQUE KEY uk_slug (slug),
  KEY channel_list (status,category_id,priority,tag_id),
  KEY home_list (status,priority,tag_id),
  KEY redirect_check (redirect_tag_id,status),
  KEY batch_pages (batch_id,tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mac_vod_tag_map (
  tag_id INT UNSIGNED NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  vod_id INT UNSIGNED NOT NULL,
  root_id TINYINT UNSIGNED NOT NULL,
  type_id INT UNSIGNED NOT NULL,
  hot_rank INT UNSIGNED NOT NULL,
  score_rank INT UNSIGNED NOT NULL,
  new_rank INT UNSIGNED NOT NULL,
  PRIMARY KEY (tag_id,version,vod_id),
  UNIQUE KEY by_heat (tag_id,version,hot_rank),
  UNIQUE KEY by_score (tag_id,version,score_rank),
  UNIQUE KEY by_time (tag_id,version,new_rank),
  KEY by_video (vod_id,tag_id,version),
  KEY by_type (type_id,tag_id,version),
  KEY by_root (root_id,tag_id,version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 搜索词精确查找及同义词唯一归属。仅保存上线主词和有效别名，历史归属由审计快照恢复。
CREATE TABLE IF NOT EXISTS mac_vod_tag_alias (
  word_key VARCHAR(96) COLLATE utf8mb4_bin NOT NULL,
  tag_id INT UNSIGNED NOT NULL,
  label VARCHAR(48) NOT NULL,
  is_primary TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (word_key),
  KEY owner_words (tag_id,is_primary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
