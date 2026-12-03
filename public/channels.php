<?php
declare(strict_types=1);

use App\ApiTokenRepository;
use App\Auth;
use App\ChannelRepository;
use App\Database;
use App\QueueSlotService;
use App\WebhookDispatcher;
use App\WorkspaceRepository;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$currentUser = Auth::requireAuthPage($pdo);

if ($currentUser['role'] === 'viewer') {
    http_response_code(403);
    echo 'Forbidden: Viewer accounts cannot manage channels.';
    exit;
}

$workspaceRepo = new WorkspaceRepository($pdo);
$channelRepo = new ChannelRepository($pdo, $config['app']['key']);
$slotService = new QueueSlotService($pdo);
$tokenRepo = new ApiTokenRepository($pdo);
$webhookDispatcher = new WebhookDispatcher($pdo);
$workspaces = $workspaceRepo->listWorkspaces();
$validWorkspaceIds = array_map(static fn(array $w): int => (int) $w['id'], $workspaces);
$requestedWorkspaceId = isset($_GET['workspace_id']) ? (int) $_GET['workspace_id'] : 0;
$sessionWorkspaceId = isset($_SESSION['active_workspace_id']) ? (int) $_SESSION['active_workspace_id'] : 0;

if ($requestedWorkspaceId > 0 && in_array($requestedWorkspaceId, $validWorkspaceIds, true)) {
    $workspaceId = $requestedWorkspaceId;
    $_SESSION['active_workspace_id'] = $workspaceId;
} elseif ($sessionWorkspaceId > 0 && in_array($sessionWorkspaceId, $validWorkspaceIds, true)) {
    $workspaceId = $sessionWorkspaceId;
} else {
    $workspaceId = (int) ($workspaces[0]['id'] ?? 1);
    $_SESSION['active_workspace_id'] = $workspaceId;
}

