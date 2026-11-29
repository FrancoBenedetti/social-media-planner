# Publishing, Media & Sync Troubleshooting

Use this guide when a scheduled post does not publish on time, a media upload fails, or analytics metrics look out of date.

## Scheduled Post Did Not Publish

1. **Check the post's approval status:** Posts in `pending_approval` or `rejected` will not publish until approved by an Editor, Admin, or Client.
2. **Verify the channel connection:** Open **Channels** and confirm the target channel's status is `connected` (not `disconnected`) and has a valid Access Token (channels without tokens act as planning-only stubs).
3. **Verify the workspace timezone:** Confirm the scheduled time matches your workspace timezone badge in the top bar.
4. **Check background scheduler execution:** Ask your administrator to verify that the server's scheduler cron (`cli/run_scheduler.php` or `cron.php`) is running at regular intervals.

## Media Upload Issues

- **Unsupported file type:** Ensure images are `JPEG`, `PNG`, `WebP`, or `GIF`, and videos are `MP4` or `MOV`.
- **Carousel ordering:** If slides appear in the wrong order, re-check the order in the media strip inside the **Compose Post** modal before saving.

## Analytics Metrics Not Updating

1. Open the **Analytics** view and click **Sync Metrics** to fetch the latest data from connected **Instagram**, **Facebook**, and **LinkedIn Organization** channels.
2. Confirm that the channel's OAuth Access Token has not expired. If a token expired, reconnect the channel in **Channels**.
3. Note that **Bluesky**, **Mastodon**, **Discord**, and **Telegram** currently support publishing without automated metric sync.

> [!NOTE]
> Administrators can check **Updates** in the top bar to see if any database migrations are pending or if a newer release is available.
