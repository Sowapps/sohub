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

// The service can be away while the network works, for example during an update. The app says so once, only when it
// lasts, waits, and comes back by itself. No other script has to explain it.
const service = (() => {
    const copy = JSON.parse(document.body?.dataset.copy || '{}'), plain = window.fetch.bind(window);
    let away = 0, resumed = 0, kind = '', bar, timer;
    function show() {
        if (!away || Date.now()-away < 2500 || !navigator.onLine) return bar?.remove();
        bar ||= Object.assign(document.createElement('div'),{id:'serviceState'});
        bar.setAttribute('role','status');
        // A restart takes seconds. Beyond two minutes it is no longer an update.
        bar.textContent = kind === 'update' && Date.now()-away < 120000 ? copy.updating : copy.unreachable;
        if (!bar.isConnected) document.body.prepend(bar);
    }
    async function ask() {
        clearTimeout(timer);
        if (!away) return;
        try { await window.fetch('/app/network.js',{method:'HEAD',cache:'no-store',redirect:'manual',signal:AbortSignal.timeout(4000)}); }
        catch { /* Noted below, like any other call. */ }
        show();
        if (away) timer = setTimeout(ask,document.hidden ? 15000 : 1500);
    }
    function note(status) {
        // Only the gateway answers 502 or 504, when the application behind it is away. A 503 is an answer of the application.
        const down = !status ? 'lost' : status === 502 || status === 504 ? 'update' : '';
        if (down) {
            kind = down;
            if (!away) { away = Date.now(); timer = setTimeout(ask,1500); }
        } else if (away) {
            away = 0;
            clearTimeout(timer);
            bar?.remove();
            // Everything that waits for the network resumes at once: reads, drafts and messages.
            // Not more than once in ten seconds: a single address that keeps failing must not restart everything.
            if (Date.now()-resumed > 10000) { resumed = Date.now(); window.dispatchEvent(new Event('online')); }
        }
    }
    window.fetch = async (input, options) => {
        const own = String(input?.url || input).replace(location.origin,'').startsWith('/app/');
        try {
            const response = await plain(input,options);
            if (own) note(response.status);
            return response;
        } catch (error) {
            if (own && error instanceof TypeError && navigator.onLine) note(0);
            throw error;
        }
    };
    return {get away() { return !!away; }};
})();

// The account site has its own cookie on its own host, and only that host can move its end. Using the app asks it
// to, at most once an hour. It answers only for the sign-in this view came from.
(() => {
    const home = document.querySelector('header a.profile')?.href, view = document.body?.dataset.scope;
    if (!home || !view) return;
    const key = 'sohub.renewed.v1';
    let next = 0;
    async function renew() {
        if (document.hidden || !navigator.onLine || Date.now() < next) return;
        try {
            const [owner, at] = JSON.parse(localStorage.getItem(key)) || [];
            if (owner === view && Date.now()-at < 3600000) return;
        } catch { /* Unreadable: ask again. */ }
        next = Date.now()+60000;
        try {
            const answer = await fetch(new URL('/renew',home), {method: 'POST', body: view, credentials: 'include',
                cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(6000)});
            if (answer.ok) localStorage.setItem(key,JSON.stringify([view,Date.now()]));
        } catch { /* Refused or away. A later use tries again. */ }
    }
    window.setInterval(renew,120000);
    window.addEventListener('focus',renew);
    document.addEventListener('visibilitychange',renew);
    void renew();
})();

// The access ended. Say why, once, and give the only useful step. The server decides, never a guess.
async function accessEnded(copy, scope) {
    const link = document.createElement('a'), text = document.createElement('p'), box = document.createElement('div');
    box.className = 'end accessEnded';
    link.className = 'primary';
    link.href = '/app/';
    text.textContent = copy.checkingAccess;
    box.append(text,link);
    link.hidden = true;
    document.body.replaceChildren(box);
    const say = (words, action) => { text.textContent = words; link.textContent = action; link.hidden = false; };
    for (let pause = 1000;; pause = Math.min(pause*2,15000)) {
        try {
            const answer = await fetch('/app/',{headers:{'X-SoHub-View':scope,'X-SoHub-Check':'1'},cache:'no-store',redirect:'manual',signal:AbortSignal.timeout(6000)});
            // Signed in again in another tab: this page only has to be read again.
            if (answer.status === 403) {
                // Another view was opened since, or this one was really withdrawn. Only go back when there is a page to show.
                const page = await fetch('/app/',{cache:'no-store',redirect:'manual',signal:AbortSignal.timeout(6000)});
                let last = 0;
                try { last = Number(sessionStorage.getItem('sohub-reread')) || 0; sessionStorage.setItem('sohub-reread',String(Date.now())); } catch {}
                if (page.ok && Date.now()-last > 20000) return location.assign('/app/');
                if (page.status >= 500) throw new Error('away');
                return page.status === 401 ? say(copy.signedOut,copy.signInAgain) : say(copy.denied,copy.returnToHub);
            }
            if (answer.status === 401 || answer.type === 'opaqueredirect') return say(copy.signedOut,copy.signInAgain);
            if (answer.status < 500) return say(copy.denied,copy.returnToHub);
        } catch { /* Away for a moment. Ask again. */ }
        await new Promise(resolve => setTimeout(resolve,pause));
    }
}
