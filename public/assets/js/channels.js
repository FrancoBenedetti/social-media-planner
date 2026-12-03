const HINTS_STORAGE_KEY = 'smp:dismissed-hints';
const VALID_HINT_RE = /^[a-z0-9:-]+$/;

function readDismissedHints() {
    try {
        const raw = localStorage.getItem(HINTS_STORAGE_KEY);
        if (!raw) return new Set();
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) return new Set();
        return new Set(parsed.filter((id) => typeof id === 'string' && VALID_HINT_RE.test(id)));
    } catch {
        return new Set();
    }
}

function writeDismissedHints(set) {
    try {
        localStorage.setItem(HINTS_STORAGE_KEY, JSON.stringify([...set]));
    } catch {
        // Ignore storage errors (private mode / quota).
    }
}

function syncHintVisibility(hintId, dismissed) {
    const hint = document.querySelector(`.section-hint[data-hint-id="${hintId}"]`);
    const restoreBtn = document.querySelector(`.hint-restore-btn[data-hint-restore="${hintId}"]`);
    if (hint) hint.hidden = dismissed;
    if (restoreBtn) restoreBtn.hidden = !dismissed;
}

function initHints() {
    const dismissed = readDismissedHints();
    for (const id of dismissed) {
        syncHintVisibility(id, true);
    }
    const preStyle = document.getElementById('pre-dismiss-hints');
    if (preStyle) preStyle.remove();

    document.addEventListener('click', (event) => {
        const dismissBtn = event.target.closest('[data-hint-dismiss]');
        if (dismissBtn) {
            const id = dismissBtn.getAttribute('data-hint-dismiss');
            if (!id || !VALID_HINT_RE.test(id)) return;
            const next = readDismissedHints();
            next.add(id);
            writeDismissedHints(next);
            syncHintVisibility(id, true);
            const restoreBtn = document.querySelector(`.hint-restore-btn[data-hint-restore="${id}"]`);
            if (restoreBtn) restoreBtn.focus();
            return;
        }

        const restoreBtn = event.target.closest('[data-hint-restore]');
        if (restoreBtn) {
            const id = restoreBtn.getAttribute('data-hint-restore');
            if (!id || !VALID_HINT_RE.test(id)) return;
            const next = readDismissedHints();
            next.delete(id);
            writeDismissedHints(next);
            syncHintVisibility(id, false);
            const dismissTarget = document.querySelector(`.section-hint[data-hint-id="${id}"] .section-hint__dismiss`);
            if (dismissTarget) dismissTarget.focus();
        }
    });
}

function initTabs() {
    const tablist = document.querySelector('[role="tablist"]');
    if (!tablist) return;

    const tabs = [...tablist.querySelectorAll('[role="tab"][data-tab]')];
    const panels = new Map(
        [...document.querySelectorAll('[role="tabpanel"][data-tab-panel]')].map((p) => [
            p.getAttribute('data-tab-panel'),
            p,
        ])
    );

    function activateTab(tabName, { moveFocus = false, updateUrl = true } = {}) {
        tabs.forEach((tab) => {
            const isSelected = tab.getAttribute('data-tab') === tabName;
            tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tab.setAttribute('tabindex', isSelected ? '0' : '-1');
            tab.classList.toggle('is-active', isSelected);
            if (isSelected && moveFocus) {
                tab.focus();
            }
        });

        panels.forEach((panel, name) => {
            panel.hidden = name !== tabName;
        });

        const brandSelect = document.getElementById('workspace-select');
        if (brandSelect) {
            brandSelect.dataset.activeTab = tabName;
        }

        if (updateUrl) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', tabName);
            history.replaceState(null, '', url.toString());
        }
    }

    tablist.addEventListener('click', (event) => {
        const tab = event.target.closest('[role="tab"][data-tab]');
        if (!tab) return;
        activateTab(tab.getAttribute('data-tab'));
    });

    tablist.addEventListener('keydown', (event) => {
        const current = event.target.closest('[role="tab"][data-tab]');
        if (!current) return;
        const idx = tabs.indexOf(current);
        if (idx === -1) return;

        let nextIdx = null;
        if (event.key === 'ArrowRight') nextIdx = (idx + 1) % tabs.length;
        else if (event.key === 'ArrowLeft') nextIdx = (idx - 1 + tabs.length) % tabs.length;
        else if (event.key === 'Home') nextIdx = 0;
        else if (event.key === 'End') nextIdx = tabs.length - 1;

        if (nextIdx !== null) {
            event.preventDefault();
            activateTab(tabs[nextIdx].getAttribute('data-tab'), { moveFocus: true });
        }
    });
}

function initBrandSwitcher() {
    const brandSelect = document.getElementById('workspace-select');
    if (!brandSelect) return;

    brandSelect.addEventListener('change', () => {
        const tab = brandSelect.dataset.activeTab || 'channels';
        window.location.href = `channels.php?workspace_id=${encodeURIComponent(brandSelect.value)}&tab=${encodeURIComponent(tab)}`;
    });
}

initHints();
initTabs();
initBrandSwitcher();
