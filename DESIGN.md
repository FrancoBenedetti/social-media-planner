# Social Media Planner — Product & System Design Document

**Reference Platforms:** [Metricool](https://metricool.com) & [Adobe Express Content Scheduler](https://www.adobe.com/express/feature/content-scheduler/social-media)  
**Target Workspace:** `/home/franco/Projects/social-media-planner`  
**Date:** 2026-11-28  

---

## 1. Executive Summary & Product Vision

This design document defines the architecture and feature specification for a unified **Social Media Planner** that synthesizes the strongest capabilities of **Metricool** and **Adobe Express Content Scheduler**:

* **From Adobe Express Content Scheduler (Creation-First & Visual Planning):** Seamless design-to-publish workflow, multi-page-to-carousel conversion, unscheduled/draft staging, per-platform live post previews, Instagram Grid Preview, and mobile/desktop parity.
* **From Metricool (Analytics, Automation & Agency Operations):** Best-time-to-post recommendations, recurring autolists, unified community inbox, keyword-triggered DM/comment flows, client approval workflows (including no-login review links), competitor benchmarking, Smartlinks (link-in-bio), unified ad tracking, and white-label reporting.

The goal is to provide creators, SMBs, and agencies with a single workspace to **design, stage, preview, approve, publish, engage, and measure** across all major social networks.

---

## 2. Feature Synthesis Matrix

| Capability Area | Metricool | Adobe Express Content Scheduler | Unified Design Scope |
| :--- | :---: | :---: | :--- |
| **Multi-Channel Auto-Publishing** (IG, FB, TikTok, LI, YT, X, Pinterest, Threads) | Yes | Yes | **Core MVP** — OAuth connections + auto-publish + fallback reminders |
| **Drag-and-Drop Calendar** (Week / Month views) | Yes | Yes | **Core MVP** — Interactive calendar with timezone & multi-brand support |
| **Drafts & Unscheduled Staging Tray** | Partial | Yes | **Core MVP** — Dedicated "Unscheduled / Drafts" sidebar alongside calendar |
| **Per-Platform Live Previews** | Yes | Yes | **Core MVP** — Accurate mobile/desktop previews per network & format |
| **Instagram Grid Preview** | Yes | Yes | **Core MVP** — Visual 3-column feed simulator reflecting scheduled order |
| **Design-to-Publish & Carousel Builder** | Canva integration | Native Express editor + multi-page carousel | **V1** — Built-in lightweight editor/cropper + external design import (Canva/Express-style) |
| **AI Caption & Hashtag Assistant** | Yes | Yes | **Core MVP** — Tone-aware caption generation, hashtag suggestions, alt-text |
| **First Comment Scheduling** | Yes | Yes | **Core MVP** — Auto-post first comment (IG, LI) for hashtags/CTAs |
| **Best Time to Post** | Yes | — | **V1** — Audience activity heatmap & optimal slot recommendations |
| **Autolists / Evergreen Queues** | Yes | — | **V1** — Automated recurring publishing queues |
| **Approval Workflows & No-Login Client Links** | Yes | Shared calendars | **V1** — Role-based "Pending Review" state + tokenized external review links |
| **Unified Community Inbox** | Yes | — | **V2** — Centralized DMs, comments, and mentions with team assignment |
| **Keyword Automation Flows** | Yes | — | **V2** — Triggered DM/comment replies based on post keyword comments |
| **Analytics, Competitors & White-Label Reports** | Yes | — | **V1/V2** — Cross-channel metrics, competitor tracking, PDF/PPTX & BI export |
| **Smartlinks (Link-in-Bio) & Unified Ads** | Yes | — | **V2** — Trackable bio landing pages + Meta/Google/TikTok Ads overview |

---

## 3. Core Functional Modules

### 3.1 Multi-Platform Channel & Workspace Management
* **Workspaces / Brands:** Isolate social connections, media libraries, calendars, team members, and analytics by brand or client workspace.
* **Supported Networks & Formats:**
  * **Instagram:** Feed posts, Carousels, Reels, Stories (auto-publish via Graph API).
  * **Facebook:** Page posts, Carousels, Reels, Stories.
  * **TikTok:** Video posts with custom cover/thumbnail selection.
  * **LinkedIn:** Personal profiles & Company Pages (text, image, carousel/PDF, video).
  * **YouTube:** Shorts & standard videos (title, description, tags, thumbnail).
  * **X (Twitter):** Text, images, video, threads.
  * **Pinterest:** Pins & Idea Pins to specific boards.
  * **Threads:** Text, image, carousel, and video posts.
* **Account Health & Token Lifecycle:** Background token refresh, expiry alerts, and graceful reconnect prompts without losing scheduled queue items.

### 3.2 Content Studio & Media Pipeline
* **Design-to-Publish Integration:**
  * Import assets directly from local upload, cloud drives, or third-party design tools (e.g., Canva/Adobe Express APIs).
  * **Multi-Page Carousel Conversion:** Automatically split multi-page documents/designs into ordered carousel slides with drag-to-reorder and per-slide alt-text.
* **Media Validation & Transcoding:**
  * Pre-flight validation against each target network's aspect ratio, duration, bitrate, and file-size limits before scheduling.
  * Server-side transcoding queue for video formats (Reels, Shorts, TikTok) and custom cover frame extraction.
* **AI Writing Assistant:**
  * Generate or rewrite captions tailored to platform constraints (e.g., X character limit, LinkedIn professional tone, TikTok hooks).
  * Suggest relevant hashtags and accessibility alt-text.

### 3.3 Visual Planner, Calendar & Scheduling Engine
* **Calendar Views:** Weekly and monthly views with color-coded status badges (`Draft`, `Pending Approval`, `Approved`, `Scheduled`, `Published`, `Failed`), platform icons, and campaign tags.
* **Unscheduled & Drafts Tray:** A persistent side panel for ideas and in-progress posts that can be dragged directly onto calendar slots.
* **Previews:**
  * **Platform Previewer:** Real-time rendering of how the post will appear on each selected network (truncation fold, aspect ratio crop, first comment).
  * **Instagram Grid Preview:** Live 3xN grid combining already-published IG posts with scheduled IG posts in chronological order, allowing drag-to-rearrange to maintain visual aesthetic.
* **Scheduling Modes:**
  * **Exact Date/Time:** Pin to a specific timestamp in the workspace's target timezone.
  * **Best Time to Post:** Highlight high-engagement time slots via a 7x24 audience activity heatmap derived from historical follower activity.
  * **Autolists (Evergreen Queues):** Group posts into thematic lists that publish automatically on a recurring cadence.
* **Post Enhancements:** First comment scheduling (IG/LI), user/account tagging, location tagging, and UTM parameter auto-builder.

### 3.4 Collaboration & Approval Workflows
* **Role-Based Access Control (RBAC):**
  * `Owner / Admin`: Full workspace, billing, and channel management.
  * `Editor / Manager`: Create, edit, approve, and schedule posts.
  * `Creator`: Create drafts and submit posts as `Pending Approval` (cannot publish directly).
  * `Viewer / Client`: Read-only calendar access + approve/reject permissions.
* **No-Login Client Approval Links:**
  * Generate a secure, time-bound, tokenized URL (or email digest) for external stakeholders to preview scheduled posts, approve, or reject with revision notes without creating an account.

### 3.5 Unified Community Inbox & Automation Flows
* **Unified Inbox:** Aggregate direct messages, post comments, and mentions across connected channels into a filterable queue (`Unread`, `Assigned to Me`, `Resolved`).
* **Team Collaboration:** Internal notes on threads, collision detection (preventing two agents from replying simultaneously), and saved reply templates.
* **Keyword Automation Flows:** Rule builder (`IF comment on Post X contains keyword "GUIDE" THEN send DM with link + reply to comment`) with rate-limit compliance.

### 3.6 Analytics, Competitor Benchmarking & Reporting
* **Cross-Channel Overview:** Follower growth, reach, impressions, engagement rate, clicks, and top-performing posts unified into normalized metrics.
* **Competitor Tracking:** Track public competitor handles per network to benchmark posting frequency, engagement rate, and top content formats.
* **Smartlinks (Link-in-Bio) & Web Traffic:** Built-in mobile landing page builder with UTM/click tracking alongside optional website analytics integration.
* **Unified Paid Ads Dashboard:** Read-only (and optional campaign-level) sync for Meta Ads, Google Ads, and TikTok Ads to correlate organic and paid ROI.
* **Automated Reporting:**
  * One-click branded PDF and PowerPoint (PPTX) exports with custom logos and date ranges.
  * Scheduled recurring email reports to clients.
  * External BI connector (e.g., Looker Studio / REST data export).

---

## 4. High-Level System Architecture

```mermaid
flowchart LR
    WebUI["Web & Mobile Client (Calendar, Grid, Studio)"] --> APIGW["API Gateway & Auth (RBAC / OAuth)"]
    APIGW --> CoreAPI["Core Planner Service"]
    APIGW --> AnalyticsSvc["Analytics & Reporting Service"]
    APIGW --> InboxSvc["Unified Inbox & Flows Service"]

    CoreAPI --> DB[("Primary PostgreSQL")]
    CoreAPI --> MediaQueue["Media Transcode Queue"]
    CoreAPI --> SchedQueue["Delayed Job Scheduler (Redis / BullMQ)"]

    MediaQueue --> ObjectStore[("Object Storage (S3 / GCS)")]
    SchedQueue --> Publisher["Platform Publisher Workers"]
    Publisher --> SocialAPIs["External Social APIs (Meta, TikTok, LI, YT, X, Pinterest)"]

    SocialAPIs --> Webhooks["Webhook Ingestion"]
    Webhooks --> InboxSvc
    Webhooks --> AnalyticsSvc
    AnalyticsSvc --> AnalyticsDB[("Time-Series / OLAP Store")]
```

---

## 5. Core Data Model

```mermaid
erDiagram
    WORKSPACE ||--o{ CHANNEL_CONNECTION : owns
    WORKSPACE ||--o{ WORKSPACE_MEMBER : has
    WORKSPACE ||--o{ POST : contains
    WORKSPACE ||--o{ AUTOLIST : configures
    POST ||--o{ POST_TARGET : publishes_to
    POST ||--o{ MEDIA_ASSET : attaches
    POST ||--o{ APPROVAL_EVENT : tracks
    CHANNEL_CONNECTION ||--o{ POST_TARGET : receives
    CHANNEL_CONNECTION ||--o{ INBOX_THREAD : syncs

    WORKSPACE {
        uuid id PK
        string name
        string timezone
        jsonb branding_settings
    }
    CHANNEL_CONNECTION {
        uuid id PK
        uuid workspace_id FK
        string platform
        string external_account_id
        string encrypted_access_token
        timestamp token_expires_at
        string status
    }
    POST {
        uuid id PK
        uuid workspace_id FK
        uuid author_id FK
        string status
        string base_caption
        timestamp scheduled_at
        boolean is_evergreen
    }
    POST_TARGET {
        uuid id PK
        uuid post_id FK
        uuid channel_id FK
        string format_type
        string custom_caption
        string first_comment
        string external_post_id
        string publish_status
        string error_message
    }
    MEDIA_ASSET {
        uuid id PK
        uuid workspace_id FK
        string storage_url
        string media_type
        int width
        int height
        float duration_sec
        string alt_text
    }
    APPROVAL_EVENT {
        uuid id PK
        uuid post_id FK
        string reviewer_email
        string decision
        string comment
        timestamp created_at
    }
```

---

## 6. Key Workflow: Schedule, Approve & Publish

```mermaid
sequenceDiagram
    participant C as Creator
    participant UI as Planner UI
    participant API as Core API
    participant R as External Reviewer
    participant Q as Job Scheduler
    participant S as Social Network API

    C->>UI: Upload media, compose caption & first comment
    UI->>API: Save Post (status = pending_approval)
    API->>R: Email secure no-login review link
    R->>API: Click Approve (tokenized request)
    API->>API: Update status = scheduled
    API->>Q: Enqueue publish job at scheduled_at
    Note over Q,S: At scheduled_at
    Q->>S: Upload media container & publish post
    S-->>Q: Return external_post_id
    Q->>S: Post scheduled first_comment (if configured)
    Q->>API: Mark post_target = published
```

---

## 7. Non-Functional Requirements & Technical Guardrails

1. **Publishing Reliability & Idempotency:**
   * Every `POST_TARGET` publish job must carry an idempotency key (`post_target_id + scheduled_at`) to prevent duplicate posts on worker retries.
   * Exponential backoff with dead-letter alerting for transient 5xx/rate-limit errors from social APIs; immediate user notification on permanent 4xx errors (e.g., revoked OAuth token, policy rejection).
2. **Timezone & DST Accuracy:**
   * Store all timestamps in UTC in the database; evaluate recurring Autolists and Best-Time-to-Post slots against the workspace's IANA timezone (`America/New_York`, `Europe/Madrid`, etc.) to handle Daylight Saving Time transitions cleanly.
3. **Security & Compliance:**
   * Encrypt OAuth access/refresh tokens at rest using envelope encryption (KMS).
   * Scope external approval links with signed, revocable JWTs/tokens bound to specific `post_id` or `campaign_id` resources.
4. **Media Storage & Lifecycle:**
   * Pre-signed direct uploads to object storage; automatic cleanup of orphaned draft media after configurable retention periods.

---

## 8. Phased Delivery Roadmap

| Phase | Scope | Key Deliverables |
| :--- | :--- | :--- |
| **Phase 1: MVP (Core Planner & Publisher)** | Visual planning & reliable auto-publishing | Workspace & OAuth connections (IG, FB, LI, TikTok, X); Drag-and-drop calendar; Drafts/Unscheduled tray; Per-platform previews & IG Grid Preview; Multi-image carousels & video upload; AI caption assistant; First comment scheduling. |
| **Phase 2: V1 (Growth, Teams & Analytics)** | Agency workflows & optimization | Best-Time-to-Post heatmap; Autolists (evergreen queues); RBAC + no-login client approval links; Cross-channel analytics dashboard; Branded PDF/PPTX reports; External design tool import (Canva/Express-style). |
| **Phase 3: V2 (Engagement & Ecosystem)** | Full-funnel social operations | Unified Community Inbox; Keyword DM/comment automation flows; Competitor benchmarking; Smartlinks (link-in-bio); Unified Paid Ads dashboard; Looker Studio / BI export connector. |

---

## 9. Implementation Stack & Xneelo Volume Plan Architecture

To maximize maintainability, zero-dependency longevity, and low-cost deployment on **Xneelo.co.za Volume Plan** shared hosting (with local MariaDB development and GitHub version control), the implementation uses:

* **Backend:** Vanilla PHP 8.3+ (strict types, `spl_autoload_register` PSR-4-style autoloading, PDO prepared statements, zero external framework dependencies).
* **Database:** MariaDB 10.11+ (`InnoDB`, `utf8mb4_unicode_ci`).
* **Frontend:** Vanilla HTML5, CSS3 (Grid/Flexbox, native `<dialog>`), and ES6+ JavaScript Modules (`Temporal` API with conditional polyfill for DST-safe scheduling).

### 9.1 Shared Hosting Cron & Worker Strategy
Xneelo Volume Plan hosting does not provide persistent background daemons (Redis/Supervisor) and may limit cron frequency. To guarantee reliable publishing without double-posts:
1. **Database-Backed Atomic Claiming:** Due `post_targets` rows are claimed atomically via `UPDATE ... WHERE publish_status = 'queued' AND scheduled_at <= UTC_TIMESTAMP() AND (locked_at IS NULL OR locked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))`.
2. **Dual Cron Trigger:**
   * **CLI Cron (`cli/run_scheduler.php`):** Scheduled via Xneelo konsoleH cron jobs.
   * **HTTP Cron Webhook (`public/cron.php?token=...`):** Protected by a secret `CRON_SECRET` in `.env` (using `hash_equals`), allowing an external 1-to-5-minute pinger (e.g., cron-job.org) if local shared-hosting cron intervals are too coarse.
3. **Migration Path:** If media transcoding (`ffmpeg`) or high-frequency inbox webhooks outgrow shared hosting, the same `src/` and `sql/` codebase can move directly to an inexpensive VPS without rewriting any application logic.
