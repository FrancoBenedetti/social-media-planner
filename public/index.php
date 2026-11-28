<?php
declare(strict_types=1);

use App\Auth;
use App\Database;

$config = require dirname(__DIR__) . '/src/bootstrap.php';
$pdo = Database::connect($config['db']);
$currentUser = Auth::requireAuthPage($pdo);
$csrf = Auth::csrfToken();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <title>Social Media Planner</title>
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
                <button type="button" class="btn btn--ghost" data-view="ig-grid">IG Grid Preview</button>
            </div>
            <?php if ($currentUser['role'] !== 'viewer'): ?>
                <button type="button" id="open-composer-btn" class="btn btn--primary" command="show-modal" commandfor="composer-dialog">
                    + New Post
                </button>
            <?php endif; ?>
            <?php if ($currentUser['role'] === 'admin'): ?>
                <a href="users.php" class="btn btn--ghost">Users</a>
            <?php endif; ?>
            <span class="badge"><?= htmlspecialchars($currentUser['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($currentUser['role'], ENT_QUOTES, 'UTF-8') ?>)</span>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="btn btn--ghost">Sign Out</button>
            </form>
        </div>
    </header>

    <main class="workspace-layout">
        <aside class="sidebar" aria-label="Drafts and Unscheduled Posts">
            <div class="sidebar__header">
                <h2>Drafts &amp; Unscheduled</h2>
                <span id="drafts-count" class="badge">0</span>
            </div>
            <p class="sidebar__hint">Drag a draft onto any calendar day to schedule it.</p>
            <div id="drafts-tray" class="drafts-tray" data-drop-date=""></div>
        </aside>

        <section class="main-stage" aria-live="polite">
            <div id="calendar-view" class="calendar-view">
                <div class="calendar-toolbar">
                    <button type="button" id="prev-week-btn" class="btn btn--ghost">&larr; Prev Week</button>
                    <h1 id="calendar-range-label">Week</h1>
                    <button type="button" id="next-week-btn" class="btn btn--ghost">Next Week &rarr;</button>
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
                            <input type="datetime-local" name="scheduled_local">
                        </label>
                    </div>

                    <label class="field">
                        <span>Caption</span>
                        <textarea name="base_caption" rows="5" required placeholder="Write your post caption..."></textarea>
                    </label>

                    <label class="field">
                        <span>Hashtags</span>
                        <input type="text" name="hashtags" placeholder="#marketing #socialmedia">
                    </label>

                    <label class="field">
                        <span>First Comment (IG / LinkedIn)</span>
                        <input type="text" name="first_comment" placeholder="Optional first comment or hashtag block">
                    </label>

                    <div class="dialog-actions">
                        <button type="button" id="save-draft-btn" class="btn btn--ghost">Save as Draft</button>
                        <button type="submit" class="btn btn--primary">Schedule Post</button>
                    </div>
                </div>

                <aside class="composer-preview" aria-label="Live Post Preview">
                    <h2>Live Preview</h2>
                    <div class="preview-card">
                        <div class="preview-card__header">
                            <strong id="preview-handle">@brand_ig</strong>
                            <span id="preview-format" class="badge">feed</span>
                        </div>
                        <div class="preview-card__media">Media Placeholder (1:1 / 4:5)</div>
                        <p id="preview-caption" class="preview-card__caption">Your caption preview appears here...</p>
                        <p id="preview-hashtags" class="preview-card__hashtags"></p>
                    </div>
                </aside>
            </form>
        </div>
    </dialog>

    <script type="module" src="assets/js/app.js"></script>
</body>
</html>
