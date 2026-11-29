# Team Approvals & Client Review Links

Social Media Planner includes a structured approval workflow so **Creators** can draft content, **Editors** or **Admins** can approve it, and external **Clients** can review posts without needing an account.

## Approval Lifecycle

Posts that require sign-off cannot be published by the scheduler until they are approved:

```mermaid
stateDiagram-v2
    [*] --> Draft
    Draft --> Pending_Approval : "Request Approval"
    Pending_Approval --> Approved : "Approve (Editor / Admin / Client)"
    Pending_Approval --> Rejected : "Reject / Request Changes"
    Rejected --> Pending_Approval : "Revise & Resubmit"
    Approved --> Scheduled : "Queued for Publish Time"
    Scheduled --> Published : "Published to Channels"
```

## Requesting Approval (Creators & Editors)

1. Click any post on the calendar to open the **Reschedule Post** dialog.
2. Click **Request Approval**.
3. The post status changes to `pending_approval`, and a **Client Review Link (no login required)** appears in the dialog.

## Approving or Rejecting Internally

Team members with the **Editor** or **Admin** role see **Approve** and **Reject** buttons directly inside the post dialog when a post is `pending_approval`:

- **Approve:** Marks the post as approved and schedules it for publishing at its target time.
- **Reject:** Marks the post as rejected so the creator can revise and resubmit it.

## Sharing a Client Review Link (No Login Required)

Copy the **Client Review Link** (`review.php?token=...`) and send it to your client by email or chat. When the client opens the link:

1. They see the workspace name, scheduled date/time, target channels, attached media, caption, and hashtags.
2. They enter **Your Name** and optional **Feedback / Revision Notes**.
3. They click either **Approve Post** or **Request Changes**.
4. Their decision and timestamp are logged in the post's approval history, and if approved, the post is automatically queued for publishing.

> [!IMPORTANT]
> Anyone with a Client Review Link can view and approve or reject that specific post, so only share the link with intended reviewers.
