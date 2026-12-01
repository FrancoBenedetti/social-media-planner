# Social Media API Integration: Architecture Options & Recommendation

**Date:** 2026-11-30  
**Scope:** Evaluating technical, operational, and compliance options for integrating social media platform APIs (Facebook, Instagram, Threads, X, LinkedIn, TikTok, YouTube, etc.) into a **managed-service / agency campaign planner** serving multiple brands and brand owners.

---

## 1. Purpose & Scope

The goal of this report is to outline what is required to interact programmatically with social media platforms—specifically Meta (Facebook, Instagram, Threads) and comparable networks—and to compare architectural approaches for managing campaigns across **multiple independent client brands** as a service.

This document is intended to support a build-vs-buy and architectural decision before committing to a specific integration model.

---

## 2. Baseline Platform Prerequisites

Regardless of the architecture chosen, all major social platforms enforce foundational rules for API access:

* **Developer Account & App Registration:** Every platform requires a registered developer account and an application entry (e.g., a **Meta Developer Account** with a **Business**-type app in the Meta App Dashboard).
* **Account Type Restrictions (Meta):**
  * **Facebook:** APIs cannot publish to personal profiles; interactions are restricted to **Facebook Pages** and Business/Ad Accounts.
  * **Instagram:** Personal Instagram accounts are **unsupported** (the legacy Basic Display API has been retired). Accounts must be converted to **Instagram Professional** accounts (**Business** or **Creator**).
  * **Instagram Auth Pathways:**
    * *Instagram API with Instagram Login* (`graph.instagram.com`): Authenticates via Instagram credentials; does **not** require a linked Facebook Page.
    * *Instagram API with Facebook Login* (`graph.facebook.com`): Requires the Instagram Professional account to be linked to a Facebook Page (needed for certain cross-platform/ad workflows).
    * *Unified Login*: Meta's newer recommended setup for fresh builds.
* **OAuth 2.0 & Token Lifecycle:** Apps must use OAuth 2.0 to obtain short-lived tokens and exchange them for long-lived or System User tokens. Media publishing on Meta uses a 2-step container-and-publish flow.
* **App Review & Verification (Production):**
  * *Development / Standard Access* allows testing only on accounts owned by or explicitly added as testers/admins on the app.
  * *Production / Advanced Access* for external client accounts typically requires **App Review** (use-case justification, screencasts, live Privacy Policy & Data Deletion URLs) and **Business Verification** (legal business documents).
* **Other Platforms at a Glance:**
  * **X (Twitter):** Free tier is heavily capped (write-only, low monthly limit); meaningful volume or reading requires paid tiers (Basic/Pro).
  * **LinkedIn:** Requires an associated Company Page; basic sharing is straightforward, while analytics/comment management (*Community Management API*) requires strict partner/app review.
  * **TikTok:** Content Posting API restricts unapproved apps to private/sandbox posts until a formal audit is passed.
  * **YouTube:** Google Cloud Project + YouTube Data API v3; public uploads for external users require OAuth verification and a YouTube API compliance audit.
  * **Bluesky / Mastodon:** Open protocols (AT Protocol / ActivityPub) with no centralized app review.

---

## 3. Architectural Options

### Option 1: Single Multi-Tenant OAuth App (Standard SaaS / Tech Provider Model)

You maintain **one** verified developer app per platform under your organization's Business Portfolio. Clients onboard by clicking "Connect Account" in your planner and completing a standard OAuth consent flow.

* **Pros**
  * **One-time App Review:** Business Verification and App Review are completed once per platform.
  * **Low client friction:** Clients authorize access in ~30 seconds via OAuth without touching developer portals.
  * **High scalability:** Adding new brands or clients requires only storing a new tenant/token mapping in your database.
* **Cons**
  * **Longer time-to-launch:** Passing Meta App Review, TikTok Audit, LinkedIn review, and YouTube compliance audits takes weeks to months upfront.
  * **Shared rate limits:** All client traffic shares a single App ID quota pool.
* **Opportunities**
  * Creates a clean foundation to evolve into a **self-serve SaaS** product if you ever allow clients to log in, approve drafts, or schedule posts directly.
* **Risks**
  * **Single point of failure (blast radius):** If one client's content or ad account triggers a severe policy violation, the platform can suspend your App ID—disrupting *all* clients simultaneously. *(Mitigation: internal per-tenant rate limiting, automated content/policy guardrails, and clear client Terms of Service.)*

---

### Option 2: Agency Business Portfolio / Partner Access (Asset Delegation)

Instead of OAuth popups in your app, clients retain their own Business Portfolios (e.g., Meta Business Suite, Google Ads MCC) and grant **Partner Access** to your agency's Business Portfolio. Your team or internal **System User** tokens then operate on those delegated Pages, Instagram accounts, and Ad Accounts.

* **Pros**
  * **Clear asset & billing ownership:** Clients keep full legal ownership of their Pages, Ad Accounts, and payment methods, and can revoke partner access at any time.
  * **Stable server-to-server tokens:** Meta System User tokens do not expire every 60 days like standard user tokens.
  * **Centralized team governance:** Agency staff permissions are managed inside your own Business Portfolio.
* **Cons**
  * **Manual onboarding friction:** Requires guiding non-technical clients through Business Manager partner invitations (often delayed by messy legacy asset ownership).
  * **Does not bypass App Review for external APIs:** Accessing partner-owned assets via Graph API endpoints still requires Advanced Access / App Review for production use.
  * **Platform-specific:** Works well for Meta and Google, but does not translate cleanly to X, TikTok, or Bluesky.
