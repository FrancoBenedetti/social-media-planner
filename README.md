# Social Media Planner (Vanilla PHP + Vanilla JS + MariaDB)

A lightweight, zero-framework social media planning, scheduling, and preview application built with **PHP 8.3+**, **Vanilla ES6+ JavaScript**, and **MariaDB 10.11+**. Designed for maintainability, local MariaDB development, and initial deployment on **Xneelo.co.za Volume Plan** shared hosting.

See [DESIGN.md](DESIGN.md) for the full product specification, database schema, and architecture.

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

4. **Start the local PHP dev server:**
   ```bash
   php -S 127.0.0.1:8000 -t public
   ```
   Open `http://127.0.0.1:8000` in your browser.

---

## Deploying to Xneelo.co.za Volume Plan

1. Upload the repository so `public/` maps to your web root (`public_html/`), keeping `src/`, `config/`, `sql/`, and `.env` outside the web root (or symlink `public_html` -> `public`).
2. Create the MariaDB database in **konsoleH**, import `sql/001_initial_schema.sql` (or run `php cli/migrate.php` over SSH), and configure `.env`.
3. **Configure the Scheduler Cron:**
   * **Option 1 (konsoleH Cron):** Run `php /usr/home/<user>/cli/run_scheduler.php` at your plan's minimum interval.
   * **Option 2 (HTTP Cron Fallback):** If Xneelo's cron interval is too coarse, point an external cron pinger (e.g., cron-job.org) at:
     `https://yourdomain.co.za/cron.php?token=<CRON_SECRET>`
     MariaDB row locking (`locked_at` / `locked_by`) prevents duplicate publishing if runs overlap.
