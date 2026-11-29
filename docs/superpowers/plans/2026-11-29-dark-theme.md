# Dark Theme Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a system-aware dark theme and a persistent 2-state theme toggle button in `.topbar__actions` across the Social Media Planner web UI.

**Architecture:** Use `<meta name="color-scheme" content="light dark">` plus a minimal inline `<head>` script for FOUC-free `localStorage` restoration, map the `<meta>` state back to CSS `:root` `color-scheme` using `:has()`, and replace hardcoded light colors in `app.css` and JS chart/feedback helpers with semantic CSS custom properties powered by `light-dark()` and `@media (prefers-color-scheme: dark)` fallbacks. A small `theme.js` module handles toggling, `localStorage` persistence, and cross-tab `storage` synchronization.

**Tech Stack:** Vanilla CSS (`color-scheme`, `light-dark()`, `:has()`), Vanilla ES Modules (`public/assets/js/theme.js`), PHP 8.3 templates (`public/*.php`), Node.js `node:test` (`tests/theme.test.mjs`), PHP integration suite (`tests/run.php`).

**Spec:** `docs/superpowers/specs/2026-11-29-dark-theme-design.md`

## Global Constraints

- Base `:root` `color-scheme` MUST remain `light dark` (never hardcode `light` or `dark` as the root default).
- Stored override key in `localStorage` is `"color-scheme"` with values `"light"` or `"dark"`; system default removes the stored key.
- Divergence from system preference is checked **only** when the user toggles: NEVER delete the stored `localStorage` value when `matchMedia("(prefers-color-scheme: dark)")` changes to match it.
- Wrap `localStorage` reads/writes in `try ... catch` so blocked storage never breaks theme application or throws uncaught errors.
- Support cross-tab synchronization via `window` `storage` events.
- Maintain WCAG AA contrast (4.5:1 text, 3:1 UI boundaries/icons) in both light and dark themes.

## Review Focus

- **Blocked `localStorage`:** Private browsing or disabled site data throws on `localStorage.getItem`/`setItem`/`removeItem` — inline FOUC script and `theme.js` must still apply the theme to `<meta name="color-scheme">` without crashing.
- **OS auto-switch while pinned:** User on OS light toggles to `"dark"`, OS switches to dark at sunset, then back to light at sunrise — the app must stay `"dark"` throughout.
- **Cross-tab sync:** Toggling theme in one tab immediately updates `<meta name="color-scheme">` in another open tab via the `storage` event.
- **JS-rendered colors:** SVG gridlines/labels/point-strokes in `public/assets/js/analytics.js` and inline feedback colors in `users.js` / `brands.js` must use CSS variables rather than hardcoded light-mode hex values.
- **Standalone & dual-head pages:** `login.php`, `install.php`, and both `<head>` blocks in `review.php` (error view and review view) must include `<meta name="color-scheme">` and the FOUC script so they don't flash white in dark mode.

---

### Task 1: Theme Toggle Logic & Unit Tests

**Files:**
- Create: `public/assets/js/theme.js`
- Test: `tests/theme.test.mjs`

**Interfaces:**
- Produces in `public/assets/js/theme.js`:
  - `STORAGE_KEY = 'color-scheme'`
  - `computeNextScheme(storedScheme: 'light' | 'dark' | null, systemIsDark: boolean): 'light' | 'dark' | null`
  - `applyScheme(doc: Document, scheme: 'light' | 'dark' | null): 'light' | 'dark' | 'light dark'`
  - `initThemeToggle(win?: Window, doc?: Document): () => void` (returns cleanup function)

- [ ] **Step 1: Write the failing unit tests in `tests/theme.test.mjs`**

```javascript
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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node --test tests/theme.test.mjs`
Expected: FAIL with `ERR_MODULE_NOT_FOUND` for `../public/assets/js/theme.js`.

- [ ] **Step 3: Implement `public/assets/js/theme.js`**

