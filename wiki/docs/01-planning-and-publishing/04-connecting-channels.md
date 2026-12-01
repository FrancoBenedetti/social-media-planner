# Connecting Social Channels

Before you can schedule and publish posts to a social network, connect the account in **Channels** (`channels.php`).

![Connected Channels Settings](../assets/images/channels-settings.png)

## Supported Platforms

Social Media Planner supports native publishing for 7 platforms, plus planning-only channel connections for organizing drafts and calendars on additional networks:

| Platform | Publishing Support | What to Enter in External ID / Token |
| :--- | :--- | :--- |
| **Instagram** | Native (Meta Graph API v21.0) | IG Business Account ID + Meta Page/User Access Token |
| **Facebook** | Native (Meta Graph API v21.0) | Facebook Page ID + Page Access Token |
| **LinkedIn** | Native (Posts REST API) | Author URN (e.g., `urn:li:organization:...`) + OAuth Token |
| **Bluesky** | Native (AT Protocol) | Handle / DID + App Password |
| **Mastodon** | Native (Mastodon API) | Instance URL / Account + Access Token |
| **Discord** | Native (Webhook) | Channel Webhook URL |
| **Telegram** | Native (Bot API) | Chat ID + Bot Token |
| **TikTok, YouTube, X, Pinterest, Threads** | Planning & Preview | Leave Access Token blank to use as a planning channel |

## How to Connect a Channel

Channels are scoped to the currently selected Brand/Workspace (your active brand selection persists between the Planner and **Channels**, and you can also switch brands from the top bar on `channels.php`).

1. Click **Channels** in the top navigation bar.
2. In the **Connect Social Channel** panel, select the **Platform**.
3. Enter a friendly **Account Name** (for example, `Acme Instagram`) and **Handle** (for example, `@acme`).
4. Enter the **External Account / Page ID / Author URN** if required by that platform.
5. Paste the **OAuth Access Token** (or leave blank for a planning/dev stub channel). All tokens are encrypted at rest using `AES-256-GCM`.
6. Click **Connect Channel**.

## Disconnecting a Channel

In the **Workspace Channels** table, click **Disconnect** next to any connected channel to disable publishing to that account without deleting historical post records.
