CREATE TABLE IF NOT EXISTS `mac_vod_longtail_movie` (
    vod_id INT UNSIGNED NOT NULL PRIMARY KEY,
    fingerprint CHAR(32) CHARACTER SET ascii NOT NULL,
    policy CHAR(40) CHARACTER SET ascii NOT NULL,
    eligible TINYINT UNSIGNED NOT NULL,
    reason VARCHAR(24) CHARACTER SET ascii NOT NULL,
    covered SMALLINT UNSIGNED NOT NULL,
    active_count SMALLINT UNSIGNED NOT NULL,
    checked_at DATETIME NOT NULL,
    KEY coverage (eligible,covered)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
