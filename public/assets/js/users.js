import { api } from './api.js';

const tbody = document.getElementById('users-tbody');
const form = document.getElementById('create-user-form');
const feedback = document.getElementById('user-feedback');

function showFeedback(msg, isError = false) {
    feedback.textContent = msg;
    feedback.style.color = isError ? 'var(--danger-text)' : 'var(--success-text)';
}

function renderUsers(users) {
    const rows = users.map((u) => {
        const tr = document.createElement('tr');

        const nameTd = document.createElement('td');
        nameTd.textContent = u.name;

        const emailTd = document.createElement('td');
        emailTd.textContent = u.email;

        const roleTd = document.createElement('td');
        const roleSelect = document.createElement('select');
        for (const r of ['admin', 'editor', 'creator', 'viewer']) {
            const opt = document.createElement('option');
            opt.value = r;
            opt.textContent = r;
            opt.selected = u.role === r;
            roleSelect.appendChild(opt);
        }
        roleSelect.addEventListener('change', async () => {
            try {
                await api.updateUser({ id: Number(u.id), role: roleSelect.value });
                showFeedback(`Updated role for ${u.email}.`);
            } catch (err) {
                showFeedback(err.message, true);
                await loadUsers();
            }
        });
        roleTd.appendChild(roleSelect);

        const statusTd = document.createElement('td');
        const active = Number(u.is_active) === 1;
        statusTd.textContent = active ? 'Active' : 'Disabled';

        const loginTd = document.createElement('td');
        loginTd.textContent = u.last_login_at || 'Never';

        const actionsTd = document.createElement('td');
        actionsTd.className = 'table-actions';

        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'btn btn--ghost';
        toggleBtn.textContent = active ? 'Disable' : 'Enable';
        toggleBtn.addEventListener('click', async () => {
            try {
                await api.updateUser({ id: Number(u.id), is_active: !active });
                await loadUsers();
                showFeedback(`Updated status for ${u.email}.`);
            } catch (err) {
                showFeedback(err.message, true);
            }
        });

        const pwBtn = document.createElement('button');
        pwBtn.type = 'button';
        pwBtn.className = 'btn btn--ghost';
        pwBtn.textContent = 'Reset PW';
        pwBtn.addEventListener('click', async () => {
            const nextPw = window.prompt(`Enter new password (min 8 chars) for ${u.email}:`);
            if (!nextPw) return;
            try {
                await api.updateUser({ id: Number(u.id), password: nextPw });
                showFeedback(`Password reset for ${u.email}.`);
            } catch (err) {
                showFeedback(err.message, true);
            }
        });

        actionsTd.append(toggleBtn, pwBtn);
        tr.append(nameTd, emailTd, roleTd, statusTd, loginTd, actionsTd);
        return tr;
    });

    tbody.replaceChildren(...rows);
}

async function loadUsers() {
    const data = await api.listUsers();
    renderUsers(data.users || []);
}

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(form);
    try {
        await api.createUser({
            name: fd.get('name'),
            email: fd.get('email'),
            role: fd.get('role'),
            password: fd.get('password'),
        });
        form.reset();
        showFeedback('User created.');
        await loadUsers();
    } catch (err) {
        showFeedback(err.message, true);
    }
});

loadUsers();
