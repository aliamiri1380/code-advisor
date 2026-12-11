import { useEffect, useState } from 'preact/hooks';
import { Monitor } from 'lucide-preact';
import { SelectField } from './ui';

const storageKey = 'codeadvisor-theme';
const darkPreference = '(prefers-color-scheme: dark)';
const themeOptions = [['system', 'System'], ['light', 'Light'], ['dark', 'Dark']];

function readPreference() {
    try {
        const value = localStorage.getItem(storageKey);
        if (value === 'light' || value === 'dark') return value;
    } catch {
        // Storage can be unavailable; the current page can still change theme.
    }
    return 'system';
}

function applyTheme(preference, systemIsDark = matchMedia(darkPreference).matches) {
    document.documentElement.dataset.theme = preference === 'system'
        ? systemIsDark ? 'dark' : 'light' : preference;
}

export function ThemeSelect() {
    const [preference, setPreference] = useState(null);

    useEffect(() => {
        function syncStorage(event) {
            if (!event || event.key === storageKey || event.key === null) setPreference(readPreference());
        }
        syncStorage();
        window.addEventListener('storage', syncStorage);
        return () => window.removeEventListener('storage', syncStorage);
    }, []);

    useEffect(() => {
        if (preference === null) return;
        applyTheme(preference);
        if (preference !== 'system') return;
        const media = matchMedia(darkPreference);
        const syncSystem = (event) => applyTheme('system', event.matches);
        media.addEventListener('change', syncSystem);
        return () => media.removeEventListener('change', syncSystem);
    }, [preference]);

    function change(value) {
        if (value === null) return;
        try { localStorage.setItem(storageKey, value); } catch {}
        applyTheme(value);
        setPreference(value);
    }

    return <SelectField aria-label="Color theme" className="theme-select" value={preference ?? 'system'}
        onChange={change} options={themeOptions} leading={<Monitor size={14} aria-hidden="true" />} placeholder="System" />;
}
