# IG Grid Preview & Queue Slots

Two planning tools help you keep your publishing cadence consistent and your Instagram profile visually cohesive: **IG Grid Preview** and **Queue Slots**.

## Instagram Feed Grid Preview

To check how your upcoming Instagram posts will look together on your profile grid:

1. Click **IG Grid Preview** in the top navigation bar.
2. The grid displays your **scheduled and published Instagram posts** in chronological order (newest at the top-left, matching Instagram's 3-column profile layout).
3. If a post needs to move earlier or later to balance colors or themes, switch back to **Calendar** and drag or reschedule the post to a new date/time.

## Setting Up Recurring Queue Slots

Instead of manually picking a date and time for every post, you can define a weekly publishing schedule per channel:

1. Click **Channels** in the top navigation bar.
2. Scroll to the **Channel Queue Slots** panel.
3. Choose a **Channel**, a **Day of Week** (Monday–Sunday), and a **Local Time** (for example, `09:00`).
4. Click **Add Slot**. Repeat to build your ideal weekly cadence.

## Scheduling with "Next Slot"

Once Queue Slots are configured for a channel:

1. Open **+ New Post** and check the **Target Channels** you want to publish to.
2. Click the **Next Slot** button next to the **Schedule Date & Time** field.
3. The planner automatically finds the earliest upcoming slot that is not already occupied by another scheduled post and fills in the date and time for you.

```mermaid
flowchart LR
    A["Define Weekly Slots in Channels"] --> B["Open Composer & Select Channel"]
    B --> C["Click Next Slot"]
    C --> D["Finds Earliest Open Slot"]
    D --> E["Skips Already-Booked Times"]
```

> [!TIP]
> Queue Slots use your active workspace's timezone, so `09:00` always means 9:00 AM in your brand's local time.

## Processing the Publishing Queue

In addition to scheduled cron jobs, the planner supports immediate and opportunistic queue processing:

- **Manual Processing:** Click **Process Queue** in the top navigation bar (the button shows a count such as `Process Queue (2)` when due posts are waiting) to publish all due scheduled posts immediately.
- **Automatic Background Processing:** Signing in or switching brands automatically triggers a throttled background queue check so due posts are dispatched without waiting for the next cron interval.
