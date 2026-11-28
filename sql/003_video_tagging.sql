-- MariaDB 10.11+ Video Cover Thumbnails & Account Tagging

ALTER TABLE media_assets
    ADD COLUMN IF NOT EXISTS cover_image_path VARCHAR(255) DEFAULT NULL AFTER file_path;

ALTER TABLE post_targets
    ADD COLUMN IF NOT EXISTS tagged_accounts VARCHAR(500) DEFAULT NULL AFTER first_comment;
