# Implementation & Testing Plan

This plan sequences the remaining **Adobe Express Content Scheduler** (and core **Metricool**) features so each stage ends with a concrete, testable milestone before moving to the next.

---

## Stage 0: Automated Test Harness (Baseline Verification)
**Goal:** Establish a zero-dependency PHP integration test suite (`tests/run.php`) and browser checklist for the already-built auth, calendar, and scheduler core.
* **Deliverables:**
  * `tests/run.php` testing `UserRepository`, `PostRepository`, `SchedulerService` (atomic claiming & publishing), and HTTP auth/CSRF/cron guards against MariaDB.
* **Exit Gate (Tests Required):**
  * `php tests/run.php` passes 100%.
  * Manual browser walkthrough of `login.php` (initial admin setup + sign-in), `users.php` (create/disable/role change/password reset), `<dialog>` composer, drag-and-drop rescheduling, and `timezone.js` (`Temporal` / polyfill).

---

## Stage 1: Media Upload, Carousels & Visual Previews
**Goal:** Replace static media placeholders with real image uploads, multi-image carousel ordering, and visual thumbnails in the Calendar and IG Grid Preview.
* **Deliverables:**
  * `src/MediaRepository.php` + `POST api.php?action=media.upload` (validates MIME via `finfo`, image dimensions via `getimagesize`, enforces max size, stores under `public/uploads/YYYY/MM/`).
  * Multi-image upload & drag-to-reorder carousel slide UI in `public/index.php` and `public/assets/js/app.js`.
  * Real image thumbnails rendered inside Calendar cards, Composer Live Preview, and the 3-column IG Grid Preview.
* **Exit Gate (Tests Required):**
  * Automated tests rejecting disallowed MIME types (e.g., `.php`, `.exe`, spoofed extensions) and oversized files.
  * Integration test verifying `media_assets.sort_order` updates for carousels.
  * Browser test confirming uploaded images render in Composer Preview, Calendar, and IG Grid Preview.

---

## Stage 2: Monthly Calendar View, Platform Previews & Mobile UX
**Goal:** Complete the visual planning experience across Week/Month views, per-network mockups, and touch devices.
* **Deliverables:**
  * Week / Month toggle in `app.js` with `Temporal.PlainDate` month grid calculation.
  * Platform-specific preview tabs inside `<dialog>` (Instagram, LinkedIn, X character counter, TikTok crop guide).
  * Touch-friendly reschedule action (edit modal / date-time picker) alongside HTML5 drag-and-drop.
* **Exit Gate (Tests Required):**
  * Browser test switching Week ↔ Month views across month/year boundaries and DST transitions.
  * Mobile viewport (`375px`) test verifying composer `<dialog>` scroll containment and touch rescheduling.

---

## Stage 3: Approval Workflows & No-Login Client Review Links
**Goal:** Enable team/agency sign-off workflows using the existing `approval_events` table and user roles.
* **Deliverables:**
  * `src/ApprovalRepository.php` + API actions (`posts.submit_approval`, `posts.approve`, `posts.reject`).
  * Enforce `creator` role submitting to `pending_approval` while `editor`/`admin` can approve/schedule.
  * `public/review.php?token=...` — secure, tokenized no-login page for external clients to approve or reject with revision notes.
* **Exit Gate (Tests Required):**
  * Automated tests verifying `creator` cannot bypass `pending_approval`, valid `approval_token` transitions `post_targets` to `queued` on approval, and rejection blocks publishing + logs `approval_events`.

---

## Stage 4: Social Network OAuth & Live Auto-Publishing
**Goal:** Replace the stubbed `SchedulerService::publishToPlatform()` with real OAuth 2.0 connections and REST publishers.
* **Deliverables:**
  * `src/Crypto.php` (AES-256-GCM encryption/decryption for `encrypted_access_token` using `APP_KEY`).
  * `public/channels.php` — UI to connect/disconnect and check token expiry for Instagram/Facebook (Meta Graph), LinkedIn, TikTok, X, Pinterest, and YouTube.
  * `src/Publishers/` interface + per-platform adapters (including `first_comment` posting and exponential backoff on transient HTTP 429/5xx).
* **Exit Gate (Tests Required):**
  * Unit tests for `Crypto` round-trip encryption and tampered-ciphertext rejection.
  * Mocked HTTP adapter tests verifying request payloads, `first_comment` dispatch, and retry/failure state transitions.
  * Live sandbox publish test against a test Instagram/LinkedIn account via `php cli/run_scheduler.php` and `public/cron.php?token=...`.

---

## Stage 5: Video/Reels, Account Tagging & AI Caption Assistant
**Goal:** Complete format parity with Adobe Express Content Scheduler and Metricool's AI assistant.
* **Deliverables:**
  * Video upload validation (MP4/MOV size & extension checks) + custom thumbnail/cover image upload for Reels/Shorts/TikTok.
  * Account/user tagging fields per `post_target`.
  * `POST api.php?action=ai.suggest` — optional caption/hashtag generator calling an LLM REST API when `AI_API_KEY` is configured in `.env`.
* **Exit Gate (Tests Required):**
  * Automated tests for video validation, `ai.suggest` graceful error when `AI_API_KEY` is unconfigured, and end-to-end Reel + custom cover scheduling test.
