# Team Roles & User Management

Administrators can invite team members, assign role-based permissions, and manage active accounts from the **Users** page (`users.php`).

![User Management Screen](uploads/images/1795923861-user-management.png)

## Role Permissions

| Role | Calendar & Drafts | Compose & Schedule | Approve / Reject Posts | Manage Channels | Manage Brands, Users & Updates |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Viewer** | View only | No | No | No | No |
| **Creator** | Full access | Draft & submit for approval | No | Yes | No |
| **Editor** | Full access | Full access | Yes | Yes | No |
| **Admin** | Full access | Full access | Yes | Yes | Yes |

## Adding a Team Member

1. Click **Users** in the top navigation bar *(Admins only)*.
2. In the **Add User** panel, enter the person's **Full Name** and **Email Address**.
3. Select their **Role** (`Creator`, `Editor`, `Viewer`, or `Admin`).
4. Set an **Initial Password** (minimum 8 characters) and click **Create User**.

## Managing Existing Accounts

In the **Team Accounts** table, Admins can:

- View each user's current role, active status, and **Last Login (UTC)**.
- Change a user's role or deactivate/reactivate their account without losing post history.

## Brand & Workspace Management *(Admins Only)*

Administrators can add and configure isolated client brands or workspaces from the **Brands** page (`brands.php`). Each brand maintains its own calendar, social channels, media library, Queue Slots, and publishing timezone.

### Creating a Brand

1. Click **Brands** in the top navigation bar.
2. Under **Add Brand**, enter the **Brand Name** (up to 120 characters).
3. Select the brand's local **Timezone** (defaults to `Africa/Johannesburg`).
4. Click **Create Brand**. The new workspace appears immediately in the **Workspace Selector** dropdown.

### Editing or Deleting a Brand

In the **Brands & Workspaces** table, Admins can:

- Edit a brand's name or publishing timezone inline and click **Save**.
- Click **Delete** to remove a brand.

> [!CAUTION]
> Deleting a brand permanently removes all of its posts, connected channels, and media. At least one brand workspace must always remain, so **Delete** is disabled when only one brand exists.
