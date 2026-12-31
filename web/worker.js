// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A controlled Android client can start a transfer while visible. Keep it
// alive independently of that client's window and request a wakeup on failure.
if (typeof importScripts === 'function') {
    importScripts('/app/transfer.js');
    self.addEventListener('message',event=>{
        if (!['outbox',transmission.documentTransfer].includes(event.data?.type) || !event.source?.url) return;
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
    void ordered(sweep).catch(()=>{});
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
// One atomic entry. A text/* stream is still a file. Keep its original name
// separately so a second multipart encoding cannot escape it again.
async function stageShare(request) {
    const profile = await caches.open('sohub-share-view');
    const saved = await profile.match('/app/share/owner');
    const owner = await saved?.text();
    const view = saved?.headers.get('X-SoHub-View');
    if (!owner || !view) throw new Error();
    // A cached identity can outlive the session. Check it without sending
    // the incoming files or choosing a conversation on behalf of the user.
    const check = await fetch('/app/',{headers:{'X-SoHub-View':view,'X-SoHub-Check':'1'},
        credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(8000)});
    if (check.status!==204) throw new Error();
    const form = await request.formData();
    const parts = ['title','text','url'].map(key=>form.get(key)).filter(value=>typeof value==='string' && value.trim());
    const text = [...new Set(parts)].join('\n');
    const files = form.getAll('files');
    if ((!text && !files.length) || text.length>16000 || files.length>4 ||
        files.some(file=>!(file instanceof File) || !file.name || !file.size || file.size>8388608))
        throw new Error();
    const data = new FormData();
    data.set('text',text);
    for (const file of files) {
        data.append('name',file.name);
        data.append('files',file,'file');
    }
    const id = crypto.randomUUID();
    const response = new Response(data,{headers:{'X-Share':id,'X-Owner':owner,'X-At':String(Date.now())}});
    const store = await caches.open('sohub-share');
    await store.put('/app/share/pending',response);
    return Response.redirect('/app/#shared='+id,303);
}
self.addEventListener('fetch', event => {
    const url = new URL(event.request.url);
    if (event.request.method !== 'POST' || url.origin!==self.location.origin || url.pathname !== '/app/share') return;
    event.respondWith((async () => {
        try { return await navigator.locks.request('sohub-share',()=>stageShare(event.request)); }
        catch { return Response.redirect('/app/#share-failed',303); }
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
// A later wake must not race an older response or a close from another tab.
let notices = Promise.resolve();
function ordered(task) {
    const next = notices.then(task);
    notices = next.catch(()=>{});
    return next;
}

function kindOf(notice) {
    for (const kind of ['permission','reply','start','progress','result']) {
        if (notice.icon?.endsWith('/notice-'+kind+'.png') || notice.tag?.endsWith(':'+kind)) return kind;
    }
    return 'message';
}
const priority = kind=>kind==='permission' ? 2 : kind==='reply' ? 1 : 0;
const strongest = (a,b)=>priority(kindOf(b))-priority(kindOf(a)) || (b.timestamp||0)-(a.timestamp||0);

async function displayed() {
    const list = await self.registration.getNotifications?.() || [];
    return list.filter(item=>item.data?.view && item.data.contact);
}

// Ask about these visible categories only. No wake consumption, message
// contents, new destinations or identifiers in the response.
async function recheck(list,endpoint,restoreHidden=true) {
    const view = list[0].data.view;
    try {
        const response = await fetch('/app/push', {method:'POST', credentials:'same-origin', cache:'no-store',
            redirect:'error', signal:AbortSignal.timeout(4500),
            headers:{'Content-Type':'application/json','X-SoHub-View':view},
            body:JSON.stringify({action:'current',endpoint,notices:list.map(item=>({
                contact:item.data.contact,kind:kindOf(item),notice:item.data.notice
            }))})});
        if ([401,403,404].includes(response.status)) {
            for (const item of list) item.close();
            return null;
        }
        if (response.status!==200) return null;
        const {current,restore_reply:restore=[],reply_title:title} = await response.json();
        if (!Array.isArray(current) || current.length!==list.length || !current.every(flag=>typeof flag==='boolean')) return null;
        if (restore.length && (await wakeSubscription())?.endpoint!==endpoint) return null;
        const valid = list.filter((_,index)=>current[index]);
        for (const [index,item] of list.entries()) if (!current[index]) item.close();
        for (const index of restoreHidden ? restore : []) {
            const notice = list[index];
            if (!notice || current[index] || kindOf(notice)!=='permission' || !title) continue;
            const contact = notice.data.contact;
            if (valid.some(item=>item.data.contact===contact && priority(kindOf(item))>0)) continue;
            // Replace the same tag without a second sound. No push contents
            // or cached verdicts are needed to reconstruct the pending action.
            await self.registration.showNotification(notice.title || 'SoHub',
                {body:title, badge:'/app/notice-sh.png', icon:'/app/notice-reply.png',
                    tag:contact, renotify:false, data:{view,contact}});
            const promoted=(await displayed()).find(item=>item.tag===contact && item.data.view===view && kindOf(item)==='reply');
            if (promoted) valid.push(promoted);
        }
        return valid;
    } catch { return null; }
}

async function sweep() {
    const list = await displayed();
    if (!list.length) return;
    const sub = await wakeSubscription();
    if (!sub) return;
    for (const view of new Set(list.map(item=>item.data.view))) {
        const group = list.filter(item=>item.data.view===view);
        const valid = [];
        while (group.length) {
            const current = await recheck(group.splice(0,16),sub.endpoint);
            if (current) valid.push(...current);
        }
        // A previous worker could leave three different tags for one chat.
        const kept = new Set();
        for (const item of valid.sort(strongest)) {
            if (kept.has(item.data.contact)) item.close();
            else kept.add(item.data.contact);
        }
    }
}
let reviewing;
self.addEventListener('message',event=>{
    if (event.data?.type==='sohub-system') return localSystem(event);
    if (event.data?.type!=='sohub-notices' || !event.source?.url) return;
    const from = new URL(event.source.url);
    if (from.origin===self.location.origin && ['/app/','/app/access'].includes(from.pathname)) {
        reviewing ??= ordered(sweep).finally(()=>{ reviewing = null; });
        event.waitUntil(reviewing);
    }
});

// Match the exact authenticated view before disclosing a permission hint.
// A missing, hidden or stale page is never a reason to drop a background alert.
function policyFor(client,view) {
    return new Promise(resolve=>{
        const {port1,port2} = new MessageChannel();
        const finish=value=>{
            clearTimeout(timer);
            if (!value) port1.close();
            resolve(value);
        };
        const timer=setTimeout(()=>finish(null),400);
        port1.onmessage=({data})=>finish(data?.view===view && ['toast','none','system'].includes(data.mode)
            ? {port:port1,mode:data.mode,reading:data.reading} : null);
        try { client.postMessage({type:'sohub-visible'},[port2]); }
        catch { finish(null); }
    });
}
function application(client) {
    if (!client?.url || client.visibilityState!=='visible') return false;
    const url=new URL(client.url);
    return url.origin===self.location.origin && ['/app/','/app/access'].includes(url.pathname);
}
async function currentOffer(alert, endpoint) {
    if (!alert.intervention || !alert.notice) return true;
    const {view,contact,notice} = alert;
    const candidate = {data:{view,contact,notice},icon:'/app/notice-permission.png',close(){}};
    const current = await recheck([candidate],endpoint,false);
    return current?.includes(candidate) && (await wakeSubscription())?.endpoint===endpoint;
}
async function foregroundPolicy(alert,endpoint) {
    const windows=await clients.matchAll({type:'window'}).catch(()=>[]);
    const replies=await Promise.all(windows.filter(application).map(client=>policyFor(client,alert.view)));
    const choices=replies.filter(Boolean);
    try {
        if (alert.contact && choices.some(item=>item.reading===alert.contact)) return 'none';
        const chosen=choices[0];
        if (!chosen) return null;
        if (alert.intervention && chosen.mode==='toast' && await currentOffer(alert,endpoint)) chosen.port.postMessage({
            view:alert.view,contact:alert.contact,name:alert.name,intervention:true
        });
        return chosen.mode;
    } finally { for (const {port} of choices) port.close(); }
}

// A foreground receipt can beat the provider. Use the same priority, identity
// and current-notice checks before honoring an explicit system preference.
function localSystem(event) {
    if (!application(event.source)) return;
    const {view,contact,reply,phase,title,name}=event.data;
    const alert={view,contact,reply:reply===true,phase:phase==='result'?'result':null,title,name};
    event.waitUntil(ordered(async()=>{
        if (await foregroundPolicy(alert)!=='system') return;
        const endpoint=(await wakeSubscription())?.endpoint;
        if (!endpoint) return;
        const kind=alert.reply?'reply':alert.phase || 'message';
        const candidate={data:{view,contact},icon:'/app/notice-'+kind+'.png',close(){}};
        if (!(await recheck([candidate],endpoint))?.length || (await wakeSubscription())?.endpoint!==endpoint) return;
        await show(alert,endpoint);
    }));
}

async function show(alert,endpoint) {
    const {view,contact,name,title,intervention,reply,phase} = alert;
    const category = intervention ? 'permission' : reply ? 'reply'
        : ['start','progress','result'].includes(phase) ? phase : null;
    const icon = category ? '/app/notice-' + category + '.png' : '/app/icon-192.png';
    const previous = (await displayed()).filter(item=>item.data.contact===contact);
    const higher = previous.filter(item=>item.data.view===view && priority(kindOf(item))>priority(category));
    if (higher.length) {
        const incoming = {icon,data:{view,contact},close(){}};
        const current = await recheck([...higher,incoming],endpoint);
        // An interruption cannot demote a request awaiting a human decision.
        if (!current || (await wakeSubscription())?.endpoint!==endpoint) return;
        const keep = current.sort(strongest)[0];
        if (keep!==incoming) {
            for (const item of previous) if (item!==keep && item.tag!==keep?.tag) item.close();
            return;
        }
    }
    // Replace the same conversation atomically. Retire legacy split tags too.
    if (!await currentOffer(alert,endpoint)) return;
    const data = {view,contact};
    if (intervention && alert.notice) data.notice = alert.notice;
    await self.registration.showNotification(name || 'SoHub',
        {body:title, badge:'/app/notice-sh.png', icon, tag:contact,
            renotify:Boolean(intervention || reply), data});
    for (const old of previous) if (old.tag!==contact) old.close();
}

self.addEventListener('push', event => event.waitUntil(ordered(async () => {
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
            if ([401,403].includes(response.status)) return sweep();
            if (![502,503,504].includes(response.status)) return;
        } catch { /* A network transition can interrupt the wake. Retry the same receipt. */ }
        if (attempt) return;
        await new Promise(resolve=>setTimeout(resolve,500));
        if ((await wakeSubscription())?.endpoint!==sub.endpoint) return;
    }
    if (!alert || (await wakeSubscription())?.endpoint!==sub.endpoint) return;
    const {view, contact, title, intervention, quota} = alert;
    // Keep the status silhouette independent of the large category artwork.
    const badge = '/app/notice-sh.png';
    if (view && quota) {
        const policy=await foregroundPolicy(alert);
        if (policy && policy!=='system') return;
        return self.registration.showNotification('SoHub',
            {body:title,badge,icon:'/app/notice-quota.png',tag:'quota',renotify:true,data:{quota:true}});
    }
    if (!view || !contact) return sweep();
    // Keep the generic body and opaque click destination. The issuer returns
    // the current authorized name only at wake time, never in the provider signal.
    if (!intervention && !alert.reply && ['start','progress'].includes(alert.phase)) return refreshInbox();
    const policy=await foregroundPolicy(alert,sub.endpoint);
    // A visible inbox owns message alerts, including its explicit system
    // mode. Permissions have no ordinary receipt, so the wake owns them.
    if (!policy || (intervention && policy==='system')) await show(alert,sub.endpoint);
    if (!intervention) await refreshInbox();
})));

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

// Request a private reply from a controlled messaging page before sending
// any destination. A stale login, another page or an unresponsive tab cannot
// receive the contact. The port stays bound to the responding document.
function ask(client,view) {
    return new Promise(resolve=>{
        const {port1,port2} = new MessageChannel();
        const finish = match=>{
            clearTimeout(timeout);
            if (!match) port1.close();
            resolve(match ? {client,port:port1} : null);
        };
        const timeout = setTimeout(()=>finish(false),500);
        port1.onmessage = event=>finish(event.data?.view===view);
        try { client.postMessage({type:'sohub-notice-window'},[port2]); }
        catch { finish(false); }
    });
}

async function openNotice(view,contact,permission) {
    try {
        const windows = (await clients.matchAll({type:'window'})).filter(client=>{
            const url = new URL(client.url);
            return url.origin===self.location.origin && url.pathname==='/app/';
        });
        const matches = await Promise.all(windows.map(client=>ask(client,view)));
        const first = matches.find(Boolean);
        for (const other of matches) if (other && other!==first) other.port.close();
        if (first) {
            try {
                await first.client.focus();
                const routed = await new Promise(resolve=>{
                    const timeout = setTimeout(()=>resolve(false),500);
                    first.port.onmessage = event=>{
                        clearTimeout(timeout);
                        resolve(event.data?.accepted===true);
                    };
                    first.port.postMessage({view,contact,permission});
                });
                if (routed) return;
            } finally { first.port.close(); }
        }
    } catch { /* No matching controlled window. Use normal launch routing. */ }
    const params = new URLSearchParams({view,contact});
    if (permission) params.set('permission','1');
    return clients.openWindow('/app/#'+params);
}

self.addEventListener('notificationclick', event => {
    event.notification.close();
    const {view, contact, quota} = event.notification.data || {};
    if (quota) return event.waitUntil(clients.openWindow('/app/access#quota'));
    if (view && contact) event.waitUntil(openNotice(view,contact,kindOf(event.notification)==='permission'));
});
