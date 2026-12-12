import { api } from './api.js';
import { loadAnalytics } from './analytics.js';
import {
    ensureTemporal,
    formatUtcSqlTime,
    localInputToUtcSql,
    utcSqlToLocalDate,
    utcSqlToLocalInput,
} from './timezone.js';

const PLATFORM_LIMITS = {
    instagram: { label: 'Instagram', limit: 2200, handle: '@brand_ig', placeholder: 'Media Placeholder (1:1 / 4:5)' },
    facebook: { label: 'Facebook', limit: 63206, handle: 'Facebook Page', placeholder: 'Media Placeholder (1.91:1 / 4:5)' },
    linkedin: { label: 'LinkedIn', limit: 3000, handle: 'Brand Page · LinkedIn', placeholder: 'Media Placeholder (1.91:1)' },
    x: { label: 'X', limit: 280, handle: '@brand_x', placeholder: 'Media Placeholder (16:9)' },
    tiktok: { label: 'TikTok', limit: 2200, handle: '@brand_tiktok', placeholder: 'Vertical Video / Cover (9:16)' },
    youtube: { label: 'YouTube', limit: 5000, handle: 'YouTube Channel', placeholder: 'Video / Thumbnail (16:9)' },
    pinterest: { label: 'Pinterest', limit: 500, handle: '@brand_pin', placeholder: 'Vertical Pin (2:3)' },
    threads: { label: 'Threads', limit: 500, handle: '@brand_threads', placeholder: 'Media Placeholder' },
    bluesky: { label: 'Bluesky', limit: 300, handle: '@brand.bsky.social', placeholder: 'Media Placeholder (16:9)' },
    mastodon: { label: 'Mastodon', limit: 500, handle: '@brand@mastodon.social', placeholder: 'Media Placeholder' },
    discord: { label: 'Discord', limit: 2000, handle: '#announcements · Discord', placeholder: 'Embed Image' },
    telegram: { label: 'Telegram', limit: 4096, handle: '@channel · Telegram', placeholder: 'Photo / Message' },
};

const state = {
    workspaces: [],
    activeWorkspaceId: null,
    timeZone: 'Africa/Johannesburg',
    channels: [],
    posts: [],
    signatures: [],
    labels: [],
    platforms: {},
    calendarMode: 'week',
    weekOffset: 0,
    monthOffset: 0,
    activeView: 'calendar',
    previewPlatform: 'instagram',
    previewChannelId: null,
    composerMedia: [],
    editingPostId: null,
    customCaptions: {},
    activeCaptionChannelId: null,
};

const els = {
    workspaceSelect: document.getElementById('workspace-select'),
    workspaceTz: document.getElementById('workspace-tz'),
    draftsTray: document.getElementById('drafts-tray'),
    draftsCount: document.getElementById('drafts-count'),
    calendarGrid: document.getElementById('calendar-grid'),
    calendarRangeLabel: document.getElementById('calendar-range-label'),
    igGrid: document.getElementById('ig-grid'),
    calendarView: document.getElementById('calendar-view'),
    queueView: document.getElementById('queue-view'),
    queueAttentionBadge: document.getElementById('queue-attention-badge'),
    igGridView: document.getElementById('ig-grid-view'),
    analyticsView: document.getElementById('analytics-view'),
    dialog: document.getElementById('composer-dialog'),
    composerTitle: document.getElementById('composer-title'),
    composerSubmitBtn: document.getElementById('composer-submit-btn'),
    form: document.getElementById('composer-form'),
    channelList: document.getElementById('channel-checkboxes'),
    labelSelect: document.getElementById('label-select'),
    channelCaptionTabs: document.getElementById('channel-caption-tabs'),
    channelCustomCaption: document.getElementById('channel-custom-caption'),
    composerWarnings: document.getElementById('composer-warnings'),
    previewCaption: document.getElementById('preview-caption'),
    previewHashtags: document.getElementById('preview-hashtags'),
    previewFormat: document.getElementById('preview-format'),
    previewHandle: document.getElementById('preview-handle'),
    previewCharCount: document.getElementById('preview-char-count'),
    previewCard: document.getElementById('preview-card'),
    previewTabs: document.getElementById('preview-tabs'),
    previewEmpty: document.getElementById('preview-empty'),
    previewFirstComment: document.getElementById('preview-first-comment'),
    processQueueBtn: document.getElementById('process-queue-btn'),
    mediaUploadInput: document.getElementById('media-upload-input'),
    composerMediaList: document.getElementById('composer-media-list'),
    previewImage: document.getElementById('preview-image'),
    previewVideo: document.getElementById('preview-video'),
    previewMediaPlaceholder: document.getElementById('preview-media-placeholder'),
    previewCarouselBadge: document.getElementById('preview-carousel-badge'),
    rescheduleDialog: document.getElementById('reschedule-dialog'),
    rescheduleForm: document.getElementById('reschedule-form'),
    reschedulePostId: document.getElementById('reschedule-post-id'),
    rescheduleDt: document.getElementById('reschedule-dt'),
    approvalLinkBox: document.getElementById('approval-link-box'),
    approvalLinkInput: document.getElementById('approval-link-input'),
    approvePostBtn: document.getElementById('approve-post-btn'),
    rejectPostBtn: document.getElementById('reject-post-btn'),
};

function getWeekDates(offsetWeeks = 0) {
    const today = Temporal.Now.plainDateISO(state.timeZone);
    const monday = today.subtract({ days: today.dayOfWeek - 1 }).add({ weeks: offsetWeeks });
    return Array.from({ length: 7 }, (_, i) => ({ date: monday.add({ days: i }), isOutside: false }));
}

