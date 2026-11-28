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
    instagram: { limit: 2200, handle: '@brand_ig', placeholder: 'Media Placeholder (1:1 / 4:5)' },
    linkedin: { limit: 3000, handle: 'Brand Page · LinkedIn', placeholder: 'Media Placeholder (1.91:1)' },
    x: { limit: 280, handle: '@brand_x', placeholder: 'Media Placeholder (16:9)' },
    tiktok: { limit: 2200, handle: '@brand_tiktok', placeholder: 'Vertical Video / Cover (9:16)' },
    bluesky: { limit: 300, handle: '@brand.bsky.social', placeholder: 'Media Placeholder (16:9)' },
    mastodon: { limit: 500, handle: '@brand@mastodon.social', placeholder: 'Media Placeholder' },
    discord: { limit: 2000, handle: '#announcements · Discord', placeholder: 'Embed Image' },
    telegram: { limit: 4096, handle: '@channel · Telegram', placeholder: 'Photo / Message' },
};

const state = {
    workspaces: [],
    activeWorkspaceId: null,
    timeZone: 'Africa/Johannesburg',
    channels: [],
    posts: [],
    signatures: [],
    calendarMode: 'week',
    weekOffset: 0,
    monthOffset: 0,
    activeView: 'calendar',
    previewPlatform: 'instagram',
    composerMedia: [],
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
    igGridView: document.getElementById('ig-grid-view'),
    analyticsView: document.getElementById('analytics-view'),
    dialog: document.getElementById('composer-dialog'),
    form: document.getElementById('composer-form'),
    channelList: document.getElementById('channel-checkboxes'),
    previewCaption: document.getElementById('preview-caption'),
    previewHashtags: document.getElementById('preview-hashtags'),
    previewFormat: document.getElementById('preview-format'),
    previewHandle: document.getElementById('preview-handle'),
    previewCharCount: document.getElementById('preview-char-count'),
    previewCard: document.getElementById('preview-card'),
    previewFirstComment: document.getElementById('preview-first-comment'),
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
    card.className = post.status === 'pending_approval' ? 'post-card post-card--pending' : 'post-card';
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

    const actions = document.createElement('div');
    actions.className = 'post-card__actions';
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'post-card__edit-btn';
    editBtn.textContent = 'Move / Edit';
    editBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        openRescheduleModal(post);
    });
    actions.append(editBtn);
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

function renderChannels() {
    const items = state.channels.map((ch) => {
        const label = document.createElement('label');
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'channel_ids';
        cb.value = String(ch.id);
        cb.checked = true;
        label.append(cb, ` ${ch.platform} (${ch.account_handle || ch.account_name})`);
        return label;
    });
    els.channelList.replaceChildren(...items);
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

function renderAll() {
    renderDrafts();
    renderCalendar();
    renderIgGrid();
    renderChannels();
}

async function loadWorkspace(workspaceId) {
    const data = await api.bootstrap(workspaceId);
    state.workspaces = data.workspaces;
    state.activeWorkspaceId = data.active_workspace_id;
    state.channels = data.channels;
    state.posts = data.posts;
    state.signatures = data.signatures || [];
    renderSignaturesSelect();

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

    attachDropZone(els.draftsTray, null);

    els.workspaceSelect.addEventListener('change', (e) => {
        loadWorkspace(Number(e.target.value));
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

    document.querySelectorAll('[data-preview-platform]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-preview-platform]').forEach((b) => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            state.previewPlatform = btn.dataset.previewPlatform;
            updatePlatformPreview();
        });
    });

    function updatePlatformPreview() {
        const fd = new FormData(els.form);
        const caption = String(fd.get('base_caption') || '');
        const hashtags = String(fd.get('hashtags') || '');
        const firstComment = String(fd.get('first_comment') || '');
        const cfg = PLATFORM_LIMITS[state.previewPlatform] || PLATFORM_LIMITS.instagram;

        els.previewCard.className = `preview-card preview-card--${state.previewPlatform}`;
        els.previewHandle.textContent = cfg.handle;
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

    document.querySelectorAll('[data-view]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-view]').forEach((b) => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            const view = btn.dataset.view;
            state.activeView = view;
            els.calendarView.hidden = view !== 'calendar';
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
        const channelIds = fd.getAll('channel_ids').map(Number);
        const localDt = fd.get('scheduled_local');
        const scheduledAt = !forceDraft && localDt ? localInputToUtcSql(localDt, state.timeZone) : null;

        await api.createPost({
            workspace_id: state.activeWorkspaceId,
            title: fd.get('title'),
            base_caption: fd.get('base_caption'),
            hashtags: fd.get('hashtags'),
            label_name: fd.get('label_name'),
            label_color: fd.get('label_name') ? fd.get('label_color') : null,
            tagged_accounts: fd.get('tagged_accounts'),
            first_comment: fd.get('first_comment'),
            format_type: fd.get('format_type'),
            channel_ids: channelIds,
            media_ids: state.composerMedia.map((m) => m.id),
            scheduled_at: scheduledAt,
            status: scheduledAt ? 'scheduled' : 'draft',
        });

        els.form.reset();
        state.composerMedia = [];
        renderComposerMedia();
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
