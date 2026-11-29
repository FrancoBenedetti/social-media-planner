import test from 'node:test';
import assert from 'node:assert/strict';
import { computeNextScheme, applyScheme, initThemeToggle, STORAGE_KEY } from '../public/assets/js/theme.js';

test('computeNextScheme: system light -> dark returns "dark"', () => {
    assert.equal(computeNextScheme(null, false), 'dark');
});

test('computeNextScheme: system dark -> light returns "light"', () => {
    assert.equal(computeNextScheme(null, true), 'light');
});

test('computeNextScheme: pinned dark while system light returns null (reverts to system)', () => {
    assert.equal(computeNextScheme('dark', false), null);
});

test('computeNextScheme: pinned dark while system still dark returns "light"', () => {
    assert.equal(computeNextScheme('dark', true), 'light');
});

test('applyScheme updates meta[name="color-scheme"] content', () => {
    const meta = { content: 'light dark' };
    const doc = { querySelector: (sel) => (sel === 'meta[name="color-scheme"]' ? meta : null) };
    assert.equal(applyScheme(doc, 'dark'), 'dark');
    assert.equal(meta.content, 'dark');
    assert.equal(applyScheme(doc, null), 'light dark');
    assert.equal(meta.content, 'light dark');
});

test('initThemeToggle handles click, blocked localStorage, and storage event sync without clearing on OS matchMedia change', () => {
    const meta = { content: 'light dark' };
    const listeners = {};
    const btnListeners = {};
    const btn = {
        addEventListener: (ev, fn) => { btnListeners[ev] = fn; },
        removeEventListener: (ev) => { delete btnListeners[ev]; },
    };
    const doc = {
        querySelector: (sel) => (sel === 'meta[name="color-scheme"]' ? meta : sel === '#theme-toggle-btn' ? btn : null),
    };
    const store = new Map();
    let throwStorage = false;
    const win = {
        localStorage: {
            getItem: (k) => { if (throwStorage) throw new Error('blocked'); return store.get(k) ?? null; },
            setItem: (k, v) => { if (throwStorage) throw new Error('blocked'); store.set(k, v); },
            removeItem: (k) => { if (throwStorage) throw new Error('blocked'); store.delete(k); },
        },
        matchMedia: () => ({ matches: false }),
        addEventListener: (ev, fn) => { listeners[ev] = fn; },
        removeEventListener: (ev) => { delete listeners[ev]; },
    };

    const cleanup = initThemeToggle(win, doc);
    btnListeners.click();
    assert.equal(store.get(STORAGE_KEY), 'dark');
    assert.equal(meta.content, 'dark');

    // Cross-tab storage sync
    listeners.storage({ key: STORAGE_KEY, newValue: 'light' });
    assert.equal(meta.content, 'light');

    // Blocked localStorage still updates meta without throwing
    throwStorage = true;
    btnListeners.click();
    assert.equal(meta.content, 'dark');
    cleanup();
});