function getMonthDates(offsetMonths = 0) {
    const today = Temporal.Now.plainDateISO(state.timeZone);
    const firstOfMonth = today.with({ day: 1 }).add({ months: offsetMonths });
    const startGrid = firstOfMonth.subtract({ days: firstOfMonth.dayOfWeek - 1 });
    const daysInMonth = firstOfMonth.daysInMonth;
    const totalCells = Math.ceil((firstOfMonth.dayOfWeek - 1 + daysInMonth) / 7) * 7;

    return {
        monthLabel: firstOfMonth.toLocaleString(undefined, { month: 'long', year: 'numeric' }),
        cells: Array.from({ length: totalCells }, (_, i) => {
            const date = startGrid.add({ days: i });
            return { date, isOutside: date.month !== firstOfMonth.month };
        }),
    };
}

function createPostCard(post) {
    const card = document.createElement('article');
    let cardClass = 'post-card';
    if (post.status === 'pending_approval') cardClass += ' post-card--pending';
    if (post.status === 'partial') cardClass += ' post-card--partial';
    if (post.status === 'failed') cardClass += ' post-card--failed';
    card.className = cardClass;
    card.draggable = true;
    card.dataset.postId = String(post.id);

    const platforms = (post.targets || []).map((t) => t.platform).join(', ') || 'No channel';
    const timeLabel = post.scheduled_at
        ? formatUtcSqlTime(post.scheduled_at, state.timeZone)
        : 'Draft';

    const meta = document.createElement('div');
    meta.className = 'post-card__meta';
    const timeSpan = document.createElement('span');
    timeSpan.textContent = `${timeLabel} · ${platforms}`;
    const statusSpan = document.createElement('span');
    statusSpan.textContent = post.status;
    meta.append(timeSpan, statusSpan);

    const caption = document.createElement('p');
    caption.className = 'post-card__caption';
    caption.textContent = post.base_caption;

    card.append(meta);
    if (post.label_name) {
        const labelPill = document.createElement('span');
        labelPill.className = 'post-card__label';
        labelPill.textContent = post.label_name;
        if (post.label_color) {
            labelPill.style.backgroundColor = post.label_color;
            card.style.borderLeft = `4px solid ${post.label_color}`;
        }
        card.append(labelPill);
    }
    if (post.media && post.media.length > 0) {
        const thumb = document.createElement('img');
        thumb.className = 'post-card__thumb';
        thumb.src = post.media[0].file_path;
        thumb.alt = post.media[0].alt_text || 'Post media';
        card.append(thumb);
    }
    card.append(caption);

    if (post.status === 'partial' || post.status === 'failed') {
        const targetErrors = (post.targets || []).filter((t) => t.publish_status === 'failed');
        if (targetErrors.length > 0) {
            const errBox = document.createElement('div');
            errBox.className = 'post-card__errors';
            for (const t of targetErrors) {
                const line = document.createElement('div');
                line.textContent = `${t.platform}: ${t.error_message || 'Failed'}`;
                errBox.append(line);
            }
            card.append(errBox);
        }
    }

    const actions = document.createElement('div');
    actions.className = 'post-card__actions';
    if (post.status === 'partial' || post.status === 'failed') {
        const retryBtn = document.createElement('button');
        retryBtn.type = 'button';
        retryBtn.className = 'post-card__edit-btn post-card__retry-btn';
        retryBtn.textContent = 'Retry Failed';
        retryBtn.addEventListener('click', async (e) => {
            e.stopPropagation();
            retryBtn.disabled = true;
            try {
                await api.retryPost(post.id, state.activeWorkspaceId);
                await loadWorkspace(state.activeWorkspaceId);
            } catch (err) {
                alert(err.message);
                retryBtn.disabled = false;
            }
        });
        actions.append(retryBtn);
    }
    const editPostBtn = document.createElement('button');
    editPostBtn.type = 'button';
    editPostBtn.className = 'post-card__edit-btn';
    editPostBtn.textContent = 'Edit';
    editPostBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        openComposerForEdit(post);
    });
    const moveBtn = document.createElement('button');
    moveBtn.type = 'button';
    moveBtn.className = 'post-card__edit-btn';
    moveBtn.textContent = 'Move';
    moveBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        openRescheduleModal(post);
    });
    actions.append(editPostBtn, moveBtn);
    card.append(actions);

    card.addEventListener('dragstart', (e) => {
        e.dataTransfer.setData('text/plain', String(post.id));
    });

    return card;
}

function openRescheduleModal(post) {
    els.reschedulePostId.value = String(post.id);
    els.rescheduleDt.value = post.scheduled_at
        ? utcSqlToLocalInput(post.scheduled_at, state.timeZone)
        : '';
    els.approvalLinkBox.hidden = true;
    els.approvalLinkInput.value = '';
    const isPending = post.status === 'pending_approval';
    if (els.approvePostBtn) els.approvePostBtn.hidden = !isPending;
    if (els.rejectPostBtn) els.rejectPostBtn.hidden = !isPending;
    els.rescheduleDialog.showModal();
}

function attachDropZone(el, targetDateStr) {
    el.addEventListener('dragover', (e) => {
        e.preventDefault();
        el.classList.add('is-drag-over');
    });
    el.addEventListener('dragleave', () => el.classList.remove('is-drag-over'));
    el.addEventListener('drop', async (e) => {
        e.preventDefault();
        el.classList.remove('is-drag-over');
        const postId = Number(e.dataTransfer.getData('text/plain'));
        if (!postId) return;

        const scheduledAt = targetDateStr
            ? localInputToUtcSql(`${targetDateStr}T09:00`, state.timeZone)
            : null;
        const status = targetDateStr ? 'scheduled' : 'unscheduled';

        await api.reschedulePost({ id: postId, scheduled_at: scheduledAt, status });
        await loadWorkspace(state.activeWorkspaceId);
    });
}

function renderDrafts() {
    const drafts = state.posts.filter((p) => !p.scheduled_at || p.status === 'draft' || p.status === 'unscheduled');
    els.draftsCount.textContent = String(drafts.length);
    els.draftsTray.replaceChildren(...drafts.map(createPostCard));
}

function formatWeekRangeLabel(start, end) {
    const startFmt = start.toLocaleString(undefined, { day: 'numeric', month: 'short' });
    const endFmt = end.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    return `${startFmt} – ${endFmt}`;
}

