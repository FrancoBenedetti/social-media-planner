<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Migrator;
use App\ReleaseChecker;

$rootDir = dirname(__DIR__);
if (!is_file($rootDir . '/.env')) {
    header('Location: install.php');
    exit;
}

$config = require $rootDir . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$currentUser = Auth::requireAuthPage($pdo);
$csrf = Auth::csrfToken();

$updatePrompt = null;
if ($currentUser['role'] === 'admin') {
    $releaseInfo = (new ReleaseChecker($config['app']['version'], $config['app']['github_repo']))->check();
    $pendingSql = Migrator::getPending($pdo, $rootDir . '/sql');
    if ($releaseInfo['update_available'] || $pendingSql !== []) {
        $updatePrompt = $releaseInfo['update_available']
            ? 'Update v' . $releaseInfo['latest_version'] . ' Available'
            : count($pendingSql) . ' Pending Migration(s)';
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <title>Social Media Planner</title>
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
            <strong>Social Media Planner</strong>
            <select id="workspace-select" aria-label="Active Workspace"></select>
            <span id="workspace-tz" class="badge"></span>
        </div>
        <div class="topbar__actions">
            <div class="view-toggle" role="group" aria-label="View Mode">
                <button type="button" class="btn btn--ghost is-active" data-view="calendar">Calendar</button>
                <button type="button" class="btn btn--ghost" data-view="queue">Queue <span id="queue-attention-badge" class="badge badge--danger" hidden>0</span></button>
                <button type="button" class="btn btn--ghost" data-view="ig-grid">IG Grid Preview</button>
                <button type="button" class="btn btn--ghost" data-view="analytics">Analytics</button>
            </div>
            <?php if ($currentUser['role'] !== 'viewer'): ?>
                <button type="button" id="open-composer-btn" class="btn btn--primary" command="show-modal" commandfor="composer-dialog">
                    + New Post
                </button>
                <a href="channels.php" class="btn btn--ghost">Channels</a>
                <button type="button" id="process-queue-btn" class="btn btn--ghost" title="Publish all due scheduled posts now">Process Queue</button>
            <?php endif; ?>
            <?php if ($currentUser['role'] === 'admin'): ?>
                <a href="brands.php" class="btn btn--ghost">Brands</a>
                <a href="users.php" class="btn btn--ghost">Users</a>
                <a href="update.php" class="btn <?= $updatePrompt !== null ? 'btn--danger' : 'btn--ghost' ?>">
                    <?= $updatePrompt !== null ? htmlspecialchars($updatePrompt, ENT_QUOTES, 'UTF-8') : 'Updates' ?>
                </a>
            <?php endif; ?>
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

    <main class="workspace-layout">
        <aside class="sidebar" aria-label="Drafts and Unscheduled Posts">
            <div class="sidebar__header">
                <h2>Drafts &amp; Ideas</h2>
                <span id="drafts-count" class="badge">0</span>
            </div>
            <form id="quick-idea-form" class="quick-idea-form">
                <input type="text" id="quick-idea-input" placeholder="+ Quick idea (Enter to save)" aria-label="Quick idea">
            </form>
            <p class="sidebar__hint">Drag a draft or idea onto any calendar day to schedule it.</p>
            <div id="drafts-tray" class="drafts-tray" data-drop-date=""></div>
        </aside>

        <section class="main-stage" aria-live="polite">
            <div id="calendar-view" class="calendar-view">
                <div class="calendar-toolbar">
                    <div class="calendar-nav">
                        <button type="button" id="prev-period-btn" class="btn btn--ghost">&larr; Prev</button>
                        <button type="button" id="today-period-btn" class="btn btn--ghost">Today</button>
                        <button type="button" id="next-period-btn" class="btn btn--ghost">Next &rarr;</button>
                        <h1 id="calendar-range-label">Week</h1>
                    </div>
                    <div class="view-toggle" role="group" aria-label="Calendar Granularity">
                        <button type="button" class="btn btn--ghost is-active" data-cal-mode="week">Week</button>
                        <button type="button" class="btn btn--ghost" data-cal-mode="month">Month</button>
                    </div>
                </div>
                <div id="calendar-grid" class="calendar-grid"></div>
            </div>

            <div id="ig-grid-view" class="ig-grid-view" hidden>
                <div class="calendar-toolbar">
                    <h1>Instagram Feed Grid Preview</h1>
                    <span class="sidebar__hint">Reflects scheduled &amp; published IG posts in chronological order</span>
                </div>
                <div id="ig-grid" class="ig-grid"></div>
            </div>

            <div id="queue-view" class="queue-view" hidden></div>

            <div id="analytics-view" class="analytics-view" hidden></div>
        </section>
    </main>

    <!-- Native modal dialog (no role="dialog" or aria-modal needed) -->
    <dialog id="composer-dialog" aria-labelledby="composer-title" closedby="closerequest">
        <div class="dialog-shell">
            <header class="dialog-header">
                <h1 id="composer-title">Compose Post</h1>
                <button type="button" id="close-composer-btn" class="btn btn--ghost" command="request-close" commandfor="composer-dialog" aria-label="Close composer">&times;</button>
            </header>

            <form id="composer-form" class="composer-grid">
                <div class="composer-fields">
                    <label class="field">
                        <span>Internal Title (optional)</span>
                        <input type="text" name="title" placeholder="e.g. Product Launch Teaser" autofocus>
                    </label>

                    <fieldset class="field">
                        <legend>Target Channels</legend>
                        <div id="channel-checkboxes" class="channel-list"></div>
                    </fieldset>

                    <div class="field-row">
                        <label class="field">
                            <span>Format</span>
                            <select name="format_type">
                                <option value="feed">Feed Post</option>
                                <option value="carousel">Carousel</option>
                                <option value="reel">Reel / Short</option>
                                <option value="story">Story</option>
                            </select>
                        </label>
                        <label class="field">
                            <span>Schedule Date &amp; Time (blank = Draft)</span>
                            <div class="field-inline">
                                <input type="datetime-local" name="scheduled_local">
                                <button type="button" id="queue-next-slot-btn" class="btn btn--ghost" title="Pick next available channel queue slot">Next Slot</button>
                            </div>
                        </label>
                    </div>

                    <div class="field-row">
                        <label class="field">
                            <span>Saved Label</span>
                            <select id="label-select" name="label_id">
                                <option value="">None / Custom</option>
                            </select>
                        </label>
                        <label class="field">
                            <span>Label Name (optional)</span>
                            <input type="text" name="label_name" placeholder="e.g. Launch, Educational, Promo">
                        </label>
                        <label class="field">
                            <span>Label Color</span>
                            <input type="color" name="label_color" value="#6366f1">
                        </label>
                    </div>

                    <label class="field">
                        <span>Media / Carousel / Reel Video (JPEG, PNG, WebP, GIF, MP4, MOV)</span>
                        <input type="file" id="media-upload-input" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime" multiple>
                    </label>
                    <div id="composer-media-list" class="media-strip" aria-label="Uploaded media slides"></div>

                    <div class="field">
                        <div class="preview-header-row">
                            <span>Caption</span>
                            <div class="field-inline">
                                <select id="signature-select" aria-label="Insert signature">
                                    <option value="">Insert Signature...</option>
                                </select>
                                <button type="button" id="save-signature-btn" class="btn btn--ghost" title="Save current caption/hashtags as reusable signature">+ Save</button>
                                <button type="button" id="ai-suggest-btn" class="btn btn--ghost">AI Suggest</button>
                            </div>
                        </div>
                        <div id="channel-caption-tabs" class="preview-tabs" role="tablist" aria-label="Per-Channel Caption Version"></div>
                        <textarea name="base_caption" rows="5" required placeholder="Write your post caption or topic for AI Suggest..."></textarea>
                        <textarea id="channel-custom-caption" rows="5" hidden placeholder="Custom version for this channel (leave blank to use Shared Draft)..."></textarea>
                    </div>

                    <div class="field-row">
                        <label class="field">
                            <span>Hashtags</span>
                            <input type="text" name="hashtags" placeholder="#marketing #socialmedia">
                        </label>
                        <label class="field">
                            <span>Tag Accounts (optional)</span>
                            <input type="text" name="tagged_accounts" placeholder="@partner1, @creator2">
                        </label>
                    </div>

                    <label class="field">
                        <span>First Comment (IG / LinkedIn)</span>
                        <input type="text" name="first_comment" placeholder="Optional first comment or hashtag block">
                    </label>

                    <div id="composer-warnings" class="composer-warnings" role="status" hidden></div>

                    <div class="dialog-actions">
                        <button type="button" id="save-draft-btn" class="btn btn--ghost">Save as Draft</button>
                        <button type="submit" id="composer-submit-btn" class="btn btn--primary">Schedule Post</button>
                    </div>
                </div>

                <aside class="composer-preview" aria-label="Live Post Preview">
                    <div class="preview-header-row">
                        <h2>Live Preview</h2>
                        <span id="preview-char-count" class="badge">0 / 2200</span>
                    </div>
                    <div id="preview-tabs" class="preview-tabs" role="tablist" aria-label="Platform Preview"></div>
                    <p id="preview-empty" class="sidebar__hint" hidden>Select one or more target channels to preview your post.</p>
                    <div id="preview-card" class="preview-card preview-card--instagram">
                        <div class="preview-card__header">
                            <strong id="preview-handle">@brand_ig</strong>
                            <span id="preview-format" class="badge">feed</span>
                        </div>
                        <div id="preview-media" class="preview-card__media">
                            <span id="preview-media-placeholder">Media Placeholder (1:1 / 4:5)</span>
                            <img id="preview-image" alt="Post preview" hidden>
                            <video id="preview-video" controls muted playsinline hidden></video>
                            <span id="preview-carousel-badge" class="badge preview-carousel-badge" hidden></span>
                        </div>
                        <p id="preview-caption" class="preview-card__caption">Your caption preview appears here...</p>
                        <p id="preview-hashtags" class="preview-card__hashtags"></p>
                        <p id="preview-first-comment" class="preview-card__first-comment" hidden></p>
                    </div>
                </aside>
            </form>
        </div>
    </dialog>

    <!-- Touch / keyboard-friendly reschedule & delete modal -->
    <dialog id="reschedule-dialog" class="reschedule-dialog" aria-labelledby="reschedule-title" closedby="closerequest">
        <div class="dialog-shell">
            <header class="dialog-header">
                <h1 id="reschedule-title">Reschedule Post</h1>
                <button type="button" id="close-reschedule-btn" class="btn btn--ghost" aria-label="Close reschedule">&times;</button>
            </header>
            <form id="reschedule-form" class="composer-fields">
                <input type="hidden" name="post_id" id="reschedule-post-id">
                <label class="field">
                    <span>New Date &amp; Time</span>
                    <input type="datetime-local" name="scheduled_local" id="reschedule-dt" autofocus>
                </label>
                <div id="approval-link-box" class="field" hidden>
                    <span>Client Review Link (no login required)</span>
                    <input type="text" id="approval-link-input" readonly>
                </div>
                <div class="dialog-actions">
                    <button type="button" id="reschedule-delete-btn" class="btn btn--danger">Delete</button>
                    <button type="button" id="reschedule-edit-full-btn" class="btn btn--ghost">Edit Post</button>
                    <button type="button" id="reschedule-draft-btn" class="btn btn--ghost">Move to Drafts</button>
                    <button type="button" id="submit-approval-btn" class="btn btn--ghost">Request Approval</button>
                    <?php if (in_array($currentUser['role'], ['admin', 'editor'], true)): ?>
                        <button type="button" id="reject-post-btn" class="btn btn--danger" hidden>Reject</button>
                        <button type="button" id="approve-post-btn" class="btn btn--primary" hidden>Approve</button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn--primary">Save Time</button>
                </div>
            </form>
        </div>
    </dialog>

    <script type="module" src="assets/js/theme.js"></script>
    <script type="module" src="assets/js/app.js"></script>
</body>
</html>
