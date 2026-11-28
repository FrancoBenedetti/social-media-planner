-- MariaDB 10.11+ Initial Schema for Social Media Planner
-- Uses InnoDB and utf8mb4_unicode_ci for full emoji & multilingual support.

CREATE TABLE IF NOT EXISTS workspaces (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Johannesburg',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS channel_connections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    platform ENUM('instagram','facebook','tiktok','linkedin','youtube','x','pinterest','threads') NOT NULL,
    account_name VARCHAR(120) NOT NULL,
    account_handle VARCHAR(120) DEFAULT NULL,
    external_account_id VARCHAR(128) DEFAULT NULL,
    encrypted_access_token TEXT DEFAULT NULL,
    token_expires_at DATETIME DEFAULT NULL,
    status ENUM('connected','expired','disconnected') NOT NULL DEFAULT 'connected',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_channel_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    INDEX idx_channel_workspace (workspace_id, platform)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS posts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) DEFAULT NULL,
    base_caption TEXT NOT NULL,
    hashtags VARCHAR(500) DEFAULT NULL,
    status ENUM('draft','unscheduled','pending_approval','approved','scheduled','published','failed') NOT NULL DEFAULT 'draft',
    scheduled_at DATETIME DEFAULT NULL COMMENT 'Always stored in UTC',
    is_evergreen TINYINT(1) NOT NULL DEFAULT 0,
    approval_token VARCHAR(64) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_post_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    INDEX idx_post_calendar (workspace_id, status, scheduled_at),
    UNIQUE INDEX idx_post_approval_token (approval_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS post_targets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id BIGINT UNSIGNED NOT NULL,
    channel_id BIGINT UNSIGNED NOT NULL,
    format_type ENUM('feed','carousel','reel','story','short','pin','thread') NOT NULL DEFAULT 'feed',
    custom_caption TEXT DEFAULT NULL,
    first_comment TEXT DEFAULT NULL,
    scheduled_at DATETIME DEFAULT NULL COMMENT 'UTC target publish time',
    publish_status ENUM('draft','queued','processing','published','failed') NOT NULL DEFAULT 'draft',
    external_post_id VARCHAR(128) DEFAULT NULL,
    error_message VARCHAR(500) DEFAULT NULL,
    retry_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_at DATETIME DEFAULT NULL,
    locked_by VARCHAR(64) DEFAULT NULL,
    published_at DATETIME DEFAULT NULL,
    CONSTRAINT fk_target_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_target_channel FOREIGN KEY (channel_id) REFERENCES channel_connections(id) ON DELETE CASCADE,
    INDEX idx_target_due (publish_status, scheduled_at, locked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS media_assets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    post_id BIGINT UNSIGNED DEFAULT NULL,
    file_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    media_type ENUM('image','video') NOT NULL,
    width INT UNSIGNED DEFAULT NULL,
    height INT UNSIGNED DEFAULT NULL,
    alt_text VARCHAR(255) DEFAULT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_media_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_media_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE SET NULL,
    INDEX idx_media_post (post_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS approval_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    post_id BIGINT UNSIGNED NOT NULL,
    reviewer_name VARCHAR(120) NOT NULL,
    decision ENUM('approved','rejected') NOT NULL,
    comment TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_approval_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed a default workspace & sample channels for local development if empty
INSERT INTO workspaces (name, timezone)
SELECT 'Default Brand', 'Africa/Johannesburg'
WHERE NOT EXISTS (SELECT 1 FROM workspaces LIMIT 1);

INSERT INTO channel_connections (workspace_id, platform, account_name, account_handle, status)
SELECT w.id, 'instagram', 'Brand Instagram', '@brand_ig', 'connected'
FROM workspaces w
WHERE NOT EXISTS (SELECT 1 FROM channel_connections LIMIT 1)
LIMIT 1;

INSERT INTO channel_connections (workspace_id, platform, account_name, account_handle, status)
SELECT w.id, 'linkedin', 'Brand LinkedIn', 'Brand Page', 'connected'
FROM workspaces w
WHERE (SELECT COUNT(*) FROM channel_connections) = 1
LIMIT 1;