function renderCalendar() {
    const todayStr = Temporal.Now.plainDateISO(state.timeZone).toString();
    const isMonth = state.calendarMode === 'month';
    let cells;

    if (isMonth) {
        const monthData = getMonthDates(state.monthOffset);
        cells = monthData.cells;
        els.calendarRangeLabel.textContent = monthData.monthLabel;
        els.calendarGrid.classList.add('calendar-grid--month');
    } else {
        cells = getWeekDates(state.weekOffset);
        els.calendarRangeLabel.textContent = formatWeekRangeLabel(cells[0].date, cells[6].date);
        els.calendarGrid.classList.remove('calendar-grid--month');
    }

    const fragmentNodes = [];
    if (isMonth) {
        const weekdayLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        for (const label of weekdayLabels) {
            const cell = document.createElement('div');
            cell.className = 'calendar-weekday';
            cell.textContent = label;
            fragmentNodes.push(cell);
        }
    }

    const columns = cells.map(({ date, isOutside }) => {
        const dateStr = date.toString();
        const isToday = dateStr === todayStr;
        const isWeekend = date.dayOfWeek >= 6;

        const col = document.createElement('div');
        col.className = [
            'day-column',
            isOutside ? 'day-column--outside' : '',
            isToday ? 'day-column--today' : '',
            isWeekend && !isOutside ? 'day-column--weekend' : '',
        ].filter(Boolean).join(' ');
        attachDropZone(col, dateStr);

        const header = document.createElement('div');
        header.className = 'day-column__header';

        if (isMonth) {
            const dateBadge = document.createElement('span');
            dateBadge.className = 'day-column__date';
            dateBadge.textContent = date.day === 1
                ? date.toLocaleString(undefined, { day: 'numeric', month: 'short' })
                : String(date.day);
            header.appendChild(dateBadge);
        } else {
            const weekdaySpan = document.createElement('span');
            weekdaySpan.className = 'day-column__weekday';
            weekdaySpan.textContent = date.toLocaleString(undefined, { weekday: 'short' });

            const dateSpan = document.createElement('span');
            dateSpan.className = 'day-column__date';
            dateSpan.textContent = date.toLocaleString(undefined, { day: 'numeric', month: 'short' });

            header.append(weekdaySpan, dateSpan);
        }
        col.appendChild(header);

        const dayPosts = state.posts.filter(
            (p) => p.scheduled_at && utcSqlToLocalDate(p.scheduled_at, state.timeZone) === dateStr
        );
        col.append(...dayPosts.map(createPostCard));
        return col;
    });

    els.calendarGrid.replaceChildren(...fragmentNodes, ...columns);
}

function renderIgGrid() {
    const igPosts = state.posts.filter((p) =>
        (p.targets || []).some((t) => t.platform === 'instagram')
    );

    const tiles = igPosts.map((post) => {
        const tile = document.createElement('div');
        tile.className = 'ig-tile';

        if (post.label_name) {
        const labelPill = document.createElement('span');
        labelPill.className = 'post-card__label';
        labelPill.textContent = post.label_name;
        if (post.label_color) {
            labelPill.style.backgroundColor = post.label_color;
            card.style.borderLeft = `4px solid ${post.label_color}`;
        }
        card.append(labelPill);
    }
    if (post.media && post.media.length > 0) {
            const img = document.createElement('img');
            img.className = 'ig-tile__img';
            img.src = post.media[0].file_path;
            img.alt = post.media[0].alt_text || 'Instagram post';
            tile.append(img);
        }

        const overlay = document.createElement('div');
        overlay.className = 'ig-tile__overlay';

        const badge = document.createElement('span');
        badge.className = 'badge';
        const countLabel = post.media && post.media.length > 1 ? ` · ${post.media.length} slides` : '';
        badge.textContent = (post.scheduled_at
            ? utcSqlToLocalDate(post.scheduled_at, state.timeZone)
            : post.status) + countLabel;

        const text = document.createElement('p');
        text.className = 'post-card__caption';
        text.textContent = post.base_caption;

        overlay.append(badge, text);
        tile.append(overlay);
        return tile;
    });

    els.igGrid.replaceChildren(...tiles);
}

function getCheckedChannels() {
    if (!els.channelList) return [];
    const checkedIds = new Set(
        Array.from(els.channelList.querySelectorAll('input[name="channel_ids"]:checked')).map((cb) => Number(cb.value))
    );
    return state.channels.filter((ch) => checkedIds.has(Number(ch.id)));
}

function syncPreviewTabs() {
    const checked = getCheckedChannels();
    if (!els.previewTabs) return;

    if (checked.length === 0) {
        els.previewTabs.replaceChildren();
        if (els.previewCard) els.previewCard.hidden = true;
        if (els.previewCharCount) els.previewCharCount.hidden = true;
        if (els.previewEmpty) els.previewEmpty.hidden = false;
        return;
    }

    if (els.previewCard) els.previewCard.hidden = false;
    if (els.previewCharCount) els.previewCharCount.hidden = false;
    if (els.previewEmpty) els.previewEmpty.hidden = true;

    if (!checked.some((ch) => Number(ch.id) === Number(state.previewChannelId))) {
        state.previewChannelId = Number(checked[0].id);
    }

    const platformCounts = {};
    for (const ch of checked) {
        platformCounts[ch.platform] = (platformCounts[ch.platform] || 0) + 1;
    }

    const tabs = checked.map((ch) => {
        const cfg = PLATFORM_LIMITS[ch.platform] || { label: ch.platform };
        const isSelected = Number(ch.id) === Number(state.previewChannelId);
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.setAttribute('role', 'tab');
        btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
        btn.className = isSelected ? 'btn btn--ghost is-active' : 'btn btn--ghost';
        btn.dataset.previewChannelId = String(ch.id);
        btn.dataset.previewPlatform = ch.platform;
        btn.textContent = platformCounts[ch.platform] > 1
            ? `${cfg.label} (${ch.account_handle || ch.account_name})`
            : cfg.label;
        btn.addEventListener('click', () => {
            state.previewChannelId = Number(ch.id);
            state.previewPlatform = ch.platform;
            syncPreviewTabs();
            updatePlatformPreview();
        });
        return btn;
    });

    els.previewTabs.replaceChildren(...tabs);
}

