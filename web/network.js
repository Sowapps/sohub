// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A browser can report that it is offline while the network works, for example when a VPN changes. Everything here
// waits for the network, so a wrong report used to freeze the whole app. Believe "online" at once, but check "offline"
// with the server first, and keep checking. Every other script keeps reading navigator.onLine and the usual events.
(() => {
    const native = Object.getOwnPropertyDescriptor(Navigator.prototype, 'onLine')?.get;
    if (!native) return;
    const reported = () => native.call(navigator);
    let reached = true, asking = false;
    try {
        Object.defineProperty(navigator, 'onLine', {configurable: true, get: () => reported() || reached});
    } catch { return; }

    async function ask() {
        if (asking || reported()) return;
        asking = true;
        let found = false;
        try {
            // Any response proves the path, including a sign-in redirect. Its content is never used.
            await fetch('/app/network.js', {method: 'HEAD', cache: 'no-store', credentials: 'same-origin',
                redirect: 'manual', signal: AbortSignal.timeout(4000)});
            found = true;
        } catch { /* No answer. */ }
        asking = false;
        if (reported() || found === reached) return;
        reached = found;
        window.dispatchEvent(new Event(found ? 'online' : 'offline'));
    }

    // Registered before every other listener. A report that proves wrong stays unnoticed.
    window.addEventListener('offline', event => {
        if (!event.isTrusted) return;
        event.stopImmediatePropagation();
        void ask();
    }, true);
    window.addEventListener('online', event => { if (event.isTrusted) reached = true; }, true);
    window.setInterval(() => { if (!document.hidden) void ask(); }, 5000);
    for (const name of ['pageshow', 'focus', 'pointerdown']) window.addEventListener(name, () => void ask(), {capture: true, passive: true});
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void ask(); });
    void ask();
})();
