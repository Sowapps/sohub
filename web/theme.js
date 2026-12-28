// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Apply before the first paint, independently of messaging permissions or network access.
(() => {
    const root = document.documentElement;
    const key = 'sohub.theme.v1/' + root.dataset.themeOwner;
    const system = matchMedia('(prefers-color-scheme: dark)');
    const chrome = document.querySelector('meta[name=theme-color]');
    let mode = 'system', temporary = false, appearance;

    function render() {
        const effective = mode === 'system' ? (system.matches ? 'dark' : 'light') : mode;
        root.dataset.mode = effective;
        chrome.content = getComputedStyle(root).backgroundColor;
        if (!appearance) return;
        for (const button of appearance.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', String(button.dataset.choice === mode));
            if (button.dataset.choice === effective) appearance.querySelector('span').textContent = button.textContent;
        }
        appearance.querySelector('[role=alert]').hidden = !temporary;
        appearance.hidden = false;
    }

    function restore() {
        try {
            const value = localStorage.getItem(key);
            mode = value === 'light' || value === 'dark' ? value : 'system';
        } catch { temporary = true; }
        render();
    }

    restore();
    system.addEventListener('change', () => { if (mode === 'system') render(); });
    addEventListener('storage', event => {
        if (!temporary && (event.key === key || event.key === null)) restore();
    });
    addEventListener('pageshow', event => { if (event.persisted && !temporary) restore(); });
    document.addEventListener('DOMContentLoaded', () => {
        appearance = document.querySelector('#appearance');
        if (!appearance) return;
        for (const button of appearance.querySelectorAll('button')) {
            button.addEventListener('click', () => {
                mode = button.dataset.choice;
                try {
                    localStorage.setItem(key, mode);
                    temporary = false;
                } catch { temporary = true; }
                render();
            });
        }
        render();
    });
})();