function getPlatformRule(platform) {
    const serverRule = state.platforms?.[platform];
    const fallback = PLATFORM_LIMITS[platform] || { label: platform, limit: 2200, handle: platform, placeholder: 'Media' };
    if (!serverRule) {
        return { ...fallback, char_limit: fallback.limit, max_images: 10, supports_video: true };
    }
    return {
        ...fallback,
        ...serverRule,
        limit: Number(serverRule.char_limit ?? fallback.limit),
    };
}

function renderComposerWarnings() {
    if (!els.composerWarnings) return;
    const checked = getCheckedChannels();
    const baseCaption = String(els.form.querySelector('textarea[name="base_caption"]')?.value || '');
    const imageCount = state.composerMedia.filter((m) => m.media_type !== 'video').length;
    const videoCount = state.composerMedia.filter((m) => m.media_type === 'video').length;
    const warnings = [];

    for (const ch of checked) {
        const rule = getPlatformRule(ch.platform);
        const override = String(state.customCaptions[ch.id] || '').trim();
        const effective = override !== '' ? override : baseCaption.trim();
        if (effective.length > rule.limit) {
            warnings.push(`${rule.label}: caption exceeds ${rule.limit} characters (${effective.length}/${rule.limit}).`);
        }
        if (videoCount > 0 && !rule.supports_video) {
            warnings.push(`${rule.label}: video attachments are not supported.`);
        }
        if (imageCount > (rule.max_images ?? 10)) {
            warnings.push(`${rule.label}: supports at most ${rule.max_images} images (selected ${imageCount}).`);
        }
    }

    if (warnings.length === 0) {
        els.composerWarnings.hidden = true;
        els.composerWarnings.replaceChildren();
        return;
    }

    els.composerWarnings.hidden = false;
    els.composerWarnings.replaceChildren(
        ...warnings.map((msg) => {
            const p = document.createElement('div');
            p.textContent = msg;
            return p;
        })
    );
}

function renderChannelCaptionTabs() {
    if (!els.channelCaptionTabs) return;
    const checked = getCheckedChannels();
    const baseTextarea = els.form.querySelector('textarea[name="base_caption"]');
    const customTextarea = els.channelCustomCaption;

    if (state.activeCaptionChannelId !== null && !checked.some((ch) => Number(ch.id) === Number(state.activeCaptionChannelId))) {
        state.activeCaptionChannelId = null;
    }

    const tabs = [];
    const makeTab = (id, label, isActive) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.setAttribute('role', 'tab');
        btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        btn.className = isActive ? 'btn btn--ghost is-active' : 'btn btn--ghost';
        btn.textContent = label;
        btn.addEventListener('click', () => {
            state.activeCaptionChannelId = id;
            if (id !== null) {
                state.previewChannelId = id;
                const ch = checked.find((c) => Number(c.id) === Number(id));
                if (ch) state.previewPlatform = ch.platform;
                syncPreviewTabs();
            }
            renderChannelCaptionTabs();
            updatePlatformPreview();
        });
        return btn;
    };

    tabs.push(makeTab(null, 'Shared Draft', state.activeCaptionChannelId === null));
    for (const ch of checked) {
        const rule = getPlatformRule(ch.platform);
        const hasCustom = Boolean(String(state.customCaptions[ch.id] || '').trim());
        const lbl = hasCustom ? `${rule.label} •` : rule.label;
        tabs.push(makeTab(Number(ch.id), lbl, Number(state.activeCaptionChannelId) === Number(ch.id)));
    }

    els.channelCaptionTabs.replaceChildren(...tabs);

    if (baseTextarea && customTextarea) {
        if (state.activeCaptionChannelId === null) {
            baseTextarea.hidden = false;
            customTextarea.hidden = true;
        } else {
            baseTextarea.hidden = true;
            customTextarea.hidden = false;
            customTextarea.value = state.customCaptions[state.activeCaptionChannelId] || '';
            const ch = checked.find((c) => Number(c.id) === Number(state.activeCaptionChannelId));
            const rule = getPlatformRule(ch?.platform || 'instagram');
            customTextarea.placeholder = `Custom ${rule.label} version (leave blank to use Shared Draft)...`;
        }
    }
}

function updatePlatformPreview() {
    const checked = getCheckedChannels();
    renderComposerWarnings();
    if (checked.length === 0) {
        return;
    }
    const activeChannel = checked.find((ch) => Number(ch.id) === Number(state.previewChannelId)) || checked[0];
    state.previewChannelId = Number(activeChannel.id);
    state.previewPlatform = activeChannel.platform;

    const fd = new FormData(els.form);
    const baseCaption = String(fd.get('base_caption') || '');
    const customCaption = String(state.customCaptions[activeChannel.id] || '').trim();
    const caption = customCaption !== '' ? customCaption : baseCaption;
    const hashtags = String(fd.get('hashtags') || '');
    const firstComment = String(fd.get('first_comment') || '');
    const cfg = getPlatformRule(state.previewPlatform);

    els.previewCard.className = `preview-card preview-card--${state.previewPlatform}`;
    els.previewHandle.textContent = activeChannel.account_handle || activeChannel.account_name || cfg.handle;
    els.previewMediaPlaceholder.textContent = cfg.placeholder;
    els.previewCaption.textContent = caption || 'Your caption preview appears here...';
    els.previewHashtags.textContent = hashtags;
    els.previewFormat.textContent = String(fd.get('format_type') || 'feed');

    const combinedLen = (caption + (hashtags ? ' ' + hashtags : '')).length;
    els.previewCharCount.textContent = `${combinedLen} / ${cfg.limit}`;
    els.previewCharCount.classList.toggle('badge--danger', combinedLen > cfg.limit);

    if (firstComment && (state.previewPlatform === 'instagram' || state.previewPlatform === 'linkedin')) {
        els.previewFirstComment.textContent = `First comment: ${firstComment}`;
        els.previewFirstComment.hidden = false;
    } else {
        els.previewFirstComment.hidden = true;
    }
}

