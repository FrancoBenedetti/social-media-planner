# Automation Tokens & Webhooks

Power users and teams integrating with external workflows (such as n8n, Zapier, Make, or AI agents) can automate Social Media Planner using **Bearer API Tokens** and **Outgoing Webhooks**, both managed on the **Channels** page (`channels.php`).

## Bearer API Tokens

Bearer tokens let external scripts or AI agents call the planner API (`api.php`) on behalf of your workspace without a browser session.

### Creating & Revoking a Token

1. Open **Channels** in the top navigation bar.
2. Scroll to **Bearer API Tokens (Automation & AI Agents)**.
3. Enter a descriptive **Token Name** (for example, `n8n Content Pipeline`) and click **Generate Token**.
4. Copy the plaintext token shown in the green confirmation banner immediately—for security, it is only displayed once.
5. To disable access at any time, click **Revoke** next to the token in the table.

### Example API Calls

Pass the token in the `Authorization: Bearer <token>` header:

```bash
# Fetch 30-day analytics summary
curl -s -H "Authorization: Bearer smp_your_token" \
  "https://your-domain.example/api.php?action=analytics.summary&days=30"

# Create a draft post
curl -s -X POST -H "Authorization: Bearer smp_your_token" \
  -H "Content-Type: application/json" \
  -d '{"base_caption":"Hello from automation","status":"draft"}' \
  "https://your-domain.example/api.php?action=posts.create"
```

## Outgoing Webhooks

Outgoing webhooks notify your external systems in real time when post events occur.

1. In **Channels → Outgoing Webhooks**, enter your **Endpoint URL** (for example, `https://example.com/webhook`).
2. Choose the **Events** to subscribe to (default: `post.published,post.failed,post.approved,post.rejected`).
3. Optionally enter an **HMAC Secret** so your receiving server can verify webhook authenticity via `HMAC-SHA256` signatures.
4. Click **Add Webhook**.

```mermaid
flowchart LR
    A["Post Event Occurs"] --> B["Planner Signs Payload with HMAC-SHA256"]
    B --> C["HTTPS POST to Your Webhook URL"]
    C --> D["External Workflow Triggered"]
```