$message = '';
$error = '';
$newTokenPlaintext = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfProvided = $_POST['csrf_token'] ?? '';
    if (!Auth::verifyCsrf(is_string($csrfProvided) ? $csrfProvided : null)) {
        $error = 'Invalid security token.';
    } else {
        try {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'connect') {
                $channelRepo->connect(
                    (int) ($_POST['workspace_id'] ?? $workspaceId),
                    (string) ($_POST['platform'] ?? ''),
                    (string) ($_POST['account_name'] ?? ''),
                    $_POST['account_handle'] ?? null,
                    $_POST['external_account_id'] ?? null,
                    $_POST['access_token'] ?? null
                );
                $message = 'Channel connected and token encrypted at rest.';
            } elseif ($action === 'disconnect') {
                $channelRepo->disconnect((int) ($_POST['channel_id'] ?? 0), $workspaceId);
                $message = 'Channel disconnected and token cleared.';
            } elseif ($action === 'add_slot') {
                $chId = (int) ($_POST['channel_id'] ?? 0);
                $existing = $slotService->listSlots($chId);
                $existing[] = [
                    'day_of_week' => (int) ($_POST['day_of_week'] ?? 1),
                    'time_local' => (string) ($_POST['time_local'] ?? '09:00'),
                ];
                $slotService->saveSlots($chId, $existing);
                $message = 'Queue slot added.';
            } elseif ($action === 'create_token') {
                $created = $tokenRepo->create($workspaceId, (int) $currentUser['id'], (string) ($_POST['token_name'] ?? ''));
                $newTokenPlaintext = $created['token'];
                $message = 'API token created. Copy it now—it will not be shown again.';
            } elseif ($action === 'revoke_token') {
                $tokenRepo->revoke((int) ($_POST['token_id'] ?? 0), $workspaceId);
                $message = 'API token revoked.';
            } elseif ($action === 'create_webhook') {
                $webhookDispatcher->create(
                    $workspaceId,
                    (string) ($_POST['webhook_url'] ?? ''),
                    (string) ($_POST['webhook_events'] ?? 'post.published,post.failed,post.approved,post.rejected'),
                    $_POST['webhook_secret'] ?? null
                );
                $message = 'Webhook added.';
            } elseif ($action === 'delete_webhook') {
                $webhookDispatcher->delete((int) ($_POST['webhook_id'] ?? 0), $workspaceId);
                $message = 'Webhook removed.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$channels = $workspaceRepo->listChannels($workspaceId);
$tokens = $tokenRepo->listByWorkspace($workspaceId);
$webhooks = $webhookDispatcher->listByWorkspace($workspaceId);
$dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$csrf = Auth::csrfToken();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connected Channels — Social Media Planner</title>
    <meta name="color-scheme" content="light dark">
    <script>
        try {
            const s = localStorage.getItem('color-scheme');
            if (s === 'light' || s === 'dark') {
                document.querySelector('meta[name="color-scheme"]').content = s;
            }
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
    <header class="topbar">
        <div class="topbar__brand">
            <strong>Connected Channels</strong>
            <select aria-label="Active Brand" onchange="window.location='channels.php?workspace_id='+encodeURIComponent(this.value)">
                <?php foreach ($workspaces as $ws): ?>
                    <option value="<?= (int) $ws['id'] ?>"<?= (int) $ws['id'] === $workspaceId ? ' selected' : '' ?>>
                        <?= htmlspecialchars($ws['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <a href="index.php" class="btn btn--ghost">&larr; Back to Planner</a>
        </div>
        <div class="topbar__actions">
            <a href="https://home.qwiki.wiki/planner/" target="_blank" rel="noopener noreferrer" class="btn btn--ghost" title="Open User Manual">Manual</a>
            <span class="badge"><?= htmlspecialchars($currentUser['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($currentUser['role'], ENT_QUOTES, 'UTF-8') ?>)</span>
            <button type="button" id="theme-toggle-btn" class="btn btn--ghost theme-toggle" aria-label="Toggle color theme" title="Toggle color theme">
                <span class="theme-toggle__to-dark" aria-hidden="true">🌙</span>
                <span class="theme-toggle__to-light" aria-hidden="true">☀️</span>
            </button>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="btn btn--ghost">Sign Out</button>
            </form>
        </div>
    </header>

    <main class="main-stage channels-layout">
        <section class="panel">
            <h2 id="connect-channel-heading">Connect Social Channel</h2>
            <?php if ($message !== ''): ?>
                <p class="alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>" class="composer-fields" aria-labelledby="connect-channel-heading">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="connect">
                <input type="hidden" name="workspace_id" value="<?= $workspaceId ?>">

                <label class="field">
                    <span>Platform</span>
                    <select name="platform">
                        <?php foreach (ChannelRepository::VALID_PLATFORMS as $p): ?>
                            <option value="<?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($p), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="field">
                    <span>Account Name</span>
                    <input type="text" name="account_name" required placeholder="e.g. Acme Instagram" autocomplete="off">
                </label>

                <label class="field">
                    <span>Handle</span>
                    <input type="text" name="account_handle" placeholder="e.g. @acme" autocorrect="off" autocapitalize="none" spellcheck="false">
                </label>

                <label class="field">
                    <span>External Account / Page ID / Author URN</span>
                    <input type="text" name="external_account_id" placeholder="e.g. 17841400... or urn:li:organization:..." autocorrect="off" autocapitalize="none" spellcheck="false">
                </label>

                <label class="field">
                    <span>OAuth Access Token (encrypted with AES-256-GCM; blank = dev stub)</span>
                    <input type="password" name="access_token" autocomplete="new-password">
                </label>

                <button type="submit" class="btn btn--primary">Connect Channel</button>
            </form>
        </section>

        <section class="panel">
            <h2>Workspace Channels</h2>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Platform</th>
                            <th>Account</th>
                            <th>Handle</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($channels as $ch): ?>
                            <tr>
                                <td><?= htmlspecialchars(ucfirst((string) $ch['platform']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($ch['account_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($ch['account_handle'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge"><?= htmlspecialchars($ch['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <?php if ($ch['status'] === 'connected'): ?>
                                        <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="disconnect">
                                            <input type="hidden" name="channel_id" value="<?= (int) $ch['id'] ?>">
                                            <button type="submit" class="btn btn--ghost">Disconnect</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="sidebar__hint">Disconnected</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel panel--full">
            <h2 id="queue-slots-heading">Channel Queue Slots</h2>
            <p class="sidebar__hint">Define recurring weekly slots so "Add to Next Queue Slot" schedules posts automatically.</p>
            <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>" class="inline-form" aria-labelledby="queue-slots-heading">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add_slot">
                <label class="field">
                    <span>Channel</span>
                    <select name="channel_id" required>
                        <?php foreach ($channels as $ch): ?>
                            <option value="<?= (int) $ch['id'] ?>"><?= htmlspecialchars($ch['account_name'] . ' (' . ucfirst((string) $ch['platform']) . ')', ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field field--compact">
                    <span>Day</span>
                    <select name="day_of_week">
                        <?php foreach ($dayNames as $idx => $dName): ?>
                            <option value="<?= $idx ?>"><?= $dName ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field field--compact">
                    <span>Time (local)</span>
                    <input type="time" name="time_local" value="09:00" required>
                </label>
                <button type="submit" class="btn btn--primary">Add Slot</button>
            </form>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Channel</th><th>Configured Slots</th></tr></thead>
                    <tbody>
                        <?php foreach ($channels as $ch): $chSlots = $slotService->listSlots((int) $ch['id']); ?>
                            <tr>
                                <td><?= htmlspecialchars($ch['account_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if ($chSlots === []): ?>
                                        <span class="sidebar__hint">None</span>
                                    <?php else: ?>
                                        <div class="slot-list">
                                            <?php foreach ($chSlots as $s): ?>
                                                <span class="badge"><?= htmlspecialchars($dayNames[(int) $s['day_of_week']] . ' ' . $s['time_local'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel panel--full">
            <h2 id="api-tokens-heading">Bearer API Tokens (Automation &amp; AI Agents)</h2>
            <?php if ($newTokenPlaintext !== null): ?>
                <p class="alert-success" role="status">New Token: <code><?= htmlspecialchars($newTokenPlaintext, ENT_QUOTES, 'UTF-8') ?></code></p>
            <?php endif; ?>
            <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>" class="inline-form" aria-labelledby="api-tokens-heading">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="create_token">
                <label class="field">
                    <span>Token Name</span>
                    <input type="text" name="token_name" required placeholder="e.g. Claude / n8n Agent">
                </label>
                <button type="submit" class="btn btn--primary">Generate Token</button>
            </form>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Name</th><th>Owner</th><th>Last Used</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($tokens as $tok): ?>
                            <tr>
                                <td><?= htmlspecialchars($tok['name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($tok['user_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($tok['last_used_at'] ?? 'Never'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="revoke_token">
                                        <input type="hidden" name="token_id" value="<?= (int) $tok['id'] ?>">
                                        <button type="submit" class="btn btn--ghost">Revoke</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel panel--full">
            <h2 id="webhooks-heading">Outgoing Webhooks</h2>
            <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>" class="inline-form" aria-labelledby="webhooks-heading">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="create_webhook">
                <label class="field">
                    <span>Endpoint URL</span>
                    <input type="url" name="webhook_url" required placeholder="https://example.com/webhook" autocorrect="off" autocapitalize="none" spellcheck="false">
                </label>
                <label class="field">
                    <span>Events</span>
                    <input type="text" name="webhook_events" value="post.published,post.failed,post.approved,post.rejected" autocorrect="off" autocapitalize="none" spellcheck="false">
                </label>
                <label class="field">
                    <span>HMAC Secret (optional)</span>
                    <input type="text" name="webhook_secret" placeholder="Optional HMAC secret" autocomplete="new-password" autocorrect="off" autocapitalize="none" spellcheck="false">
                </label>
                <button type="submit" class="btn btn--primary">Add Webhook</button>
            </form>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>URL</th><th>Events</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($webhooks as $wh): ?>
                            <tr>
                                <td><?= htmlspecialchars($wh['url'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($wh['events'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form method="post" action="channels.php?workspace_id=<?= $workspaceId ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete_webhook">
                                        <input type="hidden" name="webhook_id" value="<?= (int) $wh['id'] ?>">
                                        <button type="submit" class="btn btn--ghost">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <script type="module" src="assets/js/theme.js"></script>
</body>
</html>