function renderChannels(selectedIds = null, lockedIds = []) {
    const selectedSet = selectedIds ? new Set(selectedIds.map(Number)) : null;
    const lockedSet = new Set(lockedIds.map(Number));
    const items = state.channels.map((ch) => {
        const cid = Number(ch.id);
        const label = document.createElement('label');
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'channel_ids';
        cb.value = String(cid);
        cb.checked = selectedSet ? selectedSet.has(cid) : true;
        if (lockedSet.has(cid)) {
            cb.checked = true;
            cb.disabled = true;
            const hiddenInput = document.createElement('input');
            hiddenInput.type = 'hidden';
            hiddenInput.name = 'channel_ids';
            hiddenInput.value = String(cid);
            label.append(hiddenInput);
        }
        cb.addEventListener('change', () => {
            renderChannelCaptionTabs();
            syncPreviewTabs();
            updatePlatformPreview();
        });
        const suffix = lockedSet.has(cid) ? ' ✓ published' : '';
        label.append(cb, ` ${ch.platform} (${ch.account_handle || ch.account_name})${suffix}`);
        return label;
    });
    els.channelList.replaceChildren(...items);
    renderChannelCaptionTabs();
    syncPreviewTabs();
    updatePlatformPreview();
}

function renderComposerMedia() {
    const thumbs = state.composerMedia.map((asset, idx) => {
        const wrap = document.createElement('div');
        wrap.className = 'media-thumb';

        if (asset.media_type === 'video') {
            const vidThumb = document.createElement('img');
            vidThumb.src = asset.cover_image_path || '';
            vidThumb.alt = asset.cover_image_path ? `Video cover ${idx + 1}` : `Video ${idx + 1}`;
            if (!asset.cover_image_path) {
                const badge = document.createElement('div');
                badge.className = 'badge';
                badge.textContent = 'VIDEO';
                wrap.append(badge);
            } else {
                wrap.append(vidThumb);
            }
        } else {
            const img = document.createElement('img');
            img.src = asset.file_path;
            img.alt = `Slide ${idx + 1}`;
            wrap.append(img);
        }

        const controls = document.createElement('div');
        controls.className = 'media-thumb__controls';

        const leftBtn = document.createElement('button');
        leftBtn.type = 'button';
        leftBtn.textContent = '←';
        leftBtn.disabled = idx === 0;
        leftBtn.addEventListener('click', () => {
            [state.composerMedia[idx - 1], state.composerMedia[idx]] = [state.composerMedia[idx], state.composerMedia[idx - 1]];
            renderComposerMedia();
        });

        const rightBtn = document.createElement('button');
        rightBtn.type = 'button';
        rightBtn.textContent = '→';
        rightBtn.disabled = idx === state.composerMedia.length - 1;
        rightBtn.addEventListener('click', () => {
            [state.composerMedia[idx + 1], state.composerMedia[idx]] = [state.composerMedia[idx], state.composerMedia[idx + 1]];
            renderComposerMedia();
        });

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.textContent = '×';
        delBtn.addEventListener('click', async () => {
            await api.deleteMedia(asset.id, state.activeWorkspaceId);
            state.composerMedia.splice(idx, 1);
            renderComposerMedia();
        });

        controls.append(leftBtn, rightBtn, delBtn);

        if (asset.media_type === 'video') {
            const coverBtn = document.createElement('button');
            coverBtn.type = 'button';
            coverBtn.textContent = 'Cover';
            coverBtn.addEventListener('click', () => {
                const picker = document.createElement('input');
                picker.type = 'file';
                picker.accept = 'image/jpeg,image/png,image/webp,image/gif';
                picker.addEventListener('change', async () => {
                    const file = picker.files?.[0];
                    if (!file) return;
                    const res = await api.uploadVideoCover(state.activeWorkspaceId, asset.id, file);
                    asset.cover_image_path = res.cover_image_path;
                    renderComposerMedia();
                });
                picker.click();
            });
            controls.append(coverBtn);
        }

        wrap.append(controls);
        return wrap;
    });

    els.composerMediaList.replaceChildren(...thumbs);

    if (state.composerMedia.length > 0) {
        const first = state.composerMedia[0];
        els.previewMediaPlaceholder.hidden = true;
        if (first.media_type === 'video') {
            els.previewImage.hidden = true;
            els.previewVideo.src = first.file_path;
            els.previewVideo.poster = first.cover_image_path || '';
            els.previewVideo.hidden = false;
        } else {
            els.previewVideo.hidden = true;
            els.previewImage.src = first.file_path;
            els.previewImage.hidden = false;
        }
        if (state.composerMedia.length > 1) {
            els.previewCarouselBadge.textContent = `1 / ${state.composerMedia.length}`;
            els.previewCarouselBadge.hidden = false;
        } else {
            els.previewCarouselBadge.hidden = true;
        }
    } else {
        els.previewImage.hidden = true;
        els.previewVideo.hidden = true;
        els.previewMediaPlaceholder.hidden = false;
        els.previewCarouselBadge.hidden = true;
    }
}

function renderLabelSelect() {
    if (!els.labelSelect) return;
    const options = [new Option('None / Custom', '')];
    for (const lbl of state.labels) {
        const opt = new Option(lbl.name, String(lbl.id));
        opt.dataset.color = lbl.color;
        options.push(opt);
    }
    els.labelSelect.replaceChildren(...options);
}

