import { api } from './api.js';

const tbody = document.getElementById('brands-tbody');
const form = document.getElementById('create-brand-form');
const feedback = document.getElementById('brand-feedback');
const timezones = JSON.parse(document.getElementById('timezones-data').textContent || '[]');

function showFeedback(msg, isError = false) {
    feedback.textContent = msg;
    feedback.style.color = isError ? 'var(--danger-text)' : 'var(--success-text)';
}

function buildTimezoneSelect(selectedTz) {
    const select = document.createElement('select');
    for (const tz of timezones) {
        const opt = document.createElement('option');
        opt.value = tz;
        opt.textContent = tz;
        opt.selected = tz === selectedTz;
        select.appendChild(opt);
    }
    return select;
}

function renderBrands(workspaces) {
    const canDelete = workspaces.length > 1;
    const rows = workspaces.map((ws) => {
        const tr = document.createElement('tr');

        const idTd = document.createElement('td');
        idTd.textContent = String(ws.id);

        const nameTd = document.createElement('td');
        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.value = ws.name;
        nameInput.maxLength = 120;
        nameInput.required = true;
        nameInput.setAttribute('aria-label', `Brand name for ${ws.name}`);
        nameTd.appendChild(nameInput);

        const tzTd = document.createElement('td');
        const tzSelect = buildTimezoneSelect(ws.timezone);
        tzSelect.setAttribute('aria-label', `Timezone for ${ws.name}`);
        tzTd.appendChild(tzSelect);

        const actionsTd = document.createElement('td');
        actionsTd.className = 'table-actions';

        const saveBtn = document.createElement('button');
        saveBtn.type = 'button';
        saveBtn.className = 'btn btn--ghost';
        saveBtn.textContent = 'Save';
        saveBtn.addEventListener('click', async () => {
            try {
                await api.updateWorkspace({
                    id: Number(ws.id),
                    name: nameInput.value,
                    timezone: tzSelect.value,
                });
                showFeedback(`Saved "${nameInput.value.trim()}".`);
                await loadBrands();
            } catch (err) {
                showFeedback(err.message, true);
            }
        });

        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn--ghost';
        deleteBtn.textContent = 'Delete';
        deleteBtn.disabled = !canDelete;
        if (!canDelete) {
            deleteBtn.title = 'At least one brand is required.';
        }
        deleteBtn.addEventListener('click', async () => {
            const confirmed = window.confirm(
                `Delete brand "${ws.name}"? This will permanently delete all its posts, channels, and media.`
            );
            if (!confirmed) return;
            try {
                await api.deleteWorkspace(Number(ws.id));
                showFeedback(`Deleted "${ws.name}".`);
                await loadBrands();
            } catch (err) {
                showFeedback(err.message, true);
            }
        });

        actionsTd.append(saveBtn, deleteBtn);
        tr.append(idTd, nameTd, tzTd, actionsTd);
        return tr;
    });

    tbody.replaceChildren(...rows);
}

async function loadBrands() {
    const data = await api.listWorkspaces();
    renderBrands(data.workspaces || []);
}

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(form);
    const name = String(fd.get('name') || '').trim();
    const timezone = String(fd.get('timezone') || 'Africa/Johannesburg');
    try {
        await api.createWorkspace({ name, timezone });
        form.reset();
        const tzField = form.querySelector('select[name="timezone"]');
        if (tzField) tzField.value = 'Africa/Johannesburg';
        showFeedback(`Created brand "${name}".`);
        await loadBrands();
    } catch (err) {
        showFeedback(err.message, true);
    }
});

loadBrands();
