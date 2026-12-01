# Welcome & Platform Overview

**Social Media Planner** is a centralized workspace for planning, previewing, approving, scheduling, and analyzing your brand's social media content across multiple platforms.

Whether you are a solo creator, a marketing team, or an agency managing client approvals, the planner keeps your drafts, media assets, publishing calendar, and performance metrics in one place.

![Sign In Screen](uploads/images/1795923862-login-screen.png)

## How the Workflow Works

From initial idea to published post and performance tracking, content moves through a clear, visual lifecycle:

```mermaid
flowchart LR
    A["1. Quick Idea or Draft"] --> B["2. Compose & Preview"]
    B --> C["3. Schedule or Request Approval"]
    C --> D["4. Automatic Publishing"]
    D --> E["5. Analytics & Reporting"]
```

## Key Capabilities

| Area | What You Can Do | Who Uses It |
| :--- | :--- | :--- |
| **Calendar & Drafts** | Capture quick ideas, organize drafts, and drag-and-drop posts onto a Week or Month calendar | Creators, Editors, Admins |
| **Post Composer** | Write captions, upload images/carousels/videos, reuse **Signatures**, and preview posts for Instagram, LinkedIn, X, and TikTok | Creators, Editors, Admins |
| **IG Grid & Queue Slots** | Preview how upcoming Instagram posts will look together and schedule into recurring weekly slots | Creators, Editors, Admins |
| **Approvals & Client Review** | Submit posts for internal approval or generate a no-login **Client Review Link** | Creators, Editors, Admins, Clients |
| **Analytics** | Track follower growth, impressions, reach, engagement, and post performance, or export CSV reports | All Team Roles |
| **Channels & Automation** | Connect social accounts, configure Queue Slots, and manage Bearer API tokens & webhooks | Editors, Admins |

## Workspaces & Timezones

Each brand or client lives in its own **Workspace** (for example, *Default Brand*). Your active workspace and its configured timezone are always visible in the top-left navigation bar so you know exactly when posts will go live. Administrators can create, rename, change timezones for, or remove brands from the **Brands** page (`brands.php`).

> [!NOTE]
> All scheduled times are entered and displayed in your active workspace's local timezone and automatically converted to UTC for reliable background publishing.

## Light & Dark Theme

Social Media Planner supports both **Light** and **Dark** themes. By default, it follows your device's system preference, and you can switch modes anytime using the **🌙 / ☀️ theme toggle** in the top-right corner of the navigation bar.