* **Opportunities**
  * Ideal for **high-touch managed services** that combine organic publishing with paid ad campaign management and human account oversight.
* **Risks**
  * **Onboarding bottlenecks:** Campaign launches can stall for days/weeks while waiting for a client to locate Business Manager admin rights.

---

### Option 3: App-Per-Client (Client-Owned Developer Apps)

Each client creates (or you create under their account) a separate Meta/X/LinkedIn developer app, and your planner stores $N$ sets of `client_id`, `client_secret`, and access tokens.

* **Pros**
  * **Isolated blast radius & rate limits:** A suspension or rate-limit spike on Client A's app does not impact Client B.
  * **Potential Standard Access scoping (case-dependent):** Apps accessing only assets owned by the same Business Portfolio may avoid public App Review on certain endpoints.
* **Cons**
  * **Unsustainable operational overhead:** Managing, rotating, and debugging $N$ sets of app credentials, webhook subscriptions, and OAuth callbacks does not scale.
  * **Extreme client friction:** Most brand owners cannot set up developer apps, configure redirect URIs, or complete Business Verification.
  * **Multiplied platform costs:** Paid API tiers (such as X) must be purchased per app/project rather than shared.
* **Opportunities**
  * Viable **only** for large enterprise clients that contractually require isolated infrastructure, dedicated rate limits, or white-label ownership of credentials.
* **Risks**
  * **High policy/ban risk on Meta:** Creating dozens of near-identical apps routing traffic for the same agency software can trigger automated **"duplicate app / policy circumvention"** enforcement flags.

---

### Option 4: Hybrid / Unified Social API Aggregator

You integrate a third-party unified social API (e.g., Ayrshare, Outstand, Late, Upload-Post) that already holds approved multi-tenant apps across Meta, Instagram, LinkedIn, TikTok, X, and YouTube—or combine an aggregator for organic scheduling with direct APIs where deeper control is needed.

* **Pros**
  * **Fastest time-to-market:** Launch in days rather than waiting months for multi-platform App Reviews and audits.
  * **Single integration surface:** One REST API replaces maintaining 6+ separate OAuth flows, media container pipelines, and breaking API version upgrades.
  * **Low client friction:** Clients connect accounts via a pre-approved white-label or hosted OAuth link.
* **Cons**
  * **Recurring SaaS cost:** Per-profile or monthly tier pricing reduces gross margin as client count grows.
  * **Feature ceiling:** Aggregators focus on organic posting, comments, and basic analytics; deep paid-ads management, custom DM automation, or niche endpoints still require direct APIs.
* **Opportunities**
  * **Phased migration path:** Use an aggregator to onboard initial clients and validate workflows immediately, then migrate high-volume or specialized capabilities (e.g., Meta Ads / deep IG insights) to your own **Option 1** app once revenue justifies the compliance investment.
* **Risks**
  * **Vendor lock-in & re-authentication:** OAuth tokens are held by the aggregator; switching to a direct integration later requires asking clients to re-authorize their social accounts.

---

## 4. Comparison Matrix

| Criteria | 1. Single Multi-Tenant App | 2. Agency Partner Access | 3. App-Per-Client | 4. Aggregator / Hybrid |
| :--- | :--- | :--- | :--- | :--- |
| **Time to Launch** | Slow (App Reviews) | Medium | Slow / Fragile | **Fast (Days)** |
| **Client Onboarding** | **Easy (OAuth click)** | Medium (BM invites) | Very Hard | **Easy (OAuth click)** |
| **Scaling Effort** | **Low** | Medium | High (breaks >5 clients) | **Low** |
| **Blast Radius** | Shared (needs guardrails) | Moderate | **Isolated** | Shared (vendor-managed) |
| **Platform Policy Risk** | Low (intended model) | Low | **High (Meta flags)** | Low |
| **Ongoing Cost** | Infra only | Infra only | Infra + $N \times$ API tiers | Monthly per-brand fee |

---

## 5. Recommendation

1. **Rule out Option 3 (App-Per-Client)** as a default architecture. The maintenance burden, client friction, and Meta duplicate-app policy risk make it unsuitable for a multi-brand agency platform (reserve it strictly for bespoke enterprise contracts).
2. **Adopt a Two-Phase Hybrid Strategy (Option 4 → Option 1 + Option 2):**
   * **Phase 1 (Immediate Launch):** Use a **Unified Social API Aggregator (Option 4)** for cross-platform organic scheduling/publishing so you can onboard clients immediately without waiting months for App Reviews. In parallel, use **Agency Partner Access (Option 2)** in Meta Business Suite / Google Ads for ad accounts and asset governance.
   * **Phase 2 (Scale & Margin Optimization):** As client volume grows, register and verify your own **Single Multi-Tenant App (Option 1)**—starting with Meta (`graph.facebook.com` / `graph.instagram.com`)—and complete Business Verification + App Review once to eliminate per-profile aggregator fees and unlock full API capabilities.

### Suggested Next Decisions
* **Scope check:** Will the planner handle **organic posts only**, or also **paid ad campaigns** and **DMs/comments**? (Paid ads strongly favor Option 2 + direct Meta Marketing API.)
* **Timeline vs. Margin:** Is getting live in **1–2 weeks** (Option 4) more critical than avoiding per-brand aggregator fees (Option 1)?
