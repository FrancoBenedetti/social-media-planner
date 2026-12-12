-- OpenPost-inspired features: partial post status and reusable workspace labels

ALTER TABLE posts
    MODIFY COLUMN status ENUM(
        'draft', 'unscheduled', 'pending_approval', 'approved',
        'scheduled', 'partial', 'published', 'failed'
    ) NOT NULL DEFAULT 'draft';

CREATE TABLE IF NOT EXISTS labels (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(40) NOT NULL,
    color VARCHAR(16) NOT NULL DEFAULT '#6366f1',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_label_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    UNIQUE KEY uq_workspace_label (workspace_id, name),
    INDEX idx_label_workspace (workspace_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE posts
    ADD COLUMN IF NOT EXISTS label_id BIGINT UNSIGNED DEFAULT NULL AFTER label_color;