function renderQueueView() {
    const attentionPosts = state.posts.filter((p) => p.status === 'partial' || p.status === 'failed');
    if (els.queueAttentionBadge) {
        els.queueAttentionBadge.textContent = String(attentionPosts.length);
        els.queueAttentionBadge.hidden = attentionPosts.length === 0;
    }
    if (!els.queueView) return;

    const upcomingPosts = state.posts.filter((p) =>
        ['scheduled', 'pending_approval', 'approved'].includes(p.status)
    );

    const buildSection = (titleText, posts, emptyText) => {
        const section = document.createElement('div');
        section.className = 'queue-section';
        const h2 = document.createElement('h2');
        h2.textContent = `${titleText} (${posts.length})`;
        section.append(h2);

        if (posts.length === 0) {
            const p = document.createElement('p');
            p.className = 'sidebar__hint';
            p.textContent = emptyText;
            section.append(p);
            return section;
        }

        const list = document.createElement('div');
        list.className = 'queue-list';
        for (const post of posts) {
            list.append(createPostCard(post));
        }
        section.append(list);
        return section;
    };

    const toolbar = document.createElement('div');
    toolbar.className = 'calendar-toolbar';
    const h1 = document.createElement('h1');
    h1.textContent = 'Publishing Queue';
    toolbar.append(h1);

    els.queueView.replaceChildren(
        toolbar,
        buildSection('Needs Attention (Failed / Partial)', attentionPosts, 'No failed or partial posts.'),
        buildSection('Upcoming Scheduled', upcomingPosts, 'No upcoming scheduled posts.')
    );
}

function openComposerForCreate() {
    state.editingPostId = null;
    state.customCaptions = {};
    state.activeCaptionChannelId = null;
    state.composerMedia = [];
    els.form.reset();
    if (els.composerTitle) els.composerTitle.textContent = 'Compose Post';
    if (els.composerSubmitBtn) els.composerSubmitBtn.textContent = 'Schedule Post';
    renderComposerMedia();
    renderChannels();
    els.dialog.showModal();
}

function openComposerForEdit(post) {
    state.editingPostId = Number(post.id);
    state.customCaptions = {};
    state.activeCaptionChannelId = null;
    state.composerMedia = Array.isArray(post.media) ? [...post.media] : [];

    els.form.reset();
    if (els.composerTitle) els.composerTitle.textContent = 'Edit Post';
    if (els.composerSubmitBtn) els.composerSubmitBtn.textContent = 'Save Changes';

    const setVal = (name, val) => {
        const el = els.form.querySelector(`[name="${name}"]`);
        if (el) el.value = val ?? '';
    };
    setVal('title', post.title || '');
    setVal('base_caption', post.base_caption || '');
    setVal('hashtags', post.hashtags || '');
    setVal('label_id', post.label_id ? String(post.label_id) : '');
    setVal('label_name', post.label_name || '');
    setVal('label_color', post.label_color || '#6366f1');
    setVal('scheduled_local', post.scheduled_at ? utcSqlToLocalInput(post.scheduled_at, state.timeZone) : '');

    const firstTarget = (post.targets || [])[0] || {};
    setVal('format_type', firstTarget.format_type || 'feed');
    setVal('tagged_accounts', firstTarget.tagged_accounts || '');
    setVal('first_comment', firstTarget.first_comment || '');

    const selectedIds = [];
    const lockedIds = [];
    for (const t of post.targets || []) {
        const cid = Number(t.channel_id);
        selectedIds.push(cid);
        if (t.custom_caption) {
            state.customCaptions[cid] = t.custom_caption;
        }
        if (t.publish_status === 'published') {
            lockedIds.push(cid);
        }
    }

    renderComposerMedia();
    renderChannels(selectedIds.length > 0 ? selectedIds : null, lockedIds);
    els.dialog.showModal();
}

function renderAll() {
    renderDrafts();
    renderCalendar();
    renderQueueView();
    renderIgGrid();
    renderChannels();
}

function updateQueueButton(dueCount = 0) {
    if (!els.processQueueBtn) return;
    const count = Number(dueCount || 0);
    els.processQueueBtn.textContent = count > 0 ? `Process Queue (${count})` : 'Process Queue';
}

async function runQueue({ auto = false } = {}) {
    if (!els.processQueueBtn) return;
    if (auto && state.queueRunning) return;
    state.queueRunning = true;
    if (!auto) {
        els.processQueueBtn.disabled = true;
        els.processQueueBtn.textContent = 'Processing...';
    }
    try {
        const res = await api.processQueue(auto);
        const due = res.due_queue_count ?? 0;
        if (res.summary && res.summary.claimed > 0) {
            await loadWorkspace(state.activeWorkspaceId, { skipAutoQueue: true });
        }
        if (!auto && res.summary) {
            const { claimed, published, retried, failed } = res.summary;
            els.processQueueBtn.textContent = claimed === 0
                ? 'Queue Empty'
                : `Done: ${published} pub` + (retried ? `, ${retried} retry` : '') + (failed ? `, ${failed} fail` : '');
            setTimeout(() => updateQueueButton(due), 2500);
        } else {
            updateQueueButton(due);
        }
    } catch (err) {
        if (!auto) {
            alert(`Queue processing failed: ${err.message}`);
        }
        updateQueueButton(0);
    } finally {
        state.queueRunning = false;
        els.processQueueBtn.disabled = false;
    }
}