Export `STORAGE_KEY`, `computeNextScheme`, `applyScheme`, and `initThemeToggle`, and auto-run `initThemeToggle(window, document)` only when `typeof window !== 'undefined' && typeof document !== 'undefined'`.
- `computeNextScheme(storedScheme, systemIsDark)` determines `renderedDark = storedScheme ? storedScheme === 'dark' : systemIsDark`, sets `target = renderedDark ? 'light' : 'dark'`, and returns `null` if `target === (systemIsDark ? 'dark' : 'light')`, else `target`.
- `initThemeToggle` tracks an in-memory fallback `currentScheme` when `localStorage` throws, binds `#theme-toggle-btn` `click`, and binds `window` `storage` event for `key === STORAGE_KEY` (or `key === null` for `localStorage.clear()`).

- [ ] **Step 4: Run test to verify it passes**

Run: `node --test tests/theme.test.mjs`
Expected: PASS (all 6 tests pass).

- [ ] **Step 5: Commit**

```bash
git add public/assets/js/theme.js tests/theme.test.mjs
git commit -m "feat: add theme toggle logic and unit tests"
```

---

### Task 2: CSS Theme Tokens & JS Color Tokenization

**Files:**
- Modify: `public/assets/css/app.css`
- Modify: `public/assets/js/analytics.js:40,74-86,199,208,221`
- Modify: `public/assets/js/users.js:9`
- Modify: `public/assets/js/brands.js:10`

**Interfaces:**
- Consumes: `<meta name="color-scheme" content="light|dark|light dark">` in `<head>`, `#theme-toggle-btn` with `.theme-toggle__to-dark` and `.theme-toggle__to-light` child spans.
- Produces: Semantic CSS variables on `:root` (`--bg`, `--surface`, `--surface-subtle`, `--surface-muted`, `--surface-hover`, `--surface-active`, `--border`, `--grid-line`, `--text`, `--muted`, `--primary`, `--primary-hover`, `--primary-tint`, `--danger`, `--danger-bg`, `--danger-text`, `--success`, `--success-bg`, `--success-text`, `--warning-bg`, `--warning-text`, `--badge-bg`, `--badge-text`, `--shadow-sm`, `--shadow-md`, `--shadow-lg`, `--backdrop`, `--scrollbar-track`, `--scrollbar-thumb`).

- [ ] **Step 1: Update `:root` and color tokens in `public/assets/css/app.css`**

In `public/assets/css/app.css`:
1. Set `color-scheme: light dark;` on `:root` and map `<meta name="color-scheme">` overrides:
   - `:root:has(> head > meta[name="color-scheme"][content="dark"]) { color-scheme: dark; }`
   - `:root:has(> head > meta[name="color-scheme"][content="light"]) { color-scheme: light; }`
2. Define raw `--*-light` and `--*-dark` tokens and semantic tokens using `light-dark(...)` inside `@supports (color: light-dark(white, black))`, plus `@media (prefers-color-scheme: dark)` fallback on `:root` for browsers without `light-dark()`.
3. Set `accent-color: var(--primary);` and `scrollbar-color: var(--scrollbar-thumb) var(--scrollbar-track);` on `:root`.
4. Replace all hardcoded hex/`rgba()` colors across `public/assets/css/app.css` (calendar cells, weekday headers, today highlight, drop targets, `.btn--ghost`, `.btn--danger`, `.badge`, `.status-pill`, `.post-chip`, `.modal-dialog`, `::backdrop`, `.ig-grid-card`, `.toast`, `.alert`, etc.) with the new semantic tokens.
5. Add `.theme-toggle` / `#theme-toggle-btn` icon-visibility rules combining `@media (prefers-color-scheme: dark)` and `:root:has(> head > meta[name="color-scheme"][content="..."])` so only the target-action icon/label is visible (`display: none` on the inactive one).

- [ ] **Step 2: Replace hardcoded light-mode colors in JS files**

