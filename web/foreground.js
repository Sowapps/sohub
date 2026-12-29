// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The choice belongs to the viewer in this browser. A push subscription,
// by contrast, belongs to an exact signed-in view and endpoint.
const foreground = (() => {
    const {scope:view,owner} = document.body.dataset;
    const key = 'sohub.foreground.v1/'+(owner || view);
    const select = document.querySelector('#foregroundMode');
    const normalize = value => ['none','system'].includes(value) ? value : 'toast';
    let mode='toast', ended=false, endpoint;
    try { mode=normalize(localStorage.getItem(key)); } catch {}
    function choose(value) {
        mode=normalize(value);
        if (select) select.value=mode;
        document.dispatchEvent(new Event('sohub-alert-mode'));
    }
    if (select) {
        select.value=mode;
        select.onchange=()=>{
            choose(select.value);
            try { localStorage.setItem(key,mode); } catch { /* This tab only. */ }
        };
    }
    window.addEventListener('storage',e=>{
        if (e.key===key || e.key===null) choose(e.newValue);
    });

    const visible = ()=>!ended && !document.hidden && navigator.onLine;
    const available = ()=>visible() && (!document.querySelector('#install')
        ? typeof blocked!=='undefined' && !blocked : typeof stopped!=='undefined' && !stopped);
    // Keep an active conversation quiet even when a different window owns the receipt.
    const reading = ()=>typeof active!=='undefined' && active?.point.id;
    let unlock;
    const lock = id=>'sohub.reading/'+view+'/'+id;
    function remember() {
        unlock?.();
        unlock=null;
        if (available() && reading() && navigator.locks) {
            const untilHidden = new Promise(resolve=>{unlock=resolve;});
            navigator.locks.request(lock(reading()),{mode:'shared'},()=>untilHidden).catch(()=>{});
        }
    }
    function route(contact,present) {
        if (!available() || reading()===contact || mode==='none') return;
        const show=()=>{
            if (available() && reading()!==contact && mode!=='none') present(mode);
        };
        if (!navigator.locks) return show();
        navigator.locks.request(lock(contact),{ifAvailable:true},held=>{if(held) show();}).catch(()=>{});
    }

    // Defer provider wakeups before they are sent. Suppressing a push only in
    // the worker can still produce a browser-generated notification.
    function signal(action) {
        if (!endpoint) return;
        return fetch('/app/push',{method:'POST',keepalive:action==='hidden',
            credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(4500),
            headers:{'Content-Type':'application/json','X-SoHub-View':view},
            body:JSON.stringify({action,endpoint})}).catch(()=>{});
    }
    let lastRenewal=-Infinity, lastInbox=-Infinity;
    async function renew() {
        if (performance.now()-lastInbox>12000) return;
        if (!available() || window.Notification?.permission!=='granted' || !navigator.serviceWorker?.controller) return;
        try {
            const sub=await (await navigator.serviceWorker.ready).pushManager.getSubscription();
            if (!available()) return;
            endpoint=sub?.endpoint;
            lastRenewal=performance.now();
            await signal('visible');
        } catch { /* Background delivery remains enabled without a lease. */ }
    }
    function changed() {
        remember();
        if (!available()) {
            lastRenewal=lastInbox=-Infinity;
            void signal('hidden');
        }
    }
    document.addEventListener('sohub-contact',remember);
    document.addEventListener('sohub-left-contact',remember);
    document.addEventListener('sohub-ended',()=>{ended=true;changed();});
    document.addEventListener('visibilitychange',changed);
    document.addEventListener('sohub:notifications',renew);
    window.addEventListener('offline',changed);
    window.addEventListener('online',changed);
    window.addEventListener('pageshow',changed);
    window.addEventListener('pagehide',()=>{unlock?.();void signal('hidden');});
    // Only successful foreground receipts may extend the lease. A stalled
    // inbox must fall back to normal wakes without a second polling loop.
    document.addEventListener('sohub-inbox-ok',()=>{
        lastInbox=performance.now();
        if (lastInbox-lastRenewal>=10000) void renew();
    });

    // Share only the current view and foreground policy over a private port.
    navigator.serviceWorker?.addEventListener('message',e=>{
        if (!e.source || e.source!==navigator.serviceWorker.controller || !available()
            || e.data?.type!=='sohub-visible' || !e.ports?.[0]) return;
        const port=e.ports[0];
        port.onmessage=event=>{
            if (available() && mode==='toast' && event.data?.view===view && event.data.intervention)
                document.dispatchEvent(new CustomEvent('sohub-intervention',{detail:event.data}));
            port.close();
        };
        port.postMessage({view,mode,reading:reading() || null});
    });
    function system(point,item) {
        if (!available() || mode!=='system' || window.Notification?.permission!=='granted') return;
        const reply=!!item.content.form;
        const result=['completed','failed','cancelled'].includes(item.content.operation?.state);
        navigator.serviceWorker?.controller?.postMessage({type:'sohub-system',view,contact:point.id,
            name:point.name,reply,phase:result?'result':undefined,title:reply?t.pushReply:result?t.pushWorkResult:t.pushTitle});
    }
    return {route,system,mode:()=>mode};
})();
