const API_BASE = 'api.php';

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

async function request(action, options = {}) {
    const { query, headers: extraHeaders, ...fetchOptions } = options;
    const headers = {
        'Content-Type': 'application/json',
        ...(fetchOptions.method === 'POST' ? { 'X-CSRF-Token': getCsrfToken() } : {}),
        ...(extraHeaders || {}),
    };

    const params = new URLSearchParams({ action });
    if (query) {
        for (const [key, val] of Object.entries(query)) {
            if (val !== undefined && val !== null && val !== '') {
                params.set(key, String(val));
            }
        }
    }

    const res = await fetch(`${API_BASE}?${params.toString()}`, {
        ...fetchOptions,
        headers,
    });

    if (res.status === 401) {
        window.location.href = 'login.php';
        throw new Error('Authentication required');
    }

    const data = await res.json();
    if (!res.ok) {
        throw new Error(data.error || `HTTP ${res.status}`);
    }
    return data;
}

export const api = {
    bootstrap: (workspaceId) =>
        request('bootstrap', workspaceId ? { query: { workspace_id: workspaceId } } : {}),
    createPost: (payload) =>
        request('posts.create', { method: 'POST', body: JSON.stringify(payload) }),
    updatePost: (payload) =>
        request('posts.update', { method: 'POST', body: JSON.stringify(payload) }),
    retryPost: (id, workspaceId) =>
        request('posts.retry', { method: 'POST', body: JSON.stringify({ id, workspace_id: workspaceId }) }),
    reschedulePost: (payload) =>
        request('posts.reschedule', { method: 'POST', body: JSON.stringify(payload) }),
    deletePost: (id) =>
        request('posts.delete', { method: 'POST', body: JSON.stringify({ id }) }),
    createLabel: (workspaceId, name, color) =>
        request('labels.create', { method: 'POST', body: JSON.stringify({ workspace_id: workspaceId, name, color }) }),
    deleteLabel: (id, workspaceId) =>
        request('labels.delete', { method: 'POST', body: JSON.stringify({ id, workspace_id: workspaceId }) }),
    listUsers: () => request('users.list'),
    createUser: (payload) =>
        request('users.create', { method: 'POST', body: JSON.stringify(payload) }),
    updateUser: (payload) =>
        request('users.update', { method: 'POST', body: JSON.stringify(payload) }),
    uploadMedia: async (workspaceId, file) => {
        const fd = new FormData();
        fd.append('workspace_id', String(workspaceId));
        fd.append('file', file);
        const res = await fetch(`${API_BASE}?action=media.upload`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': getCsrfToken() },
            body: fd,
        });
        if (res.status === 401) {
            window.location.href = 'login.php';
            throw new Error('Authentication required');
        }
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.error || `HTTP ${res.status}`);
        }
        return data;
    },
    deleteMedia: (id, workspaceId) =>
        request('media.delete', { method: 'POST', body: JSON.stringify({ id, workspace_id: workspaceId }) }),
    uploadVideoCover: async (workspaceId, assetId, file) => {
        const fd = new FormData();
        fd.append('workspace_id', String(workspaceId));
        fd.append('asset_id', String(assetId));
        fd.append('file', file);
        const res = await fetch(`${API_BASE}?action=media.upload_cover`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': getCsrfToken() },
            body: fd,
        });
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.error || `HTTP ${res.status}`);
        }
        return data;
    },
    aiSuggest: (topic, platform, tone = 'engaging') =>
        request('ai.suggest', { method: 'POST', body: JSON.stringify({ topic, platform, tone }) }),
    submitApproval: (id) =>
        request('posts.submit_approval', { method: 'POST', body: JSON.stringify({ id }) }),
    approvePost: (id, comment = '') =>
        request('posts.approve', { method: 'POST', body: JSON.stringify({ id, comment }) }),
    rejectPost: (id, comment = '') =>
        request('posts.reject', { method: 'POST', body: JSON.stringify({ id, comment }) }),
    createSignature: (workspaceId, name, content) =>
        request('signatures.create', { method: 'POST', body: JSON.stringify({ workspace_id: workspaceId, name, content }) }),
    queueNextSlot: (workspaceId, channelId) =>
        request('posts.queue_next', { method: 'POST', body: JSON.stringify({ workspace_id: workspaceId, channel_id: channelId }) }),
    getAnalytics: async (workspaceId, days = 30, platform = 'all') => {
        const params = new URLSearchParams({
            action: 'analytics.summary',
            workspace_id: String(workspaceId),
            days: String(days),
            platform,
        });
        const res = await fetch(`${API_BASE}?${params.toString()}`);
        if (res.status === 401) {
            window.location.href = 'login.php';
            throw new Error('Authentication required');
        }
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.error || `HTTP ${res.status}`);
        }
        return data;
    },
    syncAnalytics: (workspaceId) =>
        request('analytics.sync', { method: 'POST', body: JSON.stringify({ workspace_id: workspaceId }) }),
    processQueue: (auto = false) =>
        request('queue.process', { method: 'POST', body: JSON.stringify({ auto }) }),
    listWorkspaces: () => request('workspaces.list'),
    createWorkspace: (payload) =>
        request('workspaces.create', { method: 'POST', body: JSON.stringify(payload) }),
    updateWorkspace: (payload) =>
        request('workspaces.update', { method: 'POST', body: JSON.stringify(payload) }),
    deleteWorkspace: (id) =>
        request('workspaces.delete', { method: 'POST', body: JSON.stringify({ id }) }),
    getAnalyticsCsvUrl: (workspaceId, days = 30, platform = 'all') => {
        const params = new URLSearchParams({
            action: 'analytics.export_csv',
            workspace_id: String(workspaceId),
            days: String(days),
            platform,
        });
        return `${API_BASE}?${params.toString()}`;
    },
};
