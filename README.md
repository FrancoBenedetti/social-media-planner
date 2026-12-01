# Social Media Planner (Vanilla PHP + Vanilla JS + MariaDB)

A lightweight, zero-framework social media planning, scheduling, and preview application built with **PHP 8.3+**, **Vanilla ES6+ JavaScript**, and **MariaDB 10.11+**. Designed for maintainability, local MariaDB development, and initial deployment on **Xneelo.co.za Volume Plan** shared hosting.

See [DESIGN.md](DESIGN.md) for the full product specification, database schema, and architecture, or browse the [User Manual Wiki](https://home.qwiki.wiki/planner/).

---

## Implemented Features

* **Planning & Calendar:** Week/Month drag-and-drop calendar, IG Grid Preview, Quick Ideas (`unscheduled`), color-coded calendar labels, and reusable CTA/hashtag **Signatures**.
* **Queue Slots:** Define recurring weekly posting slots per channel (`channels.php`) and schedule into the next open slot via **Next Slot** in the composer.
* **Publishing:** Native publishers for **Instagram & Facebook** (Meta Graph API v21.0), **LinkedIn** (Posts REST API), **Bluesky** (AT Protocol), **Mastodon**, **Discord Webhooks**, and **Telegram Bots**, with encrypted OAuth tokens (`AES-256-GCM`).
* **Approvals:** Role-based workflow (`admin`, `creator`, `viewer`) plus tokenized, no-login client review links (`review.php`).
* **Analytics:** Metricool-style **Analytics** view (`index.php`) with daily follower/impression/reach/interaction time-series charts, per-platform breakdown, post performance table, planner pipeline health, CSV export, and automatic/on-demand sync (`MetricsSyncService`) for Meta (IG/FB) and LinkedIn Organization Pages.
* **Automation & Integrations:** Workspace-scoped **Bearer API tokens** (`Authorization: Bearer <token>` for `api.php` without session/CSRF) and **HMAC-SHA256 outgoing webhooks** (`post.published`, `post.failed`, `post.approved`, `post.rejected`) managed in `channels.php`.

---

## Local Development Setup

1. **Create the MariaDB database & user:**
   ```sql
   CREATE DATABASE social_planner CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'planner_user'@'127.0.0.1' IDENTIFIED BY 'your_password';
   GRANT ALL PRIVILEGES ON social_planner.* TO 'planner_user'@'127.0.0.1';
   FLUSH PRIVILEGES;
   ```

2. **Configure environment:**
   ```bash
   cp .env.example .env
   # Edit .env with your MariaDB credentials and a random CRON_SECRET
   ```

3. **Run migrations:**
   ```bash
   php cli/migrate.php
   ```

4. **Run tests:**
   ```bash
   php tests/run.php
   ```

5. **Start the local PHP dev server:**
   ```bash
   php -S 127.0.0.1:8000 -t public
   ```
   Open `http://127.0.0.1:8000` in your browser.

---

## Automation API (Bearer Token)

Generate a workspace-scoped token in **Channels → Bearer API Tokens**, then call `public/api.php` directly:

```bash
curl -s -H "Authorization: Bearer smp_your_token" \
  "http://127.0.0.1:8000/api.php?action=analytics.summary&days=30"
```

```bash
curl -s -X POST -H "Authorization: Bearer smp_your_token" \
  -H "Content-Type: application/json" \
  -d '{"base_caption":"Hello from API","status":"draft"}' \
  "http://127.0.0.1:8000/api.php?action=posts.create"
```

---

## Deploying to Xneelo.co.za Volume Plan

1. Upload the repository so `public/` maps to your web root (`public_html/`), keeping `src/`, `config/`, `sql/`, and `.env` outside the web root (or symlink `public_html` -> `public`).
2. Create the MariaDB database in **konsoleH**, import `sql/001_initial_schema.sql` (or run `php cli/migrate.php` over SSH), and configure `.env`.
3. **Configure the Scheduler Cron:**
   * **Option 1 (konsoleH Cron):** Run `php /usr/home/<user>/cli/run_scheduler.php` at your plan's minimum interval.
   * **Option 2 (HTTP Cron Fallback):** If Xneelo's cron interval is too coarse, point an external cron pinger (e.g., cron-job.org) at:
     `https://yourdomain.co.za/cron.php?token=<CRON_SECRET>`
     MariaDB row locking (`locked_at` / `locked_by`) prevents duplicate publishing if runs overlap.
