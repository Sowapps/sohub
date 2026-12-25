// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// No fetch handler or private cache. A wakeup is neither content nor a receipt.
self.addEventListener('push', event => event.waitUntil((async () => {
    const sub = await self.registration.pushManager.getSubscription();
    if (!sub) return;
    let alert;
    for (let attempt=0; attempt<2; ++attempt) {
        try {
            const response = await fetch('/app/push', {method: 'POST', credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', signal:AbortSignal.timeout(6000),
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'wake', endpoint: sub.endpoint})});
            if (response.status===200) { alert=await response.json(); break; }
            if (![502,503,504].includes(response.status)) return;
        } catch { /* A network transition can interrupt the read-only wake. */ }
        if (attempt) return;
        await new Promise(resolve=>setTimeout(resolve,500));
        if ((await self.registration.pushManager.getSubscription())?.endpoint!==sub.endpoint) return;
    }
    if (!alert || (await self.registration.pushManager.getSubscription())?.endpoint!==sub.endpoint) return;
    const {view, contact, title, intervention, quota} = alert;
    if (view && quota) return self.registration.showNotification('SoHub',
        {body: title, icon: '/app/icon-192.png', tag: 'quota', renotify: true, data: {quota: true}});
    if (view && contact) await self.registration.showNotification('SoHub',
        {body: title, icon: '/app/icon-192.png', tag: intervention ? contact + ':permission' : contact,
            renotify: Boolean(intervention), data: {view, contact}});
})()));

self.addEventListener('notificationclick', event => {
    event.notification.close();
    const {view, contact, quota} = event.notification.data;
    if (quota) return event.waitUntil(clients.openWindow('/app/access#quota'));
    event.waitUntil(clients.openWindow('/app/#' + new URLSearchParams({view, contact})));
});
