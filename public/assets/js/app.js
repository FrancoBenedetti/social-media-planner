import { api } from './api.js';
import {
    ensureTemporal,
    formatUtcSqlTime,
    localInputToUtcSql,
    utcSqlToLocalDate,
} from './timezone.js';

const state = {
    workspaces: [],
    activeWorkspaceId: null,
    timeZone: 'Africa/Johannesburg',
    channels: [],
    posts: [],
    weekOffset: 0,
    activeView: 'calendar',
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
    dialog: document.getElementById('composer-dialog'),
    form: document.getElementById('composer-form'),
    channelList: document.getElementById('channel-checkboxes'),
    previewCaption: document.getElementById('preview-caption'),
    previewHashtags: document.getElementById('preview-hashtags'),
    previewFormat: document.getElementById('preview-format'),
};

function getWeekDates(offsetWeeks = 0) {
    const today = Temporal.Now.plainDateISO(state.timeZone);
    const monday = today.subtract({ days: today.dayOfWeek - 1 }).add({ weeks: offsetWeeks });
    return Array.from({ length: 7 }, (_, i) => monday.add({ days: i }));
}

function createPostCard(post) {
    const card = document.createElement('article');
    card.className = 'post-card';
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

    card.append(meta, caption);

    card.addEventListener('dragstart', (e) => {
        e.dataTransfer.setData('text/plain', String(post.id));
    });

    return card;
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

function renderCalendar() {
    const dates = getWeekDates(state.weekOffset);
    els.calendarRangeLabel.textContent = `${dates[0].toString()} to ${dates[6].toString()}`;

    const columns = dates.map((date) => {
        const dateStr = date.toString();
        const col = document.createElement('div');
        col.className = 'day-column';
        attachDropZone(col, dateStr);

        const header = document.createElement('div');
        header.className = 'day-column__header';
        header.textContent = date.toLocaleString(undefined, {
            weekday: 'short',
            month: 'short',
            day: 'numeric',
        });
        col.appendChild(header);

        const dayPosts = state.posts.filter(
            (p) => p.scheduled_at && utcSqlToLocalDate(p.scheduled_at, state.timeZone) === dateStr
        );
        col.append(...dayPosts.map(createPostCard));
        return col;
    });

    els.calendarGrid.replaceChildren(...columns);
}

function renderIgGrid() {
    const igPosts = state.posts.filter((p) =>
        (p.targets || []).some((t) => t.platform === 'instagram')
    );

    const tiles = igPosts.map((post) => {
        const tile = document.createElement('div');
        tile.className = 'ig-tile';

        const badge = document.createElement('span');
        badge.className = 'badge';
        badge.textContent = post.scheduled_at
            ? utcSqlToLocalDate(post.scheduled_at, state.timeZone)
            : post.status;

        const text = document.createElement('p');
        text.className = 'post-card__caption';
        text.textContent = post.base_caption;

        tile.append(badge, text);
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

    document.getElementById('prev-week-btn').addEventListener('click', () => {
        state.weekOffset -= 1;
        renderCalendar();
    });

    document.getElementById('next-week-btn').addEventListener('click', () => {
        state.weekOffset += 1;
        renderCalendar();
    });

    document.querySelectorAll('.view-toggle button').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.view-toggle button').forEach((b) => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            const view = btn.dataset.view;
            els.calendarView.hidden = view !== 'calendar';
            els.igGridView.hidden = view !== 'ig-grid';
        });
    });

    // Live preview updates
    els.form.addEventListener('input', () => {
        const fd = new FormData(els.form);
        els.previewCaption.textContent = fd.get('base_caption') || 'Your caption preview appears here...';
        els.previewHashtags.textContent = fd.get('hashtags') || '';
        els.previewFormat.textContent = fd.get('format_type') || 'feed';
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
            first_comment: fd.get('first_comment'),
            format_type: fd.get('format_type'),
            channel_ids: channelIds,
            scheduled_at: scheduledAt,
            status: scheduledAt ? 'scheduled' : 'draft',
        });

        els.form.reset();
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
