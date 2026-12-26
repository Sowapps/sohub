// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A wakeup is neither content nor a receipt. The only page request handled here is a share from another application: it stays on
// the device until the person chooses a conversation. Everything else goes straight to the network.
self.addEventListener('install', event => {
    event.addRoutes?.([{condition:{not:{urlPattern:'/app/share'}},source:'network'}]);
    self.skipWaiting();
});
self.addEventListener('activate', event => event.waitUntil(clients.claim()));
self.addEventListener('fetch', event => {
    if (event.request.method !== 'POST' || new URL(event.request.url).pathname !== '/app/share') return;
    event.respondWith((async () => {
        try {
            const form = await event.request.formData(), store = await caches.open('sohub-share');
            const text = ['title','text','url'].map(name => form.get(name)).filter(value => typeof value === 'string' && value.trim());
            const files = form.getAll('files').filter(file => file instanceof File && ['image/jpeg','image/png','image/webp'].includes(file.type)).slice(0,4);
            for (const key of await store.keys()) await store.delete(key);
            await store.put('/app/share/text',new Response([...new Set(text)].join('\n').slice(0,16000),{headers:{'X-At':String(Date.now())}}));
            for (const [index,file] of files.entries()) await store.put('/app/share/'+index,new Response(file,{headers:{'Content-Type':file.type}}));
        } catch { /* The page opens without the share. */ }
        return Response.redirect('/app/#shared',303);
    })());
});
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
