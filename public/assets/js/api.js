const API_BASE = 'api.php';

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

async function request(action, options = {}) {
    const headers = {
        'Content-Type': 'application/json',
        ...(options.method === 'POST' ? { 'X-CSRF-Token': getCsrfToken() } : {}),
        ...(options.headers || {}),
    };

    const res = await fetch(`${API_BASE}?action=${encodeURIComponent(action)}`, {
        ...options,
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
        request(workspaceId ? `bootstrap&workspace_id=${workspaceId}` : 'bootstrap'),
    createPost: (payload) =>
        request('posts.create', { method: 'POST', body: JSON.stringify(payload) }),
    reschedulePost: (payload) =>
        request('posts.reschedule', { method: 'POST', body: JSON.stringify(payload) }),
    deletePost: (id) =>
        request('posts.delete', { method: 'POST', body: JSON.stringify({ id }) }),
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
    submitApproval: (id) =>
        request('posts.submit_approval', { method: 'POST', body: JSON.stringify({ id }) }),
    approvePost: (id, comment = '') =>
        request('posts.approve', { method: 'POST', body: JSON.stringify({ id, comment }) }),
    rejectPost: (id, comment = '') =>
        request('posts.reject', { method: 'POST', body: JSON.stringify({ id, comment }) }),
};
