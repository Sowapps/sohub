// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    // Keep an introduction across same-tab navigation to settings. An old dictation key, a
    // standalone display or an Android browser alone says nothing about the installed APK.
    const key = 'sohub.device.launch';
    let native = phone.introduction;
    try {
        const previous = sessionStorage.getItem(key);
        sessionStorage.removeItem(key);
        if (previous && !phone.introduced && (document.referrer.startsWith(location.origin+'/')
            || performance.getEntriesByType('navigation')[0]?.type === 'reload')) {
            const saved = JSON.parse(previous);
            if (saved.scope === scope) native = saved.native;
        }
        if (native) sessionStorage.setItem(key,JSON.stringify({scope,native}));
    } catch { /* Without tab storage only this page has the introduction. */ }

    const standalone = matchMedia('(display-mode:standalone),(display-mode:fullscreen)');
    function system() {
        // A broad OS family only. Do not query high entropy client hints or send the user agent.
        const platform = navigator.userAgentData?.platform;
        if (['Android','iOS','macOS','Windows','Linux','Chrome OS'].includes(platform)) return platform;
        const agent = navigator.userAgent || '';
        if (/Android/.test(agent)) return 'Android';
        if (/iPhone|iPad|iPod/.test(agent)) return 'iOS';
        if (/Windows/.test(agent)) return 'Windows';
        if (/CrOS/.test(agent)) return 'Chrome OS';
        if (/Linux/.test(agent)) return 'Linux';
        if (/Macintosh/.test(agent)) return 'macOS';
    }

    function report() {
        const capabilities = [];
        if (navigator.mediaDevices?.getUserMedia) capabilities.push('microphone');
        if (navigator.share) capabilities.push('share');
        if (window.PushManager && navigator.serviceWorker && window.Notification) capabilities.push('push');
        let notifications = 'unknown';
        try {
            if (!window.Notification) notifications = 'unavailable';
            else if (['granted','denied','default'].includes(Notification.permission)) notifications = Notification.permission;
        } catch { /* A restricted reader may expose the API without its current permission. */ }
        return JSON.stringify({
            ...(native ? {client:'android',system:native.system,model:native.model,apk_version:native.apk_version}
                : {system:system(),client:standalone.matches ? 'standalone' : 'browser'}),
            web_version:document.body.dataset.version, capabilities, notifications,
        });
    }

    // Coalesce bursts. If permission changes during a write, finish with the latest state.
    let ended = false, writing = false, pending = false, previous, synced = 0;
    async function sync() {
        if (ended || document.hidden || !navigator.onLine || writing) return;
        writing = true;
        try {
            const force = pending;
            pending = false;
            const body = report();
            if (!force && previous === body && Date.now()-synced < 60000) return;
            const response = await fetch('/app/device-profile', {
                method:'POST', cache:'no-store', redirect:'error', signal:AbortSignal.timeout(6000),
                headers:{'Content-Type':'application/json','X-SoHub-View':scope},body,
            });
            if (!response.ok || ended) return;
            previous = body;
            synced = Date.now();
            document.dispatchEvent(new Event('sohub-device-synced'));
        } catch { /* Try again on the next change, foreground or reconnect. Chat never waits. */ }
        finally {
            writing = false;
            if (pending) void sync();
        }
    }
    const changed = () => { pending = true; void sync(); };
    document.addEventListener('sohub-ended', () => {
        ended = true;
        try { sessionStorage.removeItem(key); } catch {}
    });
    document.addEventListener('sohub:notifications',changed);
    document.addEventListener('visibilitychange',sync);
    window.addEventListener('pageshow', event => { if (event.persisted) void sync(); });
    window.addEventListener('online',sync);
    standalone.addEventListener?.('change',changed);
    void sync();
    navigator.permissions?.query({name:'notifications'}).then(permission => {
        permission.addEventListener('change',changed);
    }).catch(() => {});
})();