async function loadWorkspace(workspaceId, { skipAutoQueue = false } = {}) {
    const prevWorkspaceId = state.activeWorkspaceId;
    const data = await api.bootstrap(workspaceId);
    state.workspaces = data.workspaces;
    state.activeWorkspaceId = data.active_workspace_id;
    state.channels = data.channels;
    state.posts = data.posts;
    state.signatures = data.signatures || [];
    state.labels = data.labels || [];
    state.platforms = data.platforms || {};
    updateQueueButton(data.due_queue_count ?? 0);
    if (prevWorkspaceId !== null && Number(prevWorkspaceId) !== Number(state.activeWorkspaceId)) {
        state.composerMedia = [];
        renderComposerMedia();
    }
    renderSignaturesSelect();
    renderLabelSelect();

    const channelsLink = document.querySelector('a[href^="channels.php"]');
    if (channelsLink && state.activeWorkspaceId) {
        channelsLink.href = `channels.php?workspace_id=${encodeURIComponent(state.activeWorkspaceId)}`;
    }

    const activeWs = state.workspaces.find((w) => Number(w.id) === Number(state.activeWorkspaceId));
    state.timeZone = activeWs?.timezone || 'Africa/Johannesburg';
    els.workspaceTz.textContent = state.timeZone;

    els.workspaceSelect.replaceChildren(
        ...state.workspaces.map((w) => {
            const opt = document.createElement('option');
            opt.value = String(w.id);
            opt.textContent = w.name;
            opt.selected = Number(w.id) === Number(state.activeWorkspaceId);
            return opt;
        })
    );

    renderAll();
    if (state.activeView === 'analytics') {
        await loadAnalytics(state.activeWorkspaceId);
    }
    if (!skipAutoQueue && els.processQueueBtn) {
        runQueue({ auto: true }).catch(() => {});
    }
}

function renderSignaturesSelect() {
    const select = document.getElementById('signature-select');
    if (!select) return;
    select.innerHTML = '<option value="">Insert Signature...</option>';
    for (const sig of state.signatures) {
        const opt = document.createElement('option');
        opt.value = sig.content;
        opt.textContent = sig.name;
        select.append(opt);
    }
}

