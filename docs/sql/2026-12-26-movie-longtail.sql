CREATE TABLE IF NOT EXISTS `mac_vod_longtail` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vod_id INT UNSIGNED NOT NULL,
    keyword VARCHAR(96) COLLATE utf8mb4_bin NOT NULL,
    slug CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    intent ENUM('watch','info','combo') NOT NULL,
    source ENUM('template','suggest','manual') NOT NULL,
    score INT UNSIGNED NOT NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    batch_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY vod_keyword (vod_id,keyword),
    UNIQUE KEY keyword_slug (slug),
    KEY detail_order (vod_id,status,score,id),
    KEY home_order (status,score,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
