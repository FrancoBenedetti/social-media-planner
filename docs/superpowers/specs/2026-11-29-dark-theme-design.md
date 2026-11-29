# Dark Theme & Toggle Design

- **Intent & Why:** Support a dark theme across the Social Media Planner UI that respects the user's OS/browser color scheme by default and lets users override it via a toggle in the top bar.
- **Size:** Small change (CSS token refactoring, `<head>` metadata + FOUC script across 7 PHP templates, and a lightweight theme toggle script).
- **Goals:**
  - Seamless dark and light palettes with accessible contrast across all views (calendar, drafts sidebar, IG grid preview, analytics, modals, channels, users, review, login, install, update).
  - Zero flash of unthemed content (FOUC) on page load.
  - Native browser UI (scrollbars, form controls, `<dialog>` backdrops) adapts automatically via `color-scheme`.
- **Non-goals / Anti-goals:**
  - No server-side user preference storage in the database (stored in `localStorage` only).
  - No 3-state selector in the top bar; keep `.topbar__actions` compact.
  - Do not hardcode `color-scheme: light` or `color-scheme: dark` as the CSS default, and do not strip `localStorage` if the OS preference later changes to match it.
- **Approaches Considered:**
  1. **System-default + 2-state toggle button (Chosen):** Defaults to `light dark` (`prefers-color-scheme`), with a single button in `.topbar__actions` that toggles to the opposite of the currently rendered theme, persists overrides in `localStorage`, and clears the override when toggled back to match the OS. Keeps the top bar minimal while supporting automatic OS dark mode.
  2. **Explicit 3-state selector (`System` / `Light` / `Dark`):** More explicit state, but adds width/visual clutter to `.topbar__actions`.
  3. **Manual Light/Dark only:** Simpler, but ignores OS dark mode for new visitors.
- **Architecture & Key Decisions (our calls):**
  - **HTML `<head>`:** Add `<meta name="color-scheme" content="light dark">` and a minimal inline `<script>` immediately after it in `index.php`, `channels.php`, `users.php`, `update.php`, `review.php`, `login.php`, and `install.php` to apply any `localStorage.getItem('color-scheme')` before first paint.
  - **CSS (`public/assets/css/app.css`):** Set `color-scheme: light dark` on `:root` and map `<meta name="color-scheme">` overrides (`:root:has(> head > meta[name="color-scheme"][content="dark"])` and `content="light"`). Replace hardcoded light colors with semantic custom properties using `light-dark()` (with `@media (prefers-color-scheme: dark)` + `@supports` fallbacks where needed).
  - **Toggle UI & JS (`public/assets/js/theme.js`):** Add a compact theme toggle button in `.topbar__actions` (on `index.php`, `channels.php`, `users.php`, `update.php`) containing both sun/moon states in markup with CSS visibility driven by `:root` scheme + `prefers-color-scheme` so assistive tech and visual state stay accurate even without JS. Sync changes across tabs via `window` `storage` event.
