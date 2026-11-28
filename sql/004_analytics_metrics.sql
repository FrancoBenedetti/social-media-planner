-- Daily account-level metrics snapshot per connected channel
CREATE TABLE IF NOT EXISTS channel_daily_metrics (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    channel_id BIGINT UNSIGNED NOT NULL,
    metric_date DATE NOT NULL,
    followers_count INT UNSIGNED NOT NULL DEFAULT 0,
    impressions INT UNSIGNED NOT NULL DEFAULT 0,
    reach INT UNSIGNED NOT NULL DEFAULT 0,
    profile_views INT UNSIGNED NOT NULL DEFAULT 0,
    synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cdm_channel FOREIGN KEY (channel_id) REFERENCES channel_connections(id) ON DELETE CASCADE,
    UNIQUE KEY uq_channel_date (channel_id, metric_date),
    INDEX idx_cdm_date (metric_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Post-level metrics per published post_target
CREATE TABLE IF NOT EXISTS post_metrics (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_target_id BIGINT UNSIGNED NOT NULL,
    impressions INT UNSIGNED NOT NULL DEFAULT 0,
    reach INT UNSIGNED NOT NULL DEFAULT 0,
    likes INT UNSIGNED NOT NULL DEFAULT 0,
    comments INT UNSIGNED NOT NULL DEFAULT 0,
    shares INT UNSIGNED NOT NULL DEFAULT 0,
    saves INT UNSIGNED NOT NULL DEFAULT 0,
    video_views INT UNSIGNED NOT NULL DEFAULT 0,
    synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_pm_target FOREIGN KEY (post_target_id) REFERENCES post_targets(id) ON DELETE CASCADE,
    UNIQUE KEY uq_pm_target (post_target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
