// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A controlled Android client can start a transfer while visible. Keep it
// alive independently of that client's window and request a wakeup on failure.
if (typeof importScripts === 'function') {
    importScripts('/app/transfer.js');
    self.addEventListener('message',event=>{
        if (event.data?.type!=='outbox' || !event.source?.url) return;
        const source = new URL(event.source.url);
        if (source.origin!==self.location.origin || source.pathname!=='/app/') return;
        const {view,target} = event.data;
        const port = event.ports[0];
        port?.postMessage('accepted');
        // Register before sending so termination mid-upload leaves a wakeup.
        // A simultaneous sync serializes on the same per-thread lock.
        event.waitUntil((async()=>{
            try { await self.registration.sync?.register(transmission.tag); }
            catch { /* The same sealed entry also resumes in the page. */ }
            try { await transmission.run(view,target); }
            catch { /* The retry deadline lives in the sealed entry. */ }
            finally { port?.postMessage('finished'); }
        })());
    });
    self.addEventListener('sync',event=>{
        if (event.tag===transmission.tag) event.waitUntil(transmission.resume());
    });
}

// A wakeup is neither content nor a receipt. The only page request handled here is a share from another application: it stays on
// the device until the person chooses a conversation. Everything else goes straight to the network.
self.addEventListener('install', event => {
    event.addRoutes?.([{condition:{not:{urlPattern:'/app/share'}},source:'network'}]);
    self.skipWaiting();
});
// The server moves only an opt-in this signed-in identity already holds.
async function recover(endpoint, previous, replacing = false) {
    const response = await fetch('/app/push', {method: 'POST', credentials: 'same-origin', cache: 'no-store',
        redirect: 'error', signal: AbortSignal.timeout(6000), headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'recover', endpoint, previous})});
    if (response.status !== 200) return false;
    const state = await response.json();
    return state.enabled === true || (replacing && state.replaceable === true);
}
// Persist only fingerprints while the browser is offline during rotation.
async function rememberRotation(old, next) {
    const hash = async endpoint => {
        const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(endpoint));
        return [...new Uint8Array(bytes)].map(byte => byte.toString(16).padStart(2, '0')).join('');
    };
    const storage = await caches.open('sohub-push-rotation');
    const record = {previous: 'sha256:' + await hash(old), next: await hash(next), until: Date.now() + 86400000};
    await storage.put('/app/push/rotation', new Response(JSON.stringify(record)));
    return storage;
}
self.addEventListener('activate', event => {
    event.waitUntil(clients.claim());
    // After an update. Never hold back the first page or wakeup for it: the page recovers too.
    void (async () => {
        if (self.Notification?.permission !== 'granted') return;
        const sub = await self.registration.pushManager.getSubscription();
        if (sub) await recover(sub.endpoint);
    })().catch(() => {});
});
self.addEventListener('pushsubscriptionchange', event => event.waitUntil((async () => {
    const old = event.oldSubscription;
    if (!old?.endpoint || self.Notification?.permission !== 'granted') return;
    let next = event.newSubscription || await self.registration.pushManager.getSubscription();
    if (!next) {
        // Subscribe again only after the server confirms this identity still holds the lost one.
        const key = old.options?.applicationServerKey;
        if (!key || !await recover(old.endpoint, undefined, true)) return;
        next = await self.registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: key});
    }
    const pending = await rememberRotation(old.endpoint, next.endpoint).catch(() => null);
    if (await recover(next.endpoint, old.endpoint)) await pending?.delete('/app/push/rotation');
})().catch(() => { /* The next opening of the app tries again. */ })));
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
// A transient interruption on wake can happen on either side of the
// server receipt. Retry the lookup alone, never the consent flow.
async function wakeSubscription() {
    try {
        return await self.registration.pushManager.getSubscription();
    } catch (error) {
        if (!['AbortError','NetworkError','TimeoutError'].includes(error?.name)) return null;
        await new Promise(resolve=>setTimeout(resolve,250));
        try { return await self.registration.pushManager.getSubscription(); }
        catch { return null; }
    }
}
self.addEventListener('push', event => event.waitUntil((async () => {
    const sub = await wakeSubscription();
    if (!sub) return;
    const request_id = crypto.randomUUID();
    let alert;
    for (let attempt=0; attempt<2; ++attempt) {
        try {
            const response = await fetch('/app/push', {method: 'POST', credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', signal:AbortSignal.timeout(6000),
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'wake', request_id, endpoint: sub.endpoint})});
            if (response.status===200) { alert=await response.json(); break; }
            if (![502,503,504].includes(response.status)) return;
        } catch { /* A network transition can interrupt the wake. Retry the same receipt. */ }
        if (attempt) return;
        await new Promise(resolve=>setTimeout(resolve,500));
        if ((await wakeSubscription())?.endpoint!==sub.endpoint) return;
    }
    if (!alert || (await wakeSubscription())?.endpoint!==sub.endpoint) return;
    const {view, contact, name, title, intervention, reply, quota, phase} = alert;
    // Keep the status silhouette independent of the large category artwork.
    const badge = '/app/notice-sh.png';
    if (view && quota) return self.registration.showNotification('SoHub',
        {body: title, badge, icon: '/app/notice-quota.png', tag: 'quota', renotify: true, data: {quota: true}});
    if (!view || !contact) return;
    const category = intervention ? 'permission' : reply ? 'reply'
        : ['start','progress','result'].includes(phase) ? phase : null;
    const icon = category ? '/app/notice-' + category + '.png' : '/app/icon-192.png';
    // Keep the generic body and opaque click destination. The issuer returns
    // the current authorized name only at wake time, never in the provider signal.
    const notification = self.registration.showNotification(name || 'SoHub',
        {body: title, badge, icon,
            tag: intervention ? contact + ':permission' : (reply ? contact + ':reply' : contact),
            renotify: Boolean(intervention || reply), data: {view, contact}});
    await Promise.all([notification, intervention ? null : refreshInbox()]);
})()));

// A push can beat the live stream. Only ask controlled, visible windows to
// recheck their own inbox. No contact, name or content crosses between views.
async function refreshInbox() {
    try {
        const windows = await clients.matchAll({type:'window'});
        for (const client of windows) {
            if (client.visibilityState==='visible') client.postMessage({type:'sohub-inbox'});
        }
    } catch { /* The live stream and periodic inbox read still run. */ }
}

self.addEventListener('notificationclick', event => {
    event.notification.close();
    const {view, contact, quota} = event.notification.data;
    if (quota) return event.waitUntil(clients.openWindow('/app/access#quota'));
    event.waitUntil(clients.openWindow('/app/#' + new URLSearchParams({view, contact})));
});
