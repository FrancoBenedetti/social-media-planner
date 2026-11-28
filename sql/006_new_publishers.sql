-- Phase 4: Low-friction publishers (Bluesky, Mastodon, Discord, Telegram)

ALTER TABLE channel_connections
    MODIFY COLUMN platform ENUM(
        'instagram', 'facebook', 'tiktok', 'linkedin',
        'youtube', 'x', 'pinterest', 'threads',
        'bluesky', 'mastodon', 'discord', 'telegram'
    ) NOT NULL;