Update:
- `public/assets/js/analytics.js`: replace `stroke="#e2e8f0"` with `stroke="var(--grid-line)"`, `fill="#64748b"` with `fill="var(--muted)"`, and `stroke="#fff"` with `stroke="var(--surface)"`.
- `public/assets/js/users.js`: replace `'#dc2626' : '#16a34a'` with `'var(--danger)' : 'var(--success)'`.
- `public/assets/js/brands.js`: replace `'#dc2626' : '#16a34a'` with `'var(--danger)' : 'var(--success)'`.

- [ ] **Step 3: Verify no stray hardcoded light surfaces remain and run tests**

Run: `grep -n "#fff\|#f[0-9a-fA-F]\{2,5\}\|#e2e" public/assets/css/app.css public/assets/js/*.js` (should only match the raw `--*-light` token definitions in `:root` and intentional white text on primary/danger/overlay buttons).
Run: `php tests/run.php && node --test tests/theme.test.mjs`
Expected: All PHP and JS tests pass.

- [ ] **Step 4: Commit**

```bash
git add public/assets/css/app.css public/assets/js/analytics.js public/assets/js/users.js public/assets/js/brands.js
git commit -m "feat: add dark theme CSS tokens and adapt JS chart/feedback colors"
```

---

### Task 3: Wire `<meta name="color-scheme">`, FOUC Script, and Toggle Button Across PHP Pages

**Files:**
- Modify: `public/index.php`
- Modify: `public/channels.php`
- Modify: `public/users.php`
- Modify: `public/update.php`
- Modify: `public/brands.php`
- Modify: `public/review.php` (both `<head>` blocks)
- Modify: `public/login.php`
- Modify: `public/install.php`

**Interfaces:**
- Consumes: `public/assets/js/theme.js` (`#theme-toggle-btn`, `meta[name="color-scheme"]`), `public/assets/css/app.css` (`.theme-toggle__to-dark`, `.theme-toggle__to-light`).

- [ ] **Step 1: Add `<meta name="color-scheme">` and inline FOUC script to all 9 `<head>` blocks**

Immediately before `<link rel="stylesheet" href="assets/css/app.css">` in `index.php`, `channels.php`, `users.php`, `update.php`, `brands.php`, `review.php` (both `<head>` blocks), `login.php`, and `install.php`, add:
```html
    <meta name="color-scheme" content="light dark">
    <script>
        try {
            const s = localStorage.getItem('color-scheme');
            if (s === 'light' || s === 'dark') {
                document.querySelector('meta[name="color-scheme"]').content = s;
            }
        } catch (e) {}
    </script>
```

- [ ] **Step 2: Add `#theme-toggle-btn` to `.topbar__actions` and load `theme.js`**

1. In `index.php`, `channels.php`, `users.php`, `update.php`, and `brands.php`, add the toggle button inside `.topbar__actions` (before Sign Out):
```html
            <button type="button" id="theme-toggle-btn" class="btn btn--ghost theme-toggle" aria-label="Toggle color theme" title="Toggle color theme">
                <span class="theme-toggle__to-dark" aria-hidden="true">🌙</span>
                <span class="theme-toggle__to-light" aria-hidden="true">☀️</span>
            </button>
```
2. Add `<script type="module" src="assets/js/theme.js"></script>` before `</body>` on all 8 PHP pages (`index.php`, `channels.php`, `users.php`, `update.php`, `brands.php`, `review.php`, `login.php`, `install.php`).

- [ ] **Step 3: Verify PHP syntax and run all tests**

Run: `for f in public/*.php; do php -l "$f" || exit 1; done && php tests/run.php && node --test tests/theme.test.mjs`
Expected: All PHP files report `No syntax errors detected`, and all PHP + JS tests pass.

- [ ] **Step 4: Commit**

```bash
git add public/index.php public/channels.php public/users.php public/update.php public/brands.php public/review.php public/login.php public/install.php
git commit -m "feat: wire theme meta, FOUC prevention, and toggle button across pages"
```
