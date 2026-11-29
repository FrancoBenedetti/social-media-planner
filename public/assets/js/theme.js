export const STORAGE_KEY = 'color-scheme';

/**
 * Compute the next stored color-scheme override given the current stored
 * value ('light' | 'dark' | null) and the current OS preference.
 * Returns null when the target matches the OS preference so the override is cleared.
 */
export function computeNextScheme(storedScheme, systemIsDark) {
    const renderedDark = storedScheme === 'dark' ? true : storedScheme === 'light' ? false : systemIsDark;
    const target = renderedDark ? 'light' : 'dark';
    const systemScheme = systemIsDark ? 'dark' : 'light';
    return target === systemScheme ? null : target;
}

/**
 * Apply the scheme ('light' | 'dark' | null) to <meta name="color-scheme">.
 */
export function applyScheme(doc, scheme) {
    const value = scheme === 'light' || scheme === 'dark' ? scheme : 'light dark';
    const meta = doc?.querySelector?.('meta[name="color-scheme"]');
    if (meta) {
        meta.content = value;
    }
    return value;
}

function readStoredScheme(win) {
    try {
        const val = win.localStorage?.getItem(STORAGE_KEY);
        return val === 'light' || val === 'dark' ? val : null;
    } catch {
        return null;
    }
}

function writeStoredScheme(win, scheme) {
    try {
        if (scheme === null) {
            win.localStorage?.removeItem(STORAGE_KEY);
        } else {
            win.localStorage?.setItem(STORAGE_KEY, scheme);
        }
    } catch {
        // Storage blocked: continue with in-memory theme state.
    }
}

/**
 * Wire #theme-toggle-btn and cross-tab storage synchronization.
 */
export function initThemeToggle(win, doc) {
    let currentScheme = readStoredScheme(win);
    applyScheme(doc, currentScheme);

    const btn = doc?.querySelector?.('#theme-toggle-btn');

    const onClick = () => {
        const systemIsDark = Boolean(win.matchMedia?.('(prefers-color-scheme: dark)')?.matches);
        const stored = readStoredScheme(win) ?? currentScheme;
        currentScheme = computeNextScheme(stored, systemIsDark);
        writeStoredScheme(win, currentScheme);
        applyScheme(doc, currentScheme);
    };

    const onStorage = (event) => {
        if (event.key !== STORAGE_KEY && event.key !== null) {
            return;
        }
        const next = event.newValue === 'light' || event.newValue === 'dark' ? event.newValue : null;
        currentScheme = next;
        applyScheme(doc, currentScheme);
    };

    btn?.addEventListener('click', onClick);
    win?.addEventListener?.('storage', onStorage);

    return () => {
        btn?.removeEventListener('click', onClick);
        win?.removeEventListener?.('storage', onStorage);
    };
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    initThemeToggle(window, document);
}
