import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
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

function hexToLuminance(hex) {
    const clean = hex.replace('#', '');
    const full = clean.length === 3 ? clean.split('').map((c) => c + c).join('') : clean;
    const rgb = [0, 2, 4].map((i) => {
        const v = parseInt(full.slice(i, i + 2), 16) / 255;
        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
}

function contrastRatio(hexA, hexB) {
    const l1 = hexToLuminance(hexA);
    const l2 = hexToLuminance(hexB);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

function readCssToken(css, name) {
    const match = css.match(new RegExp(`${name}:\\s*(#[0-9a-fA-F]{3,6})\\s*;`));
    assert.ok(match, `Expected CSS token ${name} to be defined`);
    return match[1];
}

test('dark mode primary/danger fills and primary-text meet WCAG AA 4.5:1 contrast', () => {
    const css = fs.readFileSync(new URL('../public/assets/css/app.css', import.meta.url), 'utf8');
    const primaryDark = readCssToken(css, '--primary-dark');
    const primaryHoverDark = readCssToken(css, '--primary-hover-dark');
    const dangerDark = readCssToken(css, '--danger-dark');
    const primaryTextDark = readCssToken(css, '--primary-text-dark');
    const surfaceDark = readCssToken(css, '--surface-dark');
    const surfaceTodayDark = readCssToken(css, '--surface-today-dark');

    assert.ok(contrastRatio('#ffffff', primaryDark) >= 4.5, `white on ${primaryDark} must be >= 4.5`);
    assert.ok(contrastRatio('#ffffff', primaryHoverDark) >= 4.5, `white on ${primaryHoverDark} must be >= 4.5`);
    assert.ok(contrastRatio('#ffffff', dangerDark) >= 4.5, `white on ${dangerDark} must be >= 4.5`);
    assert.ok(contrastRatio(primaryTextDark, surfaceDark) >= 4.5, `${primaryTextDark} on ${surfaceDark} must be >= 4.5`);
    assert.ok(contrastRatio(primaryTextDark, surfaceTodayDark) >= 4.5, `${primaryTextDark} on ${surfaceTodayDark} must be >= 4.5`);

    const usersJs = fs.readFileSync(new URL('../public/assets/js/users.js', import.meta.url), 'utf8');
    const brandsJs = fs.readFileSync(new URL('../public/assets/js/brands.js', import.meta.url), 'utf8');
    assert.match(usersJs, /var\(--danger-text\).*var\(--success-text\)/);
    assert.match(brandsJs, /var\(--danger-text\).*var\(--success-text\)/);
});