function bindEvents() {
    // Fallback when Invoker Commands (command/commandfor) are not natively supported
    if (!('commandForElement' in HTMLButtonElement.prototype)) {
        document.getElementById('open-composer-btn')?.addEventListener('click', () => {
            els.dialog.showModal();
        });
        document.getElementById('close-composer-btn')?.addEventListener('click', () => {
            els.dialog.close();
        });
    }

    document.getElementById('open-composer-btn')?.addEventListener('click', () => {
        syncPreviewTabs();
        updatePlatformPreview();
    });

    els.channelList?.addEventListener('change', () => {
        syncPreviewTabs();
        updatePlatformPreview();
    });

    attachDropZone(els.draftsTray, null);

    els.workspaceSelect.addEventListener('change', (e) => {
        loadWorkspace(Number(e.target.value));
    });

    els.processQueueBtn?.addEventListener('click', () => {
        runQueue({ auto: false });
    });

    document.getElementById('prev-period-btn').addEventListener('click', () => {
        if (state.calendarMode === 'month') {
            state.monthOffset -= 1;
        } else {
            state.weekOffset -= 1;
        }
        renderCalendar();
    });

    document.getElementById('today-period-btn')?.addEventListener('click', () => {
        if (state.calendarMode === 'month') {
            state.monthOffset = 0;
        } else {
            state.weekOffset = 0;
        }
        renderCalendar();
    });

    document.getElementById('next-period-btn').addEventListener('click', () => {
        if (state.calendarMode === 'month') {
            state.monthOffset += 1;
        } else {
            state.weekOffset += 1;
        }
        renderCalendar();
    });

    document.querySelectorAll('[data-cal-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-cal-mode]').forEach((b) => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            state.calendarMode = btn.dataset.calMode;
            renderCalendar();
        });
    });

    document.getElementById('close-reschedule-btn').addEventListener('click', () => {
        els.rescheduleDialog.close();
    });

    els.rescheduleForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const postId = Number(els.reschedulePostId.value);
        const localDt = els.rescheduleDt.value;
        const scheduledAt = localDt ? localInputToUtcSql(localDt, state.timeZone) : null;
        await api.reschedulePost({
            id: postId,
            scheduled_at: scheduledAt,
            status: scheduledAt ? 'scheduled' : 'unscheduled',
        });
        els.rescheduleDialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('reschedule-draft-btn').addEventListener('click', async () => {
        const postId = Number(els.reschedulePostId.value);
        await api.reschedulePost({ id: postId, scheduled_at: null, status: 'unscheduled' });
        els.rescheduleDialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('reschedule-delete-btn').addEventListener('click', async () => {
        const postId = Number(els.reschedulePostId.value);
        if (!window.confirm('Delete this post permanently?')) return;
        await api.deletePost(postId);
        els.rescheduleDialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('submit-approval-btn').addEventListener('click', async () => {
        const postId = Number(els.reschedulePostId.value);
        const res = await api.submitApproval(postId);
        const fullUrl = new URL(res.review_url, window.location.href).href;
        els.approvalLinkInput.value = fullUrl;
        els.approvalLinkBox.hidden = false;
        await loadWorkspace(state.activeWorkspaceId);
    });

    els.approvePostBtn?.addEventListener('click', async () => {
        const postId = Number(els.reschedulePostId.value);
        await api.approvePost(postId);
        els.rescheduleDialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    });

    els.rejectPostBtn?.addEventListener('click', async () => {
        const postId = Number(els.reschedulePostId.value);
        const comment = window.prompt('Revision notes (optional):') || '';
        await api.rejectPost(postId, comment);
        els.rescheduleDialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('open-composer-btn')?.addEventListener('click', () => {
        openComposerForCreate();
    });

    document.getElementById('reschedule-edit-full-btn')?.addEventListener('click', () => {
        const postId = Number(els.reschedulePostId.value);
        const post = state.posts.find((p) => Number(p.id) === postId);
        els.rescheduleDialog.close();
        if (post) {
            openComposerForEdit(post);
        }
    });

    els.labelSelect?.addEventListener('change', (e) => {
        const opt = e.target.selectedOptions[0];
        const nameInput = els.form.querySelector('input[name="label_name"]');
        const colorInput = els.form.querySelector('input[name="label_color"]');
        if (e.target.value && opt) {
            if (nameInput) nameInput.value = opt.textContent;
            if (colorInput && opt.dataset.color) colorInput.value = opt.dataset.color;
        } else if (nameInput) {
            nameInput.value = '';
        }
    });

    els.channelCustomCaption?.addEventListener('input', (e) => {
        if (state.activeCaptionChannelId !== null) {
            state.customCaptions[state.activeCaptionChannelId] = e.target.value;
            renderChannelCaptionTabs();
            updatePlatformPreview();
        }
    });

    document.querySelectorAll('[data-view]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-view]').forEach((b) => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            const view = btn.dataset.view;
            state.activeView = view;
            els.calendarView.hidden = view !== 'calendar';
            if (els.queueView) els.queueView.hidden = view !== 'queue';
            els.igGridView.hidden = view !== 'ig-grid';
            if (els.analyticsView) {
                els.analyticsView.hidden = view !== 'analytics';
            }
            if (view === 'analytics' && state.activeWorkspaceId) {
                loadAnalytics(state.activeWorkspaceId);
            }
        });
    });

    // Live preview updates
    els.form.addEventListener('input', updatePlatformPreview);
    updatePlatformPreview();

    els.mediaUploadInput?.addEventListener('change', async (e) => {
        const files = Array.from(e.target.files || []);
        for (const file of files) {
            try {
                const res = await api.uploadMedia(state.activeWorkspaceId, file);
                if (res.asset) {
                    state.composerMedia.push(res.asset);
                }
            } catch (err) {
                alert(`Upload failed (${file.name}): ${err.message}`);
            }
        }
        e.target.value = '';
        renderComposerMedia();
    });

    document.getElementById('ai-suggest-btn')?.addEventListener('click', async () => {
        const captionEl = els.form.querySelector('textarea[name="base_caption"]');
        const tagsEl = els.form.querySelector('input[name="hashtags"]');
        const topic = captionEl.value.trim() || window.prompt('Enter a topic or product to write about:');
        if (!topic) return;
        try {
            const res = await api.aiSuggest(topic, state.previewPlatform);
            captionEl.value = res.caption || captionEl.value;
            if (res.hashtags) tagsEl.value = res.hashtags;
            updatePlatformPreview();
        } catch (err) {
            alert(`AI Assistant: ${err.message}`);
        }
    });

    document.getElementById('quick-idea-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const input = document.getElementById('quick-idea-input');
        const text = input?.value.trim() || '';
        if (!text || !state.activeWorkspaceId) return;
        await api.createPost({
            workspace_id: state.activeWorkspaceId,
            title: text.slice(0, 60),
            base_caption: text,
            hashtags: '',
            status: 'unscheduled',
        });
        input.value = '';
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('signature-select')?.addEventListener('change', (e) => {
        const content = e.target.value;
        if (!content) return;
        const captionEl = els.form.querySelector('textarea[name="base_caption"]');
        if (captionEl) {
            captionEl.value = captionEl.value.trim() ? `${captionEl.value.trim()}\n\n${content}` : content;
            updatePlatformPreview();
        }
        e.target.value = '';
    });

    document.getElementById('save-signature-btn')?.addEventListener('click', async () => {
        const caption = els.form.querySelector('textarea[name="base_caption"]')?.value.trim() || '';
        if (!caption) {
            alert('Write a caption or hashtag block first to save as a signature.');
            return;
        }
        const name = window.prompt('Signature name (e.g. Default CTA):');
        if (!name) return;
        await api.createSignature(state.activeWorkspaceId, name, caption);
        await loadWorkspace(state.activeWorkspaceId);
    });

    document.getElementById('queue-next-slot-btn')?.addEventListener('click', async () => {
        const checked = els.form.querySelector('input[name="channel_ids"]:checked');
        const channelId = checked ? Number(checked.value) : Number(state.channels[0]?.id || 0);
        if (!channelId) {
            alert('Select or connect a channel first.');
            return;
        }
        try {
            const res = await api.queueNextSlot(state.activeWorkspaceId, channelId);
            const dtInput = els.form.querySelector('input[name="scheduled_local"]');
            if (dtInput && res.scheduled_at_utc) {
                dtInput.value = utcSqlToLocalInput(res.scheduled_at_utc, state.timeZone);
            }
        } catch (err) {
            alert(err.message);
        }
    });

    async function submitPost(forceDraft = false) {
        const fd = new FormData(els.form);
        const channelIds = Array.from(new Set(fd.getAll('channel_ids').map(Number)));
        const localDt = fd.get('scheduled_local');
        const scheduledAt = !forceDraft && localDt ? localInputToUtcSql(localDt, state.timeZone) : null;

        const payload = {
            workspace_id: state.activeWorkspaceId,
            title: fd.get('title'),
            base_caption: fd.get('base_caption'),
            hashtags: fd.get('hashtags'),
            label_id: fd.get('label_id') ? Number(fd.get('label_id')) : null,
            label_name: fd.get('label_name'),
            label_color: fd.get('label_name') ? fd.get('label_color') : null,
            tagged_accounts: fd.get('tagged_accounts'),
            first_comment: fd.get('first_comment'),
            format_type: fd.get('format_type'),
            channel_ids: channelIds,
            custom_captions: state.customCaptions,
            media_ids: state.composerMedia.map((m) => m.id),
            scheduled_at: scheduledAt,
            status: scheduledAt ? 'scheduled' : 'draft',
        };

        try {
            if (state.editingPostId !== null) {
                await api.updatePost({ ...payload, id: state.editingPostId });
            } else {
                await api.createPost(payload);
            }
        } catch (err) {
            alert(err.message);
            return;
        }

        state.editingPostId = null;
        state.customCaptions = {};
        state.activeCaptionChannelId = null;
        els.form.reset();
        state.composerMedia = [];
        renderComposerMedia();
        renderChannels();
        els.dialog.close();
        await loadWorkspace(state.activeWorkspaceId);
    }

    els.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        await submitPost(false);
    });

    document.getElementById('save-draft-btn').addEventListener('click', async () => {
        await submitPost(true);
    });
}

(async () => {
    await ensureTemporal();
    bindEvents();
    await loadWorkspace();
})();
